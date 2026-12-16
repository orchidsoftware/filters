<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Orchestra\Testbench\TestCase;
use Orchid\Filters\HttpFilter;
use Orchid\Filters\QueryFilter;
use Orchid\Filters\Tests\Fixtures\FilteredPost;
use Orchid\Filters\Tests\Fixtures\FilteredUser;
use Orchid\Filters\Types\Where;

class LocalOptionsTest extends TestCase
{
    public function testComputedColumnCanBeSortedLocally(): void
    {
        request()->replace([
            'sort' => '-posts_count',
        ]);

        $query = FilteredUser::query()
            ->withCount('posts')
            ->filter(
                sortableBy: ['posts_count'],
            );

        $this->assertStringContainsString(
            'order by "posts_count" desc',
            $query->toSql(),
        );
    }

    public function testLocalFiltersReplaceModelFiltersButKeepModelSorts(): void
    {
        request()->replace([
            'filter' => ['title' => 'Orchid', 'author_id' => 42],
            'sort'   => '-title',
        ]);

        $query = FilteredPost::filter(
            filterableBy: ['title' => Where::class],
        );

        $this->assertSame(
            'select * from "posts" where "title" = ? order by "title" desc',
            $query->toSql(),
        );

        $this->assertSame(['Orchid'], $query->getBindings());
    }

    public function testSortingContinuesOnTheBuilderReturnedByAFilter(): void
    {
        request()->replace(['sort' => '-title']);

        $filters = ['published_at' => PublishedPosts::class];
        $sql = 'select * from "posts" where "published_at" is not null order by "title" desc';

        $this->assertSame($sql, FilteredPost::filter(filterableBy: $filters)->toSql());
        $this->assertSame($sql, FilteredPost::filterOnly(filterableBy: $filters, sortableBy: ['title'])->toSql());
    }

    public function testFilterOnlyDoesNotInheritOmittedLists(): void
    {
        request()->replace([
            'filter' => ['title' => 'Orchid', 'author_id' => 42],
            'sort'   => '-title',
        ]);

        $filtered = FilteredPost::filterOnly(filterableBy: ['title' => Where::class]);
        $sorted = FilteredPost::filterOnly(sortableBy: ['title']);

        $this->assertSame('select * from "posts" where "title" = ?', $filtered->toSql());
        $this->assertSame(['Orchid'], $filtered->getBindings());
        $this->assertSame('select * from "posts" order by "title" desc', $sorted->toSql());
    }

    public function testLocalSortsAreLimitedToOneQuery(): void
    {
        $filter = new HttpFilter(new Request([
            'filter' => ['author_id' => 42],
            'sort'   => ['title', '-views'],
        ]));

        $local = FilteredPost::filter(
            httpFilter: $filter,
            sortableBy: ['views'],
        );

        $ordinary = FilteredPost::filter(httpFilter: $filter);

        $this->assertSame(
            'select * from "posts" where "author_id" = ? order by "views" desc',
            $local->toSql(),
        );

        $this->assertSame(
            'select * from "posts" where "author_id" = ? order by "title" asc',
            $ordinary->toSql(),
        );
    }

    public function testEmptyListsDisableModelFiltersAndSorts(): void
    {
        request()->replace([
            'filter' => ['title' => 'Orchid'],
            'sort'   => '-title',
        ]);

        $query = FilteredPost::filter(
            filterableBy: [],
            sortableBy: [],
        );

        $this->assertSame('select * from "posts"', $query->toSql());
        $this->assertSame([], $query->getBindings());
    }
}

class PublishedPosts extends QueryFilter
{
    public function run(Builder $builder): Builder
    {
        return $builder->clone()->whereNotNull('published_at');
    }
}
