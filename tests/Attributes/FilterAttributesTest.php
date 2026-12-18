<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Attributes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Orchestra\Testbench\TestCase;
use Orchid\Filters\Attributes\FilterableBy;
use Orchid\Filters\Attributes\SortableBy;
use Orchid\Filters\Filterable;
use Orchid\Filters\Types\Like;
use Orchid\Filters\Types\Where;
use PHPUnit\Framework\Attributes\Test;

class FilterAttributesTest extends TestCase
{
    #[Test]
    public function filtersAndSortsAreInheritedThroughMultipleLevels(): void
    {
        request()->replace([
            'filter' => ['name' => 'Taylor'],
            'sort'   => '-id',
        ]);

        $query = InheritedFilterModel::filter();

        $this->assertSame(
            'select * from "users" where "name" like ? order by "id" desc',
            $query->toSql(),
        );
        $this->assertSame(['%Taylor%'], $query->getBindings());
    }

    #[Test]
    public function childFiltersReplaceParentFiltersAndKeepInheritedSorts(): void
    {
        request()->replace([
            'filter' => ['id' => 1, 'email' => 'taylor@example.com'],
            'sort'   => 'name',
        ]);

        $query = ReplacedFiltersModel::filter();

        $this->assertSame(
            'select * from "users" where "email" = ? order by "name" asc',
            $query->toSql(),
        );
        $this->assertSame(['taylor@example.com'], $query->getBindings());
    }

    #[Test]
    public function childSortsReplaceParentSortsAndKeepInheritedFilters(): void
    {
        request()->replace([
            'filter' => ['name' => 'Taylor'],
            'sort'   => ['id', '-email'],
        ]);

        $query = ReplacedSortsModel::filter();

        $this->assertSame(
            'select * from "users" where "name" like ? order by "email" desc',
            $query->toSql(),
        );
        $this->assertSame(['%Taylor%'], $query->getBindings());
    }

    #[Test]
    public function emptyFiltersDisableInheritedFiltersWithoutDisablingSorts(): void
    {
        request()->replace([
            'filter' => ['id' => 1],
            'sort'   => '-name',
        ]);

        $query = EmptyFiltersModel::filter();

        $this->assertSame('select * from "users" order by "name" desc', $query->toSql());
        $this->assertSame([], $query->getBindings());
    }

    #[Test]
    public function emptyAttributesDisableBothInheritedLists(): void
    {
        request()->replace([
            'filter' => ['id' => 1],
            'sort'   => 'name',
        ]);

        $query = EmptyFilterOptionsModel::filter();

        $this->assertSame('select * from "users"', $query->toSql());
        $this->assertSame([], $query->getBindings());
    }

    #[Test]
    public function emptySortsDisableInheritedSortsWithoutDisablingFilters(): void
    {
        request()->replace([
            'filter' => ['id' => 1],
            'sort'   => 'name',
        ]);

        $query = EmptySortsModel::filter();

        $this->assertSame('select * from "users" where "id" = ?', $query->toSql());
        $this->assertSame([1], $query->getBindings());
    }

    #[Test]
    public function missingAttributesAllowNoFiltersOrSorts(): void
    {
        request()->replace([
            'filter' => ['id' => 1],
            'sort'   => 'name',
        ]);

        $query = UnconfiguredFilterModel::filter();

        $this->assertSame('select * from "users"', $query->toSql());
        $this->assertSame([], $query->getBindings());
    }

    #[Test]
    public function explicitSortsCanUseAHandlerForASingleProperty(): void
    {
        request()->replace(['sort' => ['name', '-id']]);

        $query = CustomSortModel::filter();

        $this->assertSame(
            'select * from "users" order by "name" desc, "id" desc',
            $query->toSql(),
        );
    }

    #[Test]
    public function customSortRequiresAnExactPropertyMatch(): void
    {
        request()->replace(['sort' => 'name.path']);

        $query = CustomSortModel::filter();

        $this->assertSame('select * from "users"', $query->toSql());
    }

    #[Test]
    public function undeclaredColumnsCannotBeFilteredOrSorted(): void
    {
        request()->replace([
            'filter' => ['password' => 'secret'],
            'sort'   => '-password',
        ]);

        $query = AttributedFilterModel::filter();

        $this->assertSame('select * from "users"', $query->toSql());
        $this->assertSame([], $query->getBindings());
    }
}

class UnconfiguredFilterModel extends Model
{
    use Filterable;

    protected $table = 'users';
}

#[FilterableBy(['id' => Where::class, 'name' => Like::class])]
#[SortableBy(['id', 'name'])]
class AttributedFilterModel extends UnconfiguredFilterModel {}

class ChildFilterModel extends AttributedFilterModel {}

class InheritedFilterModel extends ChildFilterModel {}

#[FilterableBy(['email' => Where::class])]
class ReplacedFiltersModel extends AttributedFilterModel {}

#[SortableBy(['email'])]
class ReplacedSortsModel extends AttributedFilterModel {}

#[FilterableBy([])]
class EmptyFiltersModel extends AttributedFilterModel {}

#[SortableBy([])]
class EmptySortsModel extends AttributedFilterModel {}

#[FilterableBy([])]
#[SortableBy([])]
class EmptyFilterOptionsModel extends AttributedFilterModel {}

#[SortableBy(['id', 'name' => ReverseSort::class])]
class CustomSortModel extends UnconfiguredFilterModel {}

final class ReverseSort
{
    /**
     * @param Builder<covariant Model> $query
     * @param 'asc'|'desc'             $direction
     */
    public function __invoke(Builder $query, string $property, string $direction): void
    {
        $query->orderBy($property, $direction === 'desc' ? 'asc' : 'desc');
    }
}
