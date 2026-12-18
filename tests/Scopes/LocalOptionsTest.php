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
use PHPUnit\Framework\Attributes\Test;

class LocalOptionsTest extends TestCase
{
    #[Test]
    public function filteringKeepsMacrosRegisteredOnTheBaseQuery(): void
    {
        $base = FilteredPost::query();
        $base->macro('published', fn (Builder $query) => $query->whereNotNull('published_at'));
        request()->replace(['filter' => ['author_id' => 7]]);

        $filtered = $base->filter();

        $this->assertTrue($filtered->hasMacro('published'));
        $this->assertSame([7], $filtered->getBindings());
    }

    #[Test]
    public function alternativeSearchTermsStayInsideTheAuthorConstraint(): void
    {
        $search = new class extends QueryFilter
        {
            public function run(Builder $builder): Builder
            {
                $term = $this->request->input('search');

                return $builder->where('title', $term)->orWhere('summary', $term);
            }
        };
        request()->replace(['search' => 'desk']);

        $query = FilteredPost::query()->where('author_id', 7)->filterOnly([$search]);

        $this->assertSame(
            'select * from "posts" where "author_id" = ? and ("title" = ? or "summary" = ?)',
            $query->toSql(),
        );
        $this->assertSame([7, 'desk', 'desk'], $query->getBindings());
    }

    #[Test]
    public function requestKeyOrderDoesNotChangeTheQueryOrBindings(): void
    {
        $parameters = ['title' => 'desk', 'author_id' => 7, 'status' => 'draft,public'];
        $first = new HttpFilter(new Request(['filter' => $parameters, 'sort' => '-title']));
        $second = new HttpFilter(new Request(['sort' => '-title', 'filter' => array_reverse($parameters)]));

        $query = FilteredPost::filter(httpFilter: $first);
        $reordered = FilteredPost::filter(httpFilter: $second);

        $this->assertSame($query->toSql(), $reordered->toSql());
        $this->assertSame([7, '%desk%', 'draft', 'public'], $reordered->getBindings());
    }

    #[Test]
    public function computedColumnCanBeSortedLocally(): void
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

    #[Test]
    public function localFiltersReplaceModelFiltersButKeepModelSorts(): void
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

    #[Test]
    public function sortingContinuesOnTheBuilderReturnedByAFilter(): void
    {
        request()->replace(['sort' => '-title']);

        $filters = ['published_at' => PublishedPosts::class];
        $sql = 'select * from "posts" where "published_at" is not null order by "title" desc';

        $this->assertSame($sql, FilteredPost::filter(filterableBy: $filters)->toSql());
        $this->assertSame($sql, FilteredPost::filterOnly(filterableBy: $filters, sortableBy: ['title'])->toSql());
    }

    #[Test]
    public function filterOnlyDoesNotInheritOmittedLists(): void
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

    #[Test]
    public function localSortsAreLimitedToOneQuery(): void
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

    #[Test]
    public function emptyListsDisableModelFiltersAndSorts(): void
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
