<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Sorting;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use Orchid\Filters\Attributes\SortableBy;
use Orchid\Filters\Filterable;
use Orchid\Filters\HttpFilter;
use Orchid\Filters\Types\Like;
use Orchid\Filters\Types\Range;
use Orchid\Filters\Types\Where;
use Orchid\Filters\Types\WhereIn;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

class SortableByTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('sortable_test_rows', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('ordering_name');
            $table->json('metadata');
        });

        // A sort by rank reverses insertion order. The nested name reverses the literal key.
        DB::table('sortable_test_rows')->insert([
            [
                'name'          => 'Beta',
                'ordering_name' => 'Alpha',
                'metadata'      => json_encode([
                    'rank'         => 2,
                    'priority'     => 2,
                    'scores'       => [9],
                    'section.name' => 2,
                    'section'      => ['name' => 1],
                ]),
            ],
            [
                'name'          => 'Alpha',
                'ordering_name' => 'Beta',
                'metadata'      => json_encode([
                    'rank'         => 1,
                    'priority'     => 1,
                    'scores'       => [2],
                    'section.name' => 1,
                    'section'      => ['name' => 2],
                ]),
            ],
        ]);
    }

    // Orchid leaves column names as declared. Applications must resolve conflicts introduced by custom joins.
    private function createProfilesWithConflictingColumns(): void
    {
        Schema::create('sortable_test_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('row_id');
            $table->string('name');
            $table->string('city');
        });

        $rows = SortableTestRow::query()->pluck('id', 'name');
        DB::table('sortable_test_profiles')->insert([
            ['row_id' => $rows['Alpha'], 'name' => 'Beta', 'city' => 'Riga'],
            ['row_id' => $rows['Beta'], 'name' => 'Alpha', 'city' => 'Oslo'],
        ]);
    }

    /** @param class-string<Where|Like|WhereIn|Range> $filter */
    #[Test]
    #[TestWith(['name', Where::class, 'Alpha'])]
    #[TestWith(['name', Like::class, 'lph'])]
    #[TestWith(['name', WhereIn::class, 'Alpha,Gamma'])]
    #[TestWith(['id', Range::class, ['from' => 0]])]
    public function customJoinLeavesUnqualifiedFilterColumnsAmbiguous(
        string $column, string $filter, mixed $value,
    ): void {
        $this->createProfilesWithConflictingColumns();
        request()->replace(['filter' => [$column => $value], 'sort' => 'profile.city']);

        $query = ProfileSortableTestRow::filter(filterableBy: [$column => $filter]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage("ambiguous column name: $column");

        $query->pluck('sortable_test_profiles.city');
    }

    /** @param class-string<Where|Like|WhereIn> $filter */
    #[Test]
    #[TestWith([Where::class, 'Alpha'])]
    #[TestWith([Like::class, 'lph'])]
    #[TestWith([WhereIn::class, 'Alpha,Gamma'])]
    public function qualifiedFilterUsesTheBaseNameAfterACustomJoin(string $filter, string $value): void
    {
        $this->createProfilesWithConflictingColumns();
        $column = 'sortable_test_rows.name';
        request()->replace(['filter' => [$column => $value], 'sort' => 'profile.city']);

        $query = ProfileSortableTestRow::filter(filterableBy: [$column => $filter]);

        $this->assertSame(['Riga'], $query->pluck('sortable_test_profiles.city')->all());
    }

    #[Test]
    public function qualifiedRangeUsesTheBaseIdAfterACustomJoin(): void
    {
        $this->createProfilesWithConflictingColumns();
        $column = 'sortable_test_rows.id';
        $id = SortableTestRow::query()->where('name', 'Alpha')->sole()->getKey();
        request()->replace(['filter' => [$column => ['from' => $id]], 'sort' => 'profile.city']);

        $query = ProfileSortableTestRow::filter(filterableBy: [$column => Range::class]);

        $this->assertSame(['Riga'], $query->pluck('sortable_test_profiles.city')->all());
    }

    #[Test]
    public function customJoinLeavesAnUnqualifiedSortColumnAmbiguous(): void
    {
        $this->createProfilesWithConflictingColumns();
        request()->replace(['sort' => ['name', 'profile.city']]);

        $query = ProfileSortableTestRow::filterOnly(sortableBy: ['name', 'profile.city' => ProfileCitySort::class]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('ambiguous column name: name');

        $query->pluck('sortable_test_profiles.city');
    }

    #[Test]
    public function qualifiedSortUsesTheBaseNameAfterACustomJoin(): void
    {
        $this->createProfilesWithConflictingColumns();
        $column = 'sortable_test_rows.name';
        request()->replace(['sort' => [$column, 'profile.city']]);

        $query = ProfileSortableTestRow::filterOnly(sortableBy: [$column, 'profile.city' => ProfileCitySort::class]);

        $this->assertSame(['Riga', 'Oslo'], $query->pluck('sortable_test_profiles.city')->all());
    }

    #[Test]
    public function lazyChunksKeepTheRequestedOrder(): void
    {
        request()->replace(['sort' => 'name']);

        $names = SortableTestRow::filter()->lazy(1)->pluck('name');

        $this->assertSame(['Alpha', 'Beta'], $names->all());
    }

    #[Test]
    public function requestedOrderFollowsTheExistingRawOrderAndKeepsItsBinding(): void
    {
        request()->replace(['sort' => 'name']);

        $query = SortableTestRow::query()->orderByRaw('name = ? desc', ['Beta'])->filter();

        $this->assertStringEndsWith('order by name = ? desc, "name" asc', $query->toSql());
        $this->assertSame(['Beta'], $query->getBindings());
    }

    #[Test]
    public function repeatedPlainSortKeepsTheFirstPositionAndLastDirection(): void
    {
        request()->replace(['sort' => ['name', 'id', '-name']]);

        $this->assertStringEndsWith('order by "name" desc, "id" asc', SortableTestRow::filter()->toSql());
    }

    #[Test]
    public function anUndeclaredSortCannotOverrideTheDeclaredJsonPath(): void
    {
        request()->replace(['sort' => ['metadata.rank', '-metadata->rank']]);

        $filter = new HttpFilter;
        $names = SortableTestRow::filter(httpFilter: $filter)->pluck('name');

        $this->assertSame('desc', $filter->sortDirection('metadata->rank'));
        $this->assertSame(['Beta', 'Alpha'], $names->all());
    }

    #[Test]
    public function sortingByALiteralDotDoesNotMarkTheNestedKeyAsSorted(): void
    {
        request()->replace(['sort' => 'metadata->section.name']);

        $filter = new HttpFilter;

        $this->assertSame('asc', $filter->sortDirection('metadata->section.name'));
        $this->assertNull($filter->sortDirection('metadata->section->name'));
    }

    /** @param list<string> $expected */
    #[Test]
    #[TestWith(['metadata->rank', ['Alpha', 'Beta']])]
    #[TestWith(['-metadata->rank', ['Beta', 'Alpha']])]
    public function declaredJsonPathSortsByRank(string $sort, array $expected): void
    {
        request()->replace(['sort' => $sort]);

        $names = SortableTestRow::filter()->pluck('name');

        $this->assertSame($expected, $names->all());
    }

    #[Test]
    #[TestWith(['metadata->scores->0', 'asc'])]
    #[TestWith(['-metadata->scores->0', 'desc'])]
    public function sortByTheFirstScore(string $sort, string $direction): void
    {
        request()->replace(['sort' => $sort]);

        $this->assertStringContainsString(
            "order by json_extract(\"metadata\", '$.\"scores\"[0]') $direction",
            SortableTestRow::filter()->toSql(),
        );
    }

    #[Test]
    #[TestWith(['metadata.rank'])]
    #[TestWith(['metadata.section.name'])]
    #[TestWith(['metadata.scores.0'])]
    #[TestWith(['-metadata.scores.0'])]
    #[TestWith(['metadata.scores[0]'])]
    #[TestWith(['metadata->scores[0]'])]
    public function onlyDeclaredJsonPathsAreSortable(string $sort): void
    {
        request()->replace(['sort' => $sort]);

        $this->assertSame('select * from "sortable_test_rows"', SortableTestRow::filter()->toSql());
    }

    #[Test]
    public function customSortMustResolveToACallable(): void
    {
        request()->replace(['sort' => 'title']);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('must be callable');

        SortableTestRow::filterOnly(sortableBy: ['title' => \stdClass::class]);
    }

    #[Test]
    public function declaredJsonPathDoesNotAllowSiblingPaths(): void
    {
        request()->replace(['sort' => 'metadata->priority']);

        $names = SortableTestRow::filter()
            ->defaultSort('id')
            ->pluck('name');

        $this->assertSame(['Beta', 'Alpha'], $names->all());
    }

    #[Test]
    public function explicitSortUsesTheColumnsOfASubquery(): void
    {
        request()->replace(['sort' => '-id']);

        $projection = (new SortableTestRow)->setTable('sortable_projection');

        $ids = $projection->newQuery()
            ->fromSub(DB::table('sortable_test_rows')->select('id'), 'projection')
            ->filter()
            ->pluck('id')
            ->all();

        $this->assertSame([2, 1], $ids);
    }

    /** @param class-string<HttpFilter> $filter */
    #[Test]
    #[TestWith([HttpFilter::class])]
    #[TestWith([OrderingNameHttpFilter::class])]
    public function declaredJsonKeyPreservesALiteralDot(string $filter): void
    {
        request()->replace(['sort' => 'metadata->section.name']);

        $names = SortableTestRow::filter(httpFilter: new $filter)
            ->defaultSort('id')
            ->pluck('name');

        $this->assertSame(['Alpha', 'Beta'], $names->all());
    }

    #[Test]
    public function arrowsSelectTheNestedJsonKey(): void
    {
        request()->replace(['sort' => 'metadata->section->name']);

        $names = SortableTestRow::filter()
            ->defaultSort('id', 'desc')
            ->pluck('name');

        $this->assertSame(['Beta', 'Alpha'], $names->all());
    }

    #[Test]
    #[TestWith(['name.foo'])]
    #[TestWith(['name->foo'])]
    #[TestWith(['metadata->priority'])]
    #[TestWith(['metadata.rank'])]
    #[TestWith(['metadata.scores[first]'])]
    #[TestWith(['metadata->scores[0]extra'])]
    #[TestWith(['unlisted.scores.0'])]
    public function allowingAColumnDoesNotAllowPathsBelowIt(string $sort): void
    {
        request()->replace(['sort' => $sort]);

        $query = SortableTestRow::filterOnly(sortableBy: ['name', 'metadata'])->defaultSort('id');

        $this->assertSame('select * from "sortable_test_rows" order by "id" asc', $query->toSql());
        $this->assertSame(['Beta', 'Alpha'], $query->pluck('name')->all());
    }

    #[Test]
    public function aLiteralDotDoesNotMatchANestedJsonKey(): void
    {
        request()->replace(['sort' => 'metadata->section.name']);

        $query = SortableTestRow::filterOnly(sortableBy: ['metadata->section->name']);

        $this->assertSame('select * from "sortable_test_rows"', $query->toSql());
    }

    #[Test]
    public function declaredJsonColumnSortsByArrayIndexAtTheStartOfAPath(): void
    {
        DB::table('sortable_test_rows')->where('name', 'Beta')->update([
            'metadata' => '[{"scores":[9]}]',
        ]);

        DB::table('sortable_test_rows')->where('name', 'Alpha')->update([
            'metadata' => '[{"scores":[2]}]',
        ]);

        request()->replace(['sort' => 'metadata->0->scores->0']);

        $names = SortableTestRow::filterOnly(sortableBy: ['metadata->0->scores->0'])
            ->defaultSort('id')
            ->pluck('name');

        $this->assertSame(['Alpha', 'Beta'], $names->all());
    }

    #[Test]
    public function explicitPlainSortStillUsesTheInjectedHttpFilter(): void
    {
        request()->replace(['sort' => '-name']);

        $names = SortableTestRow::filter(httpFilter: new OrderingNameHttpFilter)
            ->defaultSort('id')
            ->pluck('name');

        $this->assertSame(['Alpha', 'Beta'], $names->all());
    }

    #[Test]
    public function declaredJsonSortUsesTheInjectedHttpFilter(): void
    {
        DB::table('sortable_test_rows')->insert([
            'name'          => 'Gamma',
            'ordering_name' => 'Aaron',
            'metadata'      => '{"rank":3}',
        ]);

        request()->replace(['sort' => 'metadata->rank']);

        $names = SortableTestRow::filter(httpFilter: new OrderingNameHttpFilter)
            ->defaultSort('id', 'desc')
            ->pluck('name');

        $this->assertSame(['Gamma', 'Beta', 'Alpha'], $names->all());
    }

    /** @param list<string> $expected */
    #[Test]
    #[TestWith(['accounts.name', ['Alpha', 'Beta']])]
    #[TestWith(['-accounts.name', ['Beta', 'Alpha']])]
    public function customSortUsesTheTableAliasAndDirection(string $sort, array $expected): void
    {
        request()->replace(['sort' => $sort]);

        $names = SortableTestRow::query()
            ->from('sortable_test_rows', 'accounts')
            ->filter()
            ->pluck('name');

        $this->assertSame($expected, $names->all());
    }

    #[Test]
    public function repeatedCustomSortKeepsItsPositionAndUsesTheLastDirection(): void
    {
        Schema::create('sortable_test_profiles', function (Blueprint $table): void {
            $table->unsignedBigInteger('row_id');
            $table->string('city');
        });

        DB::table('sortable_test_profiles')->insert([
            ['row_id' => 1, 'city' => 'Oslo'],
            ['row_id' => 2, 'city' => 'Riga'],
        ]);

        request()->replace(['sort' => ['profile.city', 'id', '-profile.city']]);
        $filter = new HttpFilter;

        $names = ProfileSortableTestRow::filter(httpFilter: $filter)
            ->pluck('sortable_test_rows.name');

        $this->assertSame(['Alpha', 'Beta'], $names->all());
        $this->assertSame('desc', $filter->sortDirection('profile.city'));
    }
}

#[SortableBy([
    'id',
    'name',
    'metadata->rank',
    'metadata->scores->0',
    'metadata->section.name',
    'metadata->section->name',
    'accounts.name' => DeclaredColumnSort::class,
])]
class SortableTestRow extends Model
{
    use Filterable;

    protected $table = 'sortable_test_rows';
}

#[SortableBy(['id', 'profile.city' => ProfileCitySort::class])]
class ProfileSortableTestRow extends SortableTestRow {}

final class OrderingNameHttpFilter extends HttpFilter
{
    public static function sanitize(string $column): string
    {
        return match ($column) {
            'name'           => 'ordering_name',
            'metadata->rank' => 'ordering_name',
            default          => parent::sanitize($column),
        };
    }
}

final class DeclaredColumnSort
{
    /**
     * @param Builder<covariant Model> $query
     * @param 'asc'|'desc'             $direction
     */
    public function __invoke(Builder $query, string $property, string $direction): void
    {
        $query->orderBy($property, $direction);
    }
}

final class ProfileCitySort
{
    /**
     * @param Builder<covariant Model> $query
     * @param 'asc'|'desc'             $direction
     */
    public function __invoke(Builder $query, string $property, string $direction): void
    {
        $query->join(
            'sortable_test_profiles',
            'sortable_test_profiles.row_id',
            '=',
            'sortable_test_rows.id',
        );

        $query->orderBy('sortable_test_profiles.city', $direction);
    }
}
