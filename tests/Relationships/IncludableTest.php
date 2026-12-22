<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Relationships;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use Orchid\Filters\Attributes\Includable;
use Orchid\Filters\HttpFilter;
use Orchid\Filters\Tests\Fixtures\Role;
use Orchid\Filters\Tests\Fixtures\User;
use Orchid\Filters\Types\Search;
use Orchid\Filters\Types\Where;
use Orchid\Filters\Types\WhereIn;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

class IncludableTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
        });
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->default('Editor');
        });
        Schema::create('role_user', function (Blueprint $table): void {
            $table->foreignId('user_id');
            $table->foreignId('role_id');
            $table->string('location')->nullable();
        });
    }

    #[Test]
    public function searchUsesTheRelatedColumnWhenThePivotHasTheSameName(): void
    {
        Schema::table('role_user', function (Blueprint $table): void {
            $table->string('name');
        });
        $user = User::create();
        $user->roles()->attach(Role::create(['name' => 'Editor']), ['name' => 'reader']);
        request()->replace(['filter' => ['roles.term' => 'edit']]);

        $query = User::filterOnly(filterableBy: ['roles.term' => new Search(['name'])]);

        $this->assertSame([$user->getKey()], $query->pluck('id')->all());
    }

    #[Test]
    public function aDotInAJsonKeyDoesNotHideTheRelatedTable(): void
    {
        foreach (['roles', 'role_user'] as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->json('metadata')->nullable();
            });
        }
        $user = User::create();
        $role = Role::create();
        $role->forceFill(['metadata' => '{"section.name":"Editor"}'])->save();
        $user->roles()->attach($role, ['metadata' => '{"section.name":"Reader"}']);
        request()->replace(['filter' => ['roles.term' => 'edit']]);

        $query = User::filterOnly(filterableBy: ['roles.term' => new Search(['metadata->section.name'])]);

        $this->assertSame([$user->getKey()], $query->pluck('id')->all());
    }

    #[Test]
    public function deepUnlistedPathsDoNotExpandIntoQueriesOrHideAllowedSiblings(): void
    {
        $path = str_repeat('roles.users.', 256).'roles';
        request()->replace([
            'filter'  => [$path.'.name' => 'Editor', 'id' => 7],
            'sort'    => [$path.'.name', '-id'],
            'include' => $path.',roles',
        ]);

        $query = IncludableUser::filter();

        $this->assertSame('select * from "users" where "id" = ? order by "id" desc', $query->toSql());
        $this->assertSame([7], $query->getBindings());
        $this->assertSame(['roles'], array_keys($query->getEagerLoads()));
    }

    #[Test]
    public function unlistedPathsCannotInvokeAnApplicationMethodAsARelation(): void
    {
        $user = User::create();
        request()->replace([
            'filter'  => ['rebuildIndex.id' => 1, 'id' => $user->getKey()],
            'sort'    => ['-rebuildIndex.id', 'id'],
            'include' => 'rebuildIndex,roles',
        ]);

        $result = IndexedUser::filter()->sole()->loadIncludes();

        $this->assertSame(['roles'], array_keys($result->getRelations()));
    }

    #[Test]
    public function reusingTheSameRequestWithFewerPermissionsDropsAllRestrictedPaths(): void
    {
        $request = Request::create('/users?filter[roles.name]=Editor&sort=-id&include=roles.users');
        $filter = new HttpFilter($request);

        $full = User::filter(
            httpFilter: $filter,
            filterableBy: ['roles.name' => Where::class],
            sortableBy: ['id'],
            includable: ['roles.users'],
        );
        $limited = User::filter(httpFilter: $filter, filterableBy: [], sortableBy: [], includable: ['roles']);

        $this->assertSame(['Editor'], $full->getBindings());
        $this->assertStringEndsWith('order by "id" desc', $full->toSql());
        $this->assertArrayHasKey('roles.users', $full->getEagerLoads());
        $this->assertSame('select * from "users"', $limited->toSql());
        $this->assertSame([], $limited->getBindings());
        $this->assertSame([], $limited->getEagerLoads());
    }

    #[Test]
    public function paginatingFilteredMembersKeepsThePivotOfTheRequestedRole(): void
    {
        $editor = Role::create();
        $reviewer = Role::create();
        $first = User::create();
        $second = User::create();
        $editor->users()->attach($first, ['location' => 'Paris']);
        $editor->users()->attach($second, ['location' => 'Berlin']);
        $reviewer->users()->attach($first, ['location' => 'Oslo']);
        $editor->users()->attach(User::create());

        request()->replace(['filter' => ['users.id' => [$first->getKey(), $second->getKey()]], 'sort' => '-users.id']);

        $page = $editor->users()->withPivot('location')
            ->filterOnly(filterableBy: ['users.id' => WhereIn::class], sortableBy: ['users.id'])
            ->paginate(1, page: 2);

        $this->assertSame(2, $page->total());
        $member = $page->items()[0];
        $this->assertSame($first->getKey(), $member->getKey());
        $pivot = $member->getRelation('pivot');
        $this->assertInstanceOf(Pivot::class, $pivot);
        $this->assertSame('Paris', $pivot->getAttribute('location'));
    }

    #[Test]
    public function filteringAComputedCountAndMatchingRolesReturnsEachUserOnce(): void
    {
        $member = User::create();
        $member->roles()->attach(Role::create(['name' => 'Editor']));
        $member->roles()->attach(Role::create(['name' => 'Reviewer']));
        User::create()->roles()->attach(Role::create(['name' => 'Editor']));
        $other = User::create();
        $other->roles()->attach(Role::create(['name' => 'Writer']));
        $other->roles()->attach(Role::create(['name' => 'Reader']));

        request()->replace(['filter' => ['roles_count' => 2, 'roles.name' => 'Editor,Reviewer']]);

        $query = User::query()->fromSub(User::query()->withCount('roles'), 'users')
            ->filterOnly(filterableBy: ['roles_count' => Where::class, 'roles.name' => WhereIn::class]);

        $this->assertSame([$member->getKey()], $query->pluck('id')->all());
    }

    #[Test]
    public function filteringByJoinedPivotColumnDoesNotMatchAnotherMembership(): void
    {
        $editor = Role::create();
        $reviewer = Role::create();
        $local = User::create();
        $remote = User::create();
        $editor->users()->attach($local, ['location' => 'Paris']);
        $editor->users()->attach($remote, ['location' => 'Berlin']);
        $reviewer->users()->attach($remote, ['location' => 'Paris']);

        request()->replace(['filter' => ['role_user.location' => 'Paris']]);

        $users = $editor->users()->filterOnly(filterableBy: ['role_user.location' => Where::class]);

        $this->assertSame([$local->getKey()], $users->pluck('users.id')->all());
    }

    #[Test]
    public function filteringARelationPreservesAdditionalPivotColumns(): void
    {
        $role = Role::create();
        $member = User::create();
        $role->users()->attach($member, ['location' => 'Paris']);
        $role->users()->attach(User::create(), ['location' => 'Berlin']);
        request()->replace(['filter' => ['id' => $member->getKey()]]);

        $result = $role->users()->withPivot('location')->filter()->get()->sole();

        $pivot = $result->getRelation('pivot');
        $this->assertInstanceOf(Pivot::class, $pivot);
        $this->assertSame('Paris', $pivot->getAttribute('location'));
    }

    #[Test]
    #[TestWith(['editorRoles', true])]
    #[TestWith(['editorroles', false])]
    #[TestWith(['editor_roles', false])]
    public function camelCaseIncludesRequireTheDeclaredSpelling(string $include, bool $expected): void
    {
        User::create();
        request()->replace(['include' => $include]);

        $user = IncludableUser::filterOnly(includable: ['editorRoles'])->sole();

        $this->assertSame($expected ? ['editorRoles'] : [], array_keys($user->getRelations()));
    }

    #[Test]
    public function matchingOneRoleByIdStillIncludesAllRolesOfTheSelectedUser(): void
    {
        $editor = Role::create();
        $reviewer = Role::create(['name' => 'Reviewer']);
        $member = User::create();
        $member->roles()->attach([$editor->getKey(), $reviewer->getKey()]);
        User::create()->roles()->attach($reviewer);

        request()->replace(['filter' => ['roles.id' => $editor->getKey()], 'include' => 'roles']);

        $result = IncludableUser::filter(filterableBy: ['roles.id' => Where::class])->sole();

        $this->assertSame($member->getKey(), $result->getKey());
        $this->assertTrue($result->relationLoaded('roles'));
        $this->assertEqualsCanonicalizing([$editor->getKey(), $reviewer->getKey()], $result->roles->modelKeys());
    }

    #[Test]
    public function requestedFieldsCannotWidenTheColumnsOfAPreloadedRelation(): void
    {
        $user = User::create();
        $role = Role::create();
        $user->roles()->attach($role);
        request()->replace(['include' => 'roles', 'fields' => ['roles' => 'id,name']]);

        $result = IncludableUser::with('roles:id')->filter()->sole();

        $this->assertTrue($result->relationLoaded('roles'));
        $this->assertSame(['id' => $role->getKey()], $result->roles->sole()->getAttributes());
    }

    #[Test]
    public function disablingRequestIncludesKeepsServerSideEagerLoads(): void
    {
        request()->replace(['include' => 'roles.users']);

        $query = IncludableUser::with('roles')->filterOnly();

        $this->assertSame(['roles'], array_keys($query->getEagerLoads()));
    }

    #[Test]
    public function jsonBodyCanRequestAnIncludeAndAFilterTogether(): void
    {
        $member = User::create();
        User::create();
        $member->roles()->attach(Role::create());

        $request = Request::create('/members', 'POST', server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['include' => 'roles', 'filter' => ['id' => $member->getKey()]], JSON_THROW_ON_ERROR));

        $result = IncludableUser::filter(httpFilter: new HttpFilter($request))->sole();

        $this->assertSame($member->getKey(), $result->getKey());
        $this->assertTrue($result->relationLoaded('roles'));
    }

    #[Test]
    public function relatedAndNestedFiltersCanMatchDifferentRoles(): void
    {
        $user = User::create();
        $peer = User::create();
        $user->roles()->attach(Role::create(['name' => 'Editor']));
        $shared = Role::create(['name' => 'Reviewer']);
        $shared->users()->attach([$user->getKey(), $peer->getKey()]);
        User::create()->roles()->attach(Role::create(['name' => 'Editor']));

        request()->replace(['filter' => ['roles.name' => 'Editor', 'roles.users.id' => $peer->getKey()]]);

        $query = User::filterOnly(filterableBy: ['roles.name' => Where::class, 'roles.users.id' => Where::class]);

        $this->assertSame([$user->getKey()], $query->pluck('id')->all());
    }

    #[Test]
    public function filteringARoleMembershipCannotSelectAnUnrelatedUser(): void
    {
        $role = Role::create();
        $member = User::create();
        $outsider = User::create();
        $role->users()->attach($member);

        request()->replace(['filter' => ['id' => $outsider->getKey()]]);

        $this->assertFalse($role->users()->filter()->exists());
    }

    #[Test]
    public function includingRolesPreservesTheSelectedColumnsAndPivotKeys(): void
    {
        $user = User::create();
        Role::create();
        $role = Role::create();
        $user->roles()->attach($role);

        request()->replace(['include' => 'roles']);

        $result = IncludableUser::query()->select('users.id')->filter()->sole();

        $this->assertSame(['id' => $user->getKey()], $result->getAttributes());
        $this->assertTrue($result->relationLoaded('roles'));
        $pivot = $result->roles->sole()->getRelation('pivot');
        $this->assertInstanceOf(Pivot::class, $pivot);
        $this->assertSame([
            'user_id' => $user->getKey(),
            'role_id' => $role->getKey(),
        ], $pivot->getAttributes());
    }

    #[Test]
    public function emptyResultsDoNotQueryRequestedRelationships(): void
    {
        request()->replace(['include' => 'roles.users']);
        $this->expectsDatabaseQueryCount(1);

        $this->assertCount(0, IncludableUser::filter()->get());
    }

    #[Test]
    public function paginationCountsEachUserOnceAcrossMatchingRoles(): void
    {
        $first = User::create();
        $second = User::create();
        User::create();
        $first->roles()->attach(Role::create(['name' => 'Editor']));
        $first->roles()->attach(Role::create(['name' => 'Reviewer']));
        $second->roles()->attach(Role::create(['name' => 'Editor']));

        request()->replace(['filter' => ['roles.name' => 'Editor,Reviewer'], 'sort' => 'id']);

        $page = User::filter(filterableBy: ['roles.name' => WhereIn::class])->paginate(1, page: 2);

        $this->assertSame(2, $page->total());
        $this->assertSame($second->getKey(), $page->items()[0]->getKey());
    }

    #[Test]
    public function includingRolesDoesNotEnableFilteringByRoleName(): void
    {
        $user = User::create();
        request()->replace(['include' => 'roles', 'filter' => ['roles.name' => 'Editor']]);

        $result = IncludableUser::filter()->sole();

        $this->assertSame($user->getKey(), $result->getKey());
        $this->assertTrue($result->relationLoaded('roles'));
        $this->assertCount(0, $result->roles);
    }

    #[Test]
    public function requestedIncludeKeepsTheExistingRestrictionOnNestedUsers(): void
    {
        $role = Role::create();
        $visible = User::create();
        $role->users()->attach([$visible->getKey(), User::create()->getKey()]);

        request()->replace(['include' => 'roles,roles.users']);

        $result = IncludableUser::with(['roles.users' => fn ($users) => $users->whereKey($visible->getKey())])
            ->filter()
            ->whereKey($visible->getKey())->sole();

        $this->assertSame([$visible->getKey()], $result->roles->sole()->users->modelKeys());
    }

    #[Test]
    public function includesReturnsAListOfUniqueRequestedPaths(): void
    {
        $filter = new HttpFilter(new Request(['include' => 'unknown, roles.users , roles.users']));

        $this->assertSame(['roles.users'], $filter->includes(new IncludableUser));
    }

    #[Test]
    public function nestedIncludesAreLoadedOnceForTheEntireResult(): void
    {
        $role = Role::create();
        $users = new Collection([User::create(), User::create()]);
        $role->users()->attach($users->modelKeys());

        request()->replace(['include' => 'roles, roles.users,unknown,roles.users']);
        $this->expectsDatabaseQueryCount(3);

        $results = IncludableUser::filter()->whereKey($users->modelKeys())->get();

        $this->assertCount(2, $results);
        foreach ($results as $user) {
            $this->assertTrue($user->relationLoaded('roles'));
            $this->assertTrue($user->roles->sole()->relationLoaded('users'));
        }
    }

    #[Test]
    public function nestedIncludesPreserveExistingConstraints(): void
    {
        $user = User::create();
        $visible = Role::create();
        $user->roles()->attach($visible);
        $user->roles()->attach(Role::create());

        request()->replace(['include' => 'roles.users']);

        $result = IncludableUser::with(['roles' => fn ($roles) => $roles->whereKey($visible->getKey())])
            ->filter()
            ->whereKey($user->getKey())->sole();

        $this->assertSame([$visible->getKey()], $result->roles->modelKeys());
        $this->assertTrue($result->roles->sole()->relationLoaded('users'));
    }

    #[Test]
    public function loadIncludesLoadsOnlyMissingRelationsOnTheSameModel(): void
    {
        $user = User::create();
        $user->roles()->attach(Role::create());
        $loadedUser = IncludableUser::with('roles')->whereKey($user->getKey())->sole();

        request()->replace(['include' => 'roles.users']);
        $this->expectsDatabaseQueryCount(1);

        $this->assertSame($loadedUser, $loadedUser->loadIncludes());
        $this->assertTrue($loadedUser->roles->sole()->relationLoaded('users'));
        $loadedUser->loadIncludes();
    }

    #[Test]
    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith(['rolesCount,rolesExists'])]
    #[TestWith([['roles']])]
    #[TestWith(['roles.users.roles'])]
    #[TestWith(['roles:id'])]
    #[TestWith(['*'])]
    #[TestWith(['roles:id,*'])]
    #[TestWith(['roles.users.roles,roles:id,*'])]
    public function invalidOrUnlistedPathsAreIgnored(mixed $include): void
    {
        request()->replace(['include' => $include]);

        $this->assertSame([], IncludableUser::filter()->getEagerLoads());
    }

    #[Test]
    public function mixedIncludesLoadOnlyTheRequestedRelationWithItsUsualColumns(): void
    {
        $user = User::create();
        $user->roles()->attach(Role::create(['name' => 'Editor']));

        request()->replace(['include' => 'roles,roles:id,*']);

        $result = IncludableUser::filter()->whereKey($user->getKey())->sole();

        $this->assertTrue($result->relationLoaded('roles'));
        $role = $result->roles->sole();
        $this->assertSame('Editor', $role->getAttribute('name'));
        $this->assertFalse($role->relationLoaded('users'));
    }

    #[Test]
    public function filterOnlyAppliesAllThreeListsTogether(): void
    {
        request()->replace(['filter' => ['id' => 42], 'sort' => '-id', 'include' => 'roles']);

        $query = User::filterOnly(
            filterableBy: ['id' => Where::class],
            sortableBy: ['id'],
            includable: ['roles'],
        );

        $this->assertSame('select * from "users" where "id" = ? order by "id" desc', $query->toSql());
        $this->assertSame([42], $query->getBindings());
        $this->assertArrayHasKey('roles', $query->getEagerLoads());
    }

    #[Test]
    public function onlyExplicitlyAllowedPathsAreLoaded(): void
    {
        request()->replace(['include' => 'roles.users']);

        $this->assertSame([], User::filter()->getEagerLoads());
        $this->assertSame([], IncludableUser::filter(includable: ['roles'])->getEagerLoads());
        $this->assertSame([], IncludableUser::filterOnly(sortableBy: ['id'])->getEagerLoads());
        $this->assertSame([], User::create()->loadIncludes(['roles'])->getRelations());
    }

    #[Test]
    public function loadIncludesAcceptsALocalListWithoutAModelAttribute(): void
    {
        $user = User::create();
        request()->replace(['include' => 'roles']);

        $this->expectsDatabaseQueryCount(1);
        $this->assertSame($user, $user->loadIncludes(['roles']));
        $this->assertTrue($user->relationLoaded('roles'));
    }

    #[Test]
    public function localIncludesUseTheSuppliedRequest(): void
    {
        $request = new Request(['include' => 'roles']);
        $filter = new HttpFilter($request);

        $this->assertArrayHasKey('roles', User::filterOnly(request: $request, includable: ['roles'])->getEagerLoads());
        $this->assertArrayHasKey('roles', User::filter(httpFilter: $filter, includable: ['roles'])->getEagerLoads());
        $this->assertSame([], User::filter(httpFilter: $filter)->getEagerLoads());
    }

    #[Test]
    public function localSortingKeepsTheIncludeRestrictionsOfTheHttpFilter(): void
    {
        $filter = (new HttpFilter(new Request(['include' => 'roles'])))->withOptions(includable: []);

        $query = IncludableUser::filter(httpFilter: $filter, sortableBy: ['id']);

        $this->assertSame([], $query->getEagerLoads());
    }

    #[Test]
    public function anEmptyListDisablesInheritedIncludes(): void
    {
        request()->replace(['include' => 'roles']);

        $this->assertArrayHasKey('roles', InheritedIncludesUser::filter()->getEagerLoads());
        $this->assertSame([], NoIncludesUser::filter()->getEagerLoads());
        $this->assertSame([], IncludableUser::filter(includable: [])->getEagerLoads());
    }
}

#[Includable(['roles', 'roles.users'])]
class IncludableUser extends User
{
    /** @return BelongsToMany<Role, $this> */
    public function editorRoles(): BelongsToMany
    {
        return $this->roles()->where('name', 'Editor');
    }
}

class InheritedIncludesUser extends IncludableUser {}

#[Includable([])]
class NoIncludesUser extends IncludableUser {}

class IndexedUser extends IncludableUser
{
    public function rebuildIndex(): void
    {
        throw new RuntimeException('Request parameters must not invoke application methods.');
    }
}
