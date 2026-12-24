<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Attributes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use LogicException;
use Orchestra\Testbench\TestCase;
use Orchid\Filters\Attributes\FilterableBy;
use Orchid\Filters\ColumnFilter;
use Orchid\Filters\Tests\Fixtures\FilteredUser;
use Orchid\Filters\Types\Where;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;

class ConfiguredColumnTest extends TestCase
{
    #[Test]
    public function theAttributeKeyIsTheOnlyInputName(): void
    {
        request()->replace(['filter' => ['term' => 'Ada', 'query' => 'ignored', 'active' => 1]]);

        $query = SearchableUser::filter();

        $this->assertSame('select * from "users" where ("name" like ? or "email" like ?) and "active" = ?', $query->toSql());
        $this->assertSame(['%Ada%', '%Ada%', 1], $query->getBindings());
    }

    #[Test]
    public function configurationDoesNotNeedAnHttpRequest(): void
    {
        $request = request();
        app()->forgetInstance('request');

        try {
            $attribute = (new ReflectionClass(SearchableUser::class))->getAttributes(FilterableBy::class)[0];
            $map = $attribute->newInstance()->columns;
        } finally {
            app()->instance('request', $request);
        }

        $query = FilteredUser::filterOnly(
            request: new Request(['filter' => ['term' => '0']]),
            filterableBy: $map,
        );

        $this->assertSame(['%0%', '%0%'], $query->getBindings());
    }

    #[Test]
    public function deferredConditionsKeepTheirOwnKeysAndRequests(): void
    {
        $search = new Search(['title']);
        $map = ['posts.first' => $search, 'posts.second' => $search, 'posts.status' => Where::class];
        request()->replace(['filter' => ['posts.first' => 'one', 'posts.second' => 'two', 'posts.status' => 'draft']]);

        $first = FilteredUser::filterOnly(filterableBy: $map);
        $next = FilteredUser::filterOnly(
            request: new Request(['filter' => ['posts' => ['second' => 'next']]]),
            filterableBy: $map,
        );

        $this->assertSame(1, substr_count($first->toSql(), 'exists ('));
        $this->assertSame(['%one%', '%two%', 'draft'], $first->getBindings());
        $this->assertSame(['%next%'], $next->getBindings());
    }

    #[Test]
    public function anExplicitColumnCannotBeSilentlyReplaced(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('status');

        FilteredUser::filterOnly(filterableBy: ['state' => new Where('status')]);
    }

    #[Test]
    public function anUnboundFilterRequiresAKey(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('filterableBy');

        FilteredUser::filter([new Search(['name'])]);
    }

    #[Test]
    public function filterOnlyPreservesTheOriginalRequestUnlessOverridden(): void
    {
        request()->replace(['filter' => ['status' => 'ambient']]);
        $filter = new Where('status');
        $filter->request = new Request(['filter' => ['status' => 'original']]);
        $map = ['status' => $filter];
        $request = new Request(['filter' => ['status' => 'override']]);

        $query = FilteredUser::filterOnly(request: $request, filterableBy: $map);

        $this->assertSame(['override'], $query->getBindings());
        $this->assertSame(['original'], FilteredUser::filterOnly(filterableBy: $map)->getBindings());
        $this->assertSame(['original'], FilteredUser::filterOnly([$filter])->getBindings());
    }
}

#[FilterableBy([
    'term'   => new Search(['name', 'email']),
    'active' => Where::class,
])]
class SearchableUser extends FilteredUser {}

final class Search extends ColumnFilter
{
    /** @param list<string> $columns */
    public function __construct(private readonly array $columns) {}

    protected function apply(Builder $query, string $column): void
    {
        $query->whereAny($this->columns, 'like', "%{$this->value()}%");
    }
}
