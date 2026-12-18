<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Filtering;

use Illuminate\Http\Request;
use LogicException;
use Orchestra\Testbench\TestCase;
use Orchid\Filters\HttpFilter;
use Orchid\Filters\Tests\Fixtures\FilteredPost;
use Orchid\Filters\Tests\Fixtures\FilteredUser;
use Orchid\Filters\Tests\Fixtures\Role;
use Orchid\Filters\Types\Where;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

class HttpFilterTest extends TestCase
{
    #[Test]
    public function malformedFilterContainerDoesNotDisableValidSorting(): void
    {
        $request = Request::create('/posts?filter=title&sort=-title');

        $query = FilteredPost::filter(httpFilter: new HttpFilter($request));

        $this->assertSame('select * from "posts" order by "title" desc', $query->toSql());
        $this->assertSame([], $query->getBindings());
    }

    #[Test]
    public function mixedJsonSortValuesKeepOnlyDeclaredStringKeys(): void
    {
        $request = Request::create(
            '/posts',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{"sort":[true,false,1,null,["title"],"-title"]}',
        );

        $query = FilteredPost::filterOnly(request: $request, sortableBy: ['1', 'title']);

        $this->assertSame('select * from "posts" order by "title" desc', $query->toSql());
    }

    #[Test]
    public function buildUsesTheInjectedRequestForExplicitFilters(): void
    {
        request()->replace(['filter' => ['title' => 'desk']]);
        $request = Request::create('/posts?filter[title]=book');
        $filter = (new HttpFilter($request))->withOptions(filterableBy: []);

        $query = $filter->build(FilteredPost::query(), [new Where('title')]);

        $this->assertSame(['book'], $query->getBindings());
    }

    #[Test]
    public function invalidFilterBindingsIdentifyTheColumn(): void
    {
        app()->bind(Where::class, fn () => new Request);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Filter [author_id] must resolve to a QueryFilter.');

        FilteredPost::filter();
    }

    #[Test]
    public function failedFiltersRestoreTheirOriginalRequest(): void
    {
        $filter = new class('title') extends Where
        {
            public function shouldApply(): bool
            {
                throw new RuntimeException('Filter failed.');
            }
        };
        $original = $filter->request;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Filter failed.');

        try {
            FilteredPost::filterOnly([$filter], new Request);
        } finally {
            $this->assertSame($original, $filter->request);
        }
    }

    #[Test]
    public function emptyListsDisablePreconfiguredOptionsForOneQuery(): void
    {
        $request = Request::create('/users?filter[name]=Amy&sort=-name&include=posts');
        $filter = (new HttpFilter($request))->withOptions(
            filterableBy: ['name' => Where::class],
            sortableBy: ['name'],
            includable: ['posts'],
        );

        $limited = FilteredUser::filter(httpFilter: $filter, filterableBy: [], sortableBy: [], includable: []);
        $ordinary = FilteredUser::filter(httpFilter: $filter);

        $this->assertSame('select * from "users"', $limited->toSql());
        $this->assertSame([], $limited->getEagerLoads());
        $this->assertSame('select * from "users" where "name" = ? order by "name" desc', $ordinary->toSql());
        $this->assertSame(['Amy'], $ordinary->getBindings());
        $this->assertArrayHasKey('posts', $ordinary->getEagerLoads());
    }

    #[Test]
    public function sortingAloneDoesNotRequireTheFilterableTrait(): void
    {
        $filter = (new HttpFilter(new Request(['sort' => '-name'])))->withOptions(sortableBy: ['name']);

        $this->assertSame('select * from "roles" order by "name" desc', $filter->build(Role::query())->toSql());
    }

    #[Test]
    public function injectedRequestSuppliesBothFiltersAndSorts(): void
    {
        request()->replace(['filter' => ['author_id' => 1]]);

        $request = new Request([
            'filter' => ['author_id' => 2],
            'sort'   => '-title',
        ]);

        $query = FilteredPost::filter(httpFilter: new HttpFilter($request));

        $this->assertSame(
            'select * from "posts" where "author_id" = ? order by "title" desc',
            $query->toSql(),
        );

        $this->assertSame([2], $query->getBindings());
    }

    #[Test]
    public function filtersAndSortsUseTheCurrentJsonInput(): void
    {
        $request = Request::create(
            '/',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{"filter":{"author_id":0},"sort":"-title"}',
        );

        $filter = new HttpFilter($request);

        $this->assertSame(0, $filter->filterValue('author_id'));
        $this->assertSame('desc', $filter->sortDirection('title'));

        $request->replace([
            'filter' => ['author_id' => 42],
            'sort'   => 'title',
        ]);

        $query = FilteredPost::filter(httpFilter: $filter);

        $this->assertSame(
            'select * from "posts" where "author_id" = ? order by "title" asc',
            $query->toSql(),
        );

        $this->assertSame([42], $query->getBindings());
        $this->assertSame(42, $filter->filterValue('author_id'));
        $this->assertSame('asc', $filter->sortDirection('title'));
    }

    #[Test]
    public function reusingTheFilterAfterRemovingTheSortRestoresTheDefaultOrder(): void
    {
        request()->replace(['sort' => '-title']);
        $filter = new HttpFilter;

        $first = FilteredPost::filter(httpFilter: $filter)->defaultSort('id');

        request()->replace([]);

        $second = FilteredPost::filter(httpFilter: $filter)->defaultSort('id');

        $this->assertFalse($filter->isSortedBy('title'));
        $this->assertSame('select * from "posts" order by "title" desc', $first->toSql());
        $this->assertSame('select * from "posts" order by "id" asc', $second->toSql());
    }

    #[Test]
    public function columnAndCustomFiltersReadTheSameRequest(): void
    {
        $request = new Request(['filter' => ['author_id' => 42]]);
        $filter = new HttpFilter($request);

        $request->headers->set('X-Locale', 'fr');

        $query = FilteredPost::filter([PostLocaleFilter::class], $filter);

        $this->assertSame([42, 'fr'], $query->getBindings());
    }

    #[Test]
    public function filterUsesTheCurrentRequestWithoutOverwritingTheOriginal(): void
    {
        $locale = new PostLocaleFilter;
        $locale->request = Request::create('/', server: ['HTTP_X_LOCALE' => 'de']);
        request()->headers->set('X-Locale', 'fr');

        $this->assertSame(['fr'], FilteredPost::filter([$locale])->getBindings());
        $this->assertSame(['fr'], FilteredPost::filter([$locale], new HttpFilter)->getBindings());
        $this->assertSame(['fr'], (new HttpFilter)->build(FilteredPost::query(), [$locale])->getBindings());
        $this->assertSame(['de'], FilteredPost::filterOnly([$locale])->getBindings());
    }

    #[Test]
    public function anInjectedRequestDoesNotLeakIntoTheNextUseOfAFilter(): void
    {
        $locale = new PostLocaleFilter;
        $locale->request = Request::create('/', server: ['HTTP_X_LOCALE' => 'de']);

        $request = Request::create('/', server: ['HTTP_X_LOCALE' => 'fr']);

        $first = FilteredPost::filter([$locale], new HttpFilter($request));
        $second = FilteredPost::filterOnly([$locale]);

        $this->assertSame(['fr'], $first->getBindings());
        $this->assertSame(['de'], $second->getBindings());
    }

    #[Test]
    public function filtersInACollectionReadTheInjectedRequest(): void
    {
        $request = new Request;
        $request->headers->set('X-Locale', 'fr');

        $filters = collect([new PostLocaleFilter]);

        $query = FilteredPost::filter($filters, new HttpFilter($request));

        $this->assertSame(['fr'], $query->getBindings());
    }

    #[Test]
    public function nullFiltersAreIgnored(): void
    {
        request()->replace(['filter' => ['author_id' => null]]);

        $query = FilteredPost::filter();

        $this->assertSame('select * from "posts"', $query->toSql());
    }

    #[Test]
    public function anExactNullKeyTakesPrecedenceOverTheNestedValue(): void
    {
        request()->replace(['filter' => [
            'profile.city' => null,
            'profile'      => ['city' => 'Paris'],
        ]]);

        $filter = new HttpFilter;
        $city = new Where('profile.city');

        $this->assertNull($filter->filterValue('profile.city'));
        $this->assertNull($city->value());
    }

    #[Test]
    public function filterReadsTheUpdatedDottedKey(): void
    {
        $request = new Request(['filter' => ['profile' => ['city' => 'Paris']]]);
        $filter = new HttpFilter($request);

        $request->replace(['filter' => ['profile.city' => 'Lyon']]);

        $this->assertSame('Lyon', $filter->filterValue('profile.city'));
    }
}

class PostLocaleFilter extends Where
{
    public function __construct()
    {
        parent::__construct('locale');
    }

    protected function input(): mixed
    {
        return $this->request->header('X-Locale');
    }
}
