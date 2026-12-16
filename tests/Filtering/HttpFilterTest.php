<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Filtering;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Orchestra\Testbench\TestCase;
use Orchid\Filters\HttpFilter;
use Orchid\Filters\Tests\Fixtures\FilteredPost;
use Orchid\Filters\Tests\Fixtures\Role;
use Orchid\Filters\Types\Like;
use Orchid\Filters\Types\Where;
use Symfony\Component\HttpKernel\Exception\HttpException;

class HttpFilterTest extends TestCase
{
    public function testFailedFiltersRestoreTheirOriginalRequest(): void
    {
        $filter = new Like('title');
        $original = $filter->request;
        $invalid = new Request(['filter' => ['title' => ['invalid']]]);

        try {
            FilteredPost::filterOnly([$filter], $invalid);
            $this->fail('Expected an invalid search term to be rejected.');
        } catch (HttpException $exception) {
            $this->assertSame(400, $exception->getStatusCode());
            $this->assertSame($original, $filter->request);
        }
    }

    public function testSortingAloneDoesNotRequireTheFilterableTrait(): void
    {
        $filter = (new HttpFilter(new Request(['sort' => '-name'])))->withOptions(sortableBy: ['name']);

        $this->assertSame('select * from "roles" order by "name" desc', $filter->build(Role::query())->toSql());
    }

    public function testCustomFiltersCanExtendBothQuerySteps(): void
    {
        $filter = new class extends HttpFilter
        {
            protected function addFiltersToQuery(Builder $builder): HttpFilter
            {
                return parent::addFiltersToQuery($builder->whereNotNull('published_at'));
            }

            protected function addSortsToQuery(Builder $builder): HttpFilter
            {
                parent::addSortsToQuery($builder);
                $builder->orderBy('id');

                return $this;
            }
        };

        request()->replace(['filter' => ['author_id' => 42], 'sort' => '-title']);
        $query = FilteredPost::filter(httpFilter: $filter);

        $this->assertSame(
            'select * from "posts" where "published_at" is not null and "author_id" = ? order by "title" desc, "id" asc',
            $query->toSql(),
        );
    }

    public function testInjectedRequestSuppliesBothFiltersAndSorts(): void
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

    public function testFiltersAndSortsUseTheCurrentJsonInput(): void
    {
        $request = Request::create(
            '/',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{"filter":{"author_id":0},"sort":"-title"}',
        );

        $filter = new HttpFilter($request);

        $this->assertSame(0, $filter->getFilter('author_id'));
        $this->assertSame('desc', $filter->getSort('title'));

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
        $this->assertSame(42, $filter->getFilter('author_id'));
        $this->assertSame('asc', $filter->getSort('title'));
        $this->assertSame('-title', $filter->revertSort('title'));
    }

    public function testReusingTheFilterAfterRemovingTheSortRestoresTheDefaultOrder(): void
    {
        request()->replace(['sort' => '-title']);
        $filter = new HttpFilter;

        $first = FilteredPost::filter(httpFilter: $filter)->defaultSort('id');

        request()->replace([]);

        $second = FilteredPost::filter(httpFilter: $filter)->defaultSort('id');

        $this->assertFalse($filter->isSort('title'));
        $this->assertSame('select * from "posts" order by "title" desc', $first->toSql());
        $this->assertSame('select * from "posts" order by "id" asc', $second->toSql());
    }

    public function testColumnAndCustomFiltersReadTheSameRequest(): void
    {
        $request = new Request(['filter' => ['author_id' => 42]]);
        $filter = new HttpFilter($request);

        $request->headers->set('X-Locale', 'fr');

        $query = FilteredPost::filter([PostLocaleFilter::class], $filter);

        $this->assertSame([42, 'fr'], $query->getBindings());
    }

    public function testAnInjectedRequestDoesNotLeakIntoTheNextUseOfAFilter(): void
    {
        $locale = new PostLocaleFilter;
        $locale->request = Request::create('/', server: ['HTTP_X_LOCALE' => 'de']);

        $request = Request::create('/', server: ['HTTP_X_LOCALE' => 'fr']);

        $first = FilteredPost::filter([$locale], new HttpFilter($request));
        $second = FilteredPost::filterOnly([$locale]);

        $this->assertSame(['fr'], $first->getBindings());
        $this->assertSame(['de'], $second->getBindings());
    }

    public function testFiltersInACollectionReadTheInjectedRequest(): void
    {
        $request = new Request;
        $request->headers->set('X-Locale', 'fr');

        $filters = collect([new PostLocaleFilter]);

        $query = FilteredPost::filter($filters, new HttpFilter($request));

        $this->assertSame(['fr'], $query->getBindings());
    }

    public function testNullFiltersAreIgnored(): void
    {
        request()->replace(['filter' => ['author_id' => null]]);

        $query = FilteredPost::filter();

        $this->assertSame('select * from "posts"', $query->toSql());
    }

    public function testAnExactNullKeyTakesPrecedenceOverTheNestedValue(): void
    {
        request()->replace(['filter' => [
            'profile.city' => null,
            'profile'      => ['city' => 'Paris'],
        ]]);

        $filter = new HttpFilter;
        $city = new Where('profile.city');

        $this->assertNull($filter->getFilter('profile.city'));
        $this->assertNull($city->getHttpValue());
    }

    public function testFilterReadsTheUpdatedDottedKey(): void
    {
        $request = new Request(['filter' => ['profile' => ['city' => 'Paris']]]);
        $filter = new HttpFilter($request);

        $request->replace(['filter' => ['profile.city' => 'Lyon']]);

        $this->assertSame('Lyon', $filter->getFilter('profile.city'));
    }
}

class PostLocaleFilter extends Where
{
    public function __construct()
    {
        parent::__construct('locale');
    }

    public function getHttpValue(): mixed
    {
        return $this->request->header('X-Locale');
    }
}
