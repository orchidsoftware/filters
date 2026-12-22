<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Attributes;

use Illuminate\Http\Request;
use Orchestra\Testbench\TestCase;
use Orchid\Filters\Attributes\FilterableBy;
use Orchid\Filters\Tests\Fixtures\FilteredUser;
use Orchid\Filters\Tests\Fixtures\NameFilter;
use Orchid\Filters\Types\Search;
use Orchid\Filters\Types\Where;
use PHPUnit\Framework\Attributes\Test;

class ConfiguredFiltersTest extends TestCase
{
    #[Test]
    public function searchGroupsItsColumnsAlongsideOtherFilters(): void
    {
        request()->replace(['filter' => ['active' => 1, 'term' => 'desk', 'query' => 'ignored']]);

        $query = SearchableUser::filter();

        $this->assertSame(
            'select * from "users" where "active" = ? and '
            .'("users"."name" like ? or "users"."code" like ? or "users"."note" like ?)',
            $query->toSql(),
        );
        $this->assertSame([1, '%desk%', '%desk%', '%desk%'], $query->getBindings());
    }

    #[Test]
    public function searchUsesCaseInsensitiveMatchingForEveryPostgresColumn(): void
    {
        config(['database.default' => 'pgsql']);
        request()->replace(['filter' => ['term' => 'Desk']]);

        $query = SearchableUser::filter();

        $this->assertSame(3, substr_count($query->toSql(), ' ilike ?'));
        $this->assertSame(['%Desk%', '%Desk%', '%Desk%'], $query->getBindings());
    }

    #[Test]
    public function localKeysAndRequestsDoNotChangeTheOriginalFilter(): void
    {
        request()->replace(['filter' => ['query' => 'original']]);
        $search = new Search(['name']);

        $query = FilteredUser::filterOnly(
            request: new Request(['filter' => ['term' => '0', 'query' => 'ignored']]),
            filterableBy: ['term' => $search],
        );

        $this->assertSame(['%0%'], $query->getBindings());
        $this->assertSame(['%original%'], FilteredUser::filterOnly([$search])->getBindings());
    }

    #[Test]
    public function customQueryFiltersKeepTheirOwnRequestParameters(): void
    {
        request()->replace(['name' => 'Taylor']);

        $query = FilteredUser::filter(filterableBy: ['contact' => new NameFilter]);

        $this->assertSame(['Taylor'], $query->getBindings());
    }

    #[Test]
    public function aLocalAllowlistCanReplaceConfiguredFilters(): void
    {
        request()->replace(['filter' => ['term' => 'desk', 'id' => 7]]);

        $query = SearchableUser::filter(filterableBy: ['id' => new Where('other')]);

        $this->assertSame('select * from "users" where "id" = ?', $query->toSql());
        $this->assertSame([7], $query->getBindings());
    }
}

#[FilterableBy([
    'active' => Where::class,
    'term'   => new Search(['name', 'code', 'note']),
])]
class SearchableUser extends FilteredUser {}
