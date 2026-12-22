<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Relationships;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Orchestra\Testbench\TestCase;
use Orchid\Filters\Attributes\FilterableBy;
use Orchid\Filters\Attributes\Includable;
use Orchid\Filters\Attributes\SortableBy;
use Orchid\Filters\Filterable;
use Orchid\Filters\Types\DateRange;
use Orchid\Filters\Types\Like;
use Orchid\Filters\Types\Range;
use Orchid\Filters\Types\Where;
use Orchid\Filters\Types\WhereIn;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

class ColumnPathTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('selector_test_users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->json('metadata');
        });

        Schema::create('selector_test_profiles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('city');
            $table->boolean('published');
            $table->integer('score');
            $table->date('reviewed_on')->nullable();
        });

        $this->createUsers();
        $this->createProfiles();
    }

    private function createUsers(): void
    {
        DB::table('selector_test_users')->insert([
            ['id' => 1, 'name' => 'Zoe', 'metadata' => '{"languages":["fr"],"rank":10}'],
            ['id' => 2, 'name' => 'Amy', 'metadata' => '{"languages":["en"],"rank":2}'],
            ['id' => 3, 'name' => 'Max', 'metadata' => '{"languages":["en"],"rank":1}'],
        ]);
    }

    private function createProfiles(): void
    {
        // Zoe has two profiles, Amy has one and Max has none.
        DB::table('selector_test_profiles')->insert([
            ['id' => 1, 'user_id' => 1, 'city' => 'Berlin', 'published' => false, 'score' => 9],
            ['id' => 2, 'user_id' => 1, 'city' => 'Paris', 'published' => true, 'score' => 1],
            ['id' => 3, 'user_id' => 2, 'city' => 'Lyon', 'published' => true, 'score' => 5],
        ]);
    }

    #[Test]
    public function filterLoadsTwoIndependentRelationships(): void
    {
        request()->replace(['include' => 'user,publishedSibling']);

        $profile = SelectorTestProfile::filter()->where('city', 'Berlin')->sole();

        $this->assertTrue($profile->relationLoaded('user'));
        $this->assertTrue($profile->relationLoaded('publishedSibling'));
    }

    #[Test]
    public function loadIncludesFetchesTwoIndependentRelationships(): void
    {
        $profile = SelectorTestProfile::where('city', 'Berlin')->sole();
        request()->replace(['include' => 'user,publishedSibling']);

        $profile->loadIncludes();

        $this->assertTrue($profile->relationLoaded('user'));
        $this->assertTrue($profile->relationLoaded('publishedSibling'));
    }

    #[Test]
    public function reusingTheSameRelatedFilterReadsEachRequestIndependently(): void
    {
        $filter = new Where('profile.city');

        foreach (['Paris' => 'Zoe', 'Lyon' => 'Amy'] as $city => $name) {
            $request = new Request(['filter' => ['profile.city' => $city]]);
            $query = SelectorTestUser::filterOnly([$filter], request: $request);

            $this->assertSame([$name], $query->pluck('name')->all());
        }
    }

    #[Test]
    public function malformedNestedValueDoesNotRequireEitherRelationship(): void
    {
        request()->replace(['filter' => ['profile' => ['user' => ['name' => ['Amy']]]]]);

        $query = SelectorTestUser::filterOnly(filterableBy: ['profile.user.name' => Where::class]);

        $this->assertSame(SelectorTestUser::query()->toSql(), $query->toSql());
        $this->assertSame([], $query->getBindings());
    }

    #[Test]
    public function equalScoreBoundsMatchOnlyTheExactScore(): void
    {
        request()->replace(['filter' => ['profiles.score' => ['from' => 5, 'to' => 5]]]);

        $this->assertSame(['Amy'], SelectorTestUser::filter()->pluck('name')->all());
    }

    #[Test]
    #[TestWith(['A_y'])]
    #[TestWith(['A%y'])]
    public function likeAcceptsSqlWildcards(string $pattern): void
    {
        request()->replace(['filter' => ['name' => $pattern]]);

        $users = SelectorTestUser::filterOnly(filterableBy: ['name' => Like::class]);

        $this->assertSame(['Amy'], $users->pluck('name')->all());
    }

    #[Test]
    public function theFormKeyTakesPrecedenceOverNestedInput(): void
    {
        $request = Request::create('/?filter[profile.city]=Lyon&filter[profile][city]=Paris');
        request()->replace($request->query());

        $names = SelectorTestUser::filter()->pluck('name');

        $this->assertSame(['Amy'], $names->all());
    }

    #[Test]
    public function nestedInputAlsoFiltersByCity(): void
    {
        request()->replace(Request::create('/?filter[profile][city]=Paris')->query());

        $names = SelectorTestUser::filter()->pluck('name');

        $this->assertSame(['Zoe'], $names->all());
    }

    #[Test]
    public function relatedFilterBindsTheCityWithoutChangingTheRelationConstraint(): void
    {
        $city = "L'Haÿ-les-Roses";

        DB::table('selector_test_profiles')
            ->whereIn('city', ['Berlin', 'Lyon'])
            ->update(['city' => $city]);

        request()->replace(['filter' => ['profile.city' => $city]]);

        $query = SelectorTestUser::filter();

        $this->assertStringNotContainsString($city, $query->toSql());
        $this->assertSame([$city, true], $query->getBindings());
        $this->assertSame(['Amy'], $query->pluck('name')->all());
    }

    #[Test]
    public function jsonFilterTreatsQuotedTextAsAValue(): void
    {
        $value = "O'Reilly; -- draft";

        DB::table('selector_test_users')->where('name', 'Amy')->update([
            'metadata' => json_encode(['section.name' => $value]),
        ]);

        request()->replace(['filter' => ['metadata->section.name' => $value]]);

        $query = SelectorTestUser::filter();

        $this->assertStringNotContainsString($value, $query->toSql());
        $this->assertSame([$value], $query->getBindings());
        $this->assertSame(['Amy'], $query->pluck('name')->all());
    }

    #[Test]
    public function unpublishedProfilesDoNotMatchTheCityFilter(): void
    {
        request()->replace(['filter' => ['profile.city' => 'Berlin']]);

        $names = SelectorTestUser::filter()->pluck('name');

        $this->assertSame([], $names->all());
    }

    #[Test]
    public function aSingleScoreMatchesOnlyProfilesWithThatScore(): void
    {
        request()->replace(['filter' => ['profiles.score' => '5']]);

        $this->assertSame(['Amy'], SelectorTestUser::filter()->pluck('name')->all());
    }

    #[Test]
    public function bothScoreBoundsMustMatchTheSameProfile(): void
    {
        // Zoe has scores of 1 and 9. Only Amy has a score inside the range.
        $request = Request::create('/?filter[profiles.score][from]=3&filter[profiles.score][to]=7');
        request()->replace($request->query());

        $names = SelectorTestUser::filter()->pluck('name');

        $this->assertSame(['Amy'], $names->all());
    }

    #[Test]
    public function anUnsupportedValueDoesNotRequireTheRelationship(): void
    {
        request()->replace(['filter' => ['profile.city' => ['Lyon']]]);

        $this->assertSame(['Amy', 'Max', 'Zoe'], SelectorTestUser::filter()->orderBy('name')->pluck('name')->all());
    }

    #[Test]
    public function emptyRangesIncludeUsersWithoutRelatedRows(): void
    {
        request()->replace(['filter' => [
            'profiles.score'       => ['from' => '', 'to' => null],
            'profiles.reviewed_on' => ['from' => '', 'to' => null],
        ]]);

        $names = SelectorTestUser::filter()
            ->orderBy('name')
            ->pluck('name');

        $this->assertSame(['Amy', 'Max', 'Zoe'], $names->all());
    }

    /** @param list<string> $expected */
    #[Test]
    #[TestWith(['to', ['Amy']])]
    #[TestWith(['from', ['Amy', 'Zoe']])]
    public function zeroIsAValidScoreBound(string $bound, array $expected): void
    {
        DB::table('selector_test_profiles')->where('city', 'Lyon')->update(['score' => 0]);

        $request = Request::create("/?filter[profiles.score][$bound]=0");
        request()->replace($request->query());

        $names = SelectorTestUser::filter()
            ->orderBy('name')
            ->pluck('name');

        $this->assertSame($expected, $names->all());
    }

    #[Test]
    public function sortingQualifiesRelatedJsonColumnsWithDottedKeys(): void
    {
        Schema::table('selector_test_profiles', function (Blueprint $table): void {
            $table->json('metadata')->nullable();
        });
        DB::table('selector_test_profiles')->where('city', 'Paris')->update(['metadata' => '{"section.name":"Alpha"}']);
        DB::table('selector_test_profiles')->where('city', 'Lyon')->update(['metadata' => '{"section.name":"Zulu"}']);
        $column = 'joinedProfile.metadata->section.name';
        request()->replace(['sort' => $column]);

        $names = SelectorTestUser::filterOnly(sortableBy: [$column])
            ->whereIn('name', ['Amy', 'Zoe'])
            ->pluck('name');

        $this->assertSame(['Zoe', 'Amy'], $names->all());
    }

    #[Test]
    public function sortingKeepsTheJoinAndBindingsOfTheRelationship(): void
    {
        request()->replace(['sort' => 'joinedProfile.city']);

        $names = SelectorTestUser::filterOnly(sortableBy: ['joinedProfile.city'])
            ->whereIn('name', ['Amy', 'Zoe'])
            ->pluck('name');

        $this->assertSame(['Amy', 'Zoe'], $names->all());
    }

    #[Test]
    public function qualifiedColumnsWorkForBothFilteringAndSorting(): void
    {
        $column = 'selector_test_users.name';
        request()->replace(['sort' => $column, 'filter' => [$column => ['Zoe', 'Amy']]]);

        $query = SelectorTestUser::filterOnly(
            filterableBy: [$column => WhereIn::class],
            sortableBy: [$column],
        );

        $this->assertSame(['Amy', 'Zoe'], $query->pluck('name')->all());
    }

    #[Test]
    public function hasOneSortRespectsTheRelationAndPreservesSortPriority(): void
    {
        request()->replace(['sort' => ['profile.city', '-id', '-profile.city']]);

        $page = SelectorTestUser::filter()->select('name')->paginate(10);

        $this->assertSame(['Zoe', 'Amy', 'Max'], $page->pluck('name')->all());
        $this->assertSame(3, $page->total());
    }

    #[Test]
    public function sortingAndEagerLoadingUseTheSameLatestProfile(): void
    {
        request()->replace(['sort' => '-latestProfile.city']);

        $users = SelectorTestUser::filter()
            ->with('latestProfile')
            ->has('latestProfile')
            ->get();

        $this->assertSame(['Paris', 'Lyon'], $users->pluck('latestProfile.city')->all());
    }

    /** @param list<string> $expected */
    #[Test]
    #[TestWith(['Berlin', []])]
    #[TestWith(['Paris', ['Zoe']])]
    public function cityFilterUsesOnlyTheLatestProfile(string $city, array $expected): void
    {
        request()->replace(['filter' => ['latestProfile.city' => $city]]);

        $names = SelectorTestUser::filter()->pluck('name');

        $this->assertSame($expected, $names->all());
    }

    private function createConflictingJsonKeys(): void
    {
        // The literal key and the nested path produce opposite orders.
        DB::table('selector_test_users')->where('name', 'Zoe')->update([
            'metadata' => '{"section.name":"Zulu","section":{"name":"Alpha"}}',
        ]);

        DB::table('selector_test_users')->where('name', 'Amy')->update([
            'metadata' => '{"section.name":"Alpha","section":{"name":"Zulu"}}',
        ]);
    }

    #[Test]
    public function sortingPreservesADotInADeclaredJsonKey(): void
    {
        $this->createConflictingJsonKeys();

        request()->replace(['sort' => 'metadata->section.name']);

        $names = SelectorTestUser::filter()
            ->whereIn('name', ['Zoe', 'Amy'])
            ->pluck('name');

        $this->assertSame(['Amy', 'Zoe'], $names->all());
    }

    #[Test]
    public function filteringPreservesADotInADeclaredJsonKey(): void
    {
        $this->createConflictingJsonKeys();

        request()->replace(['filter' => ['metadata->section.name' => 'Zulu']]);

        $names = SelectorTestUser::filter()->pluck('name');

        $this->assertSame(['Zoe'], $names->all());
    }

    #[Test]
    public function hasOneSortUsesTheSameProfileAsEagerLoading(): void
    {
        request()->replace(['sort' => 'orderedProfile.city']);

        $query = SelectorTestUser::with('orderedProfile')
            ->has('orderedProfile')
            ->filter();

        $this->assertStringContainsString('limit 1)', $query->toSql());
        $cities = $query->get()->pluck('orderedProfile.city');

        $this->assertSame(['Paris'], $query->getBindings());
        $this->assertSame(['Lyon', 'Paris'], $cities->all());
    }

    #[Test]
    public function selfRelationSortAppliesQualifiedConditionsToTheRelatedRow(): void
    {
        DB::table('selector_test_profiles')->insert([
            ['user_id' => 1, 'city' => 'Athens', 'published' => true, 'score' => 4],
            ['user_id' => 1, 'city' => 'Vienna', 'published' => false, 'score' => 6],
        ]);

        request()->replace(['sort' => 'publishedSibling.city']);

        $profiles = SelectorTestProfile::with('publishedSibling')
            ->filter()
            ->get();

        $this->assertSame(
            ['Athens', 'Athens', 'Athens', 'Athens', 'Lyon'],
            $profiles->pluck('publishedSibling.city')->all(),
        );
    }

    #[Test]
    public function joinedSelfRelationsRequireACustomSorter(): void
    {
        request()->replace(['sort' => 'joinedSibling.city']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Sorting a joined self-relation [joinedSibling] requires a custom sorter.');

        SelectorTestProfile::filterOnly(sortableBy: ['joinedSibling.city']);
    }

    #[Test]
    #[TestWith(['profiles.city'])]
    #[TestWith(['owner.name'])]
    #[TestWith(['missing.name'])]
    public function unsupportedRelationshipSortsRequireACustomSorter(string $sort): void
    {
        request()->replace(['sort' => $sort]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("Sort [$sort] requires a HasOne or BelongsTo relationship or a custom sorter.");

        SelectorTestUser::filterOnly(sortableBy: [$sort]);
    }

    #[Test]
    public function belongsToSortUsesTheRelatedColumn(): void
    {
        request()->replace(['sort' => 'user.name']);

        $cities = SelectorTestProfile::filter()
            ->defaultSort('id')
            ->pluck('city');

        $this->assertSame(['Lyon', 'Berlin', 'Paris'], $cities->all());
    }

    #[Test]
    public function declaringARelatedSelectorDoesNotAllowSiblingColumns(): void
    {
        request()->replace([
            'filter' => ['profile.score' => 5],
            'sort'   => '-profile.score',
        ]);

        $names = SelectorTestUser::filter()
            ->orderBy('id')
            ->pluck('name');

        $this->assertSame(['Zoe', 'Amy', 'Max'], $names->all());
    }

    #[Test]
    public function nestedRelationshipFiltersUseTheFinalColumn(): void
    {
        request()->replace(['filter' => ['profile.user.name' => 'Zoe']]);

        $query = SelectorTestUser::filterOnly(filterableBy: ['profile.user.name' => Where::class]);

        $this->assertSame(['Zoe'], $query->pluck('name')->all());
    }

    #[Test]
    public function jsonSortingCombinesWithAnArrayIndexFilter(): void
    {
        request()->replace([
            'filter' => ['metadata->languages->0' => 'en'],
            'sort'   => 'metadata->rank',
        ]);

        $names = SelectorTestUser::filter()->pluck('name');

        $this->assertSame(['Max', 'Amy'], $names->all());
    }
}

#[FilterableBy([
    'profile.city'           => Where::class,
    'latestProfile.city'     => Where::class,
    'metadata->section.name' => Where::class,
    'profiles.score'         => Range::class,
    'profiles.reviewed_on'   => DateRange::class,
    'metadata->languages->0' => Where::class,
])]
#[SortableBy([
    'profile.city',
    'orderedProfile.city',
    'latestProfile.city',
    'metadata->rank',
    'metadata->section.name',
])]
class SelectorTestUser extends Model
{
    use Filterable;

    protected $table = 'selector_test_users';

    /** @return HasOne<SelectorTestProfile, $this> */
    public function joinedProfile(): HasOne
    {
        return $this->hasOne(SelectorTestProfile::class, 'user_id')
            ->join('selector_test_users as owners', function (JoinClause $join): void {
                $join->on('owners.id', '=', 'selector_test_profiles.user_id')->where('owners.name', '!=', 'Max');
            })
            ->whereNotNull('owners.name')
            ->where('published', true);
    }

    /** @return HasOne<SelectorTestProfile, $this> */
    public function orderedProfile(): HasOne
    {
        return $this->hasOne(SelectorTestProfile::class, 'user_id')
            ->orderByRaw('city = ? desc', ['Paris'])
            ->latest('id');
    }

    /** @return HasOne<SelectorTestProfile, $this> */
    public function profile(): HasOne
    {
        return $this->hasOne(SelectorTestProfile::class, 'user_id')->where('published', true);
    }

    /** @return HasOne<SelectorTestProfile, $this> */
    public function latestProfile(): HasOne
    {
        return $this->hasOne(SelectorTestProfile::class, 'user_id')->latestOfMany();
    }

    /** @return MorphTo<Model, $this> */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return HasMany<SelectorTestProfile, $this> */
    public function profiles(): HasMany
    {
        return $this->hasMany(SelectorTestProfile::class, 'user_id');
    }
}

#[Includable(['user', 'publishedSibling'])]
#[SortableBy(['user.name', 'publishedSibling.city'])]
class SelectorTestProfile extends Model
{
    use Filterable;

    protected $table = 'selector_test_profiles';

    /** @return HasOne<SelectorTestProfile, $this> */
    public function joinedSibling(): HasOne
    {
        return $this->publishedSibling()->join('selector_test_users', 'selector_test_users.id', 'selector_test_profiles.user_id');
    }

    /** @return HasOne<SelectorTestProfile, $this> */
    public function publishedSibling(): HasOne
    {
        return $this->hasOne(self::class, 'user_id', 'user_id')
            ->where('selector_test_profiles.published', true)
            ->latest('selector_test_profiles.id');
    }

    /** @return BelongsTo<SelectorTestUser, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(SelectorTestUser::class);
    }
}
