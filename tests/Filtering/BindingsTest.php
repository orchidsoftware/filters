<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Filtering;

use Illuminate\Http\Request;
use Orchestra\Testbench\TestCase;
use Orchid\Filters\HttpFilter;
use Orchid\Filters\Tests\Fixtures\FilteredPost;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpKernel\Exception\HttpException;

class BindingsTest extends TestCase
{
    #[TestWith(["title\n"])]
    #[TestWith(["unknown\r\ntitle"])]
    #[TestWith(["title\nunknown"])]
    public function testMultilineKeysCannotSelectAFilterOrSort(string $key): void
    {
        $request = Request::create('/posts?'.http_build_query([
            'filter' => [$key => 'ignored', 'author_id' => 7],
            'sort'   => [$key, '-metadata'],
        ]));

        $query = FilteredPost::filter(httpFilter: new HttpFilter($request));

        $this->assertSame('select * from "posts" where "author_id" = ? order by "metadata" desc', $query->toSql());
        $this->assertSame(['7'], $query->getBindings());
    }

    public function testLongCommaSeparatedListKeepsTheFollowingBindingInPosition(): void
    {
        $statuses = array_map(static fn (int $number) => "status-$number", range(1, 20000));
        request()->replace(['filter' => ['status' => implode(',', $statuses), 'score' => 0]]);

        $query = FilteredPost::filter();

        $this->assertSame(count($statuses) + 1, substr_count($query->toSql(), '?'));
        $this->assertSame([...$statuses, 0], $query->getBindings());
    }

    public function testNamedListKeysCannotBecomeColumnNamesOrOperators(): void
    {
        $request = Request::create('/posts?filter[status][first]=draft&filter[status][not]=public');

        $query = FilteredPost::filter(httpFilter: new HttpFilter($request));

        $this->assertSame('select * from "posts" where "status" in (?, ?)', $query->toSql());
        $this->assertSame(['draft', 'public'], $query->getBindings());
    }

    public function testLikeBindsTheEntireTermIncludingTheNullByte(): void
    {
        $request = Request::create('/posts?filter[title]=Alpha%00Beta');

        $query = FilteredPost::filter(httpFilter: new HttpFilter($request));

        // SQLite decides how LIKE matches embedded null bytes.
        $this->assertSame('select * from "posts" where "title" like ?', $query->toSql());
        $this->assertSame(["%Alpha\0Beta%"], $query->getBindings());
    }

    public function testSparseListIndexesDoNotDropValuesOrChangeTheirOrder(): void
    {
        $request = Request::create('/posts?filter[status][4]=published&filter[status][9]=draft');

        $query = FilteredPost::filter(httpFilter: new HttpFilter($request));

        $this->assertSame('select * from "posts" where "status" in (?, ?)', $query->toSql());
        $this->assertSame(['published', 'draft'], $query->getBindings());
    }

    #[TestWith(['false'])]
    #[TestWith(['0'])]
    #[TestWith(['-42'])]
    #[TestWith(['550e8400-e29b-41d4-a716-446655440000'])]
    #[TestWith(['>=10'])]
    #[TestWith(['a=b,c'])]
    public function testExactFiltersKeepTheOriginalString(string $value): void
    {
        request()->replace(['filter' => ['author_id' => $value]]);

        $query = FilteredPost::filter();

        $this->assertSame('select * from "posts" where "author_id" = ?', $query->toSql());
        $this->assertSame([$value], $query->getBindings());
    }

    public function testOnlyListFiltersSplitCommaSeparatedValues(): void
    {
        $request = new Request(['filter' => ['title' => 'one, two', 'status' => 'draft, public']]);
        $filter = new HttpFilter($request);

        $query = FilteredPost::filter(httpFilter: $filter);

        $this->assertSame(['%one, two%', 'draft', 'public'], $query->getBindings());
        $this->assertSame('draft, public', $filter->filterValue('status'));
    }

    public function testBlankUpperBoundKeepsTheNegativeLowerBound(): void
    {
        request()->replace(['filter' => ['score' => ['from' => '-2.5', 'to' => ' ']]]);

        $query = FilteredPost::filter();

        $this->assertSame('select * from "posts" where "score" >= ?', $query->toSql());
        $this->assertSame(['-2.5'], $query->getBindings());
    }

    public function testRequestCannotWidenTheSelectionOrReplaceAnAuthorConstraint(): void
    {
        request()->replace([
            'fields' => '*',
            'filter' => ['author_id' => 8, 'title' => '0'],
            'sort'   => '-title',
        ]);

        $query = FilteredPost::query()->select('title')->where('author_id', 7)->filter();

        $this->assertSame(
            'select "title" from "posts" where "author_id" = ? and "author_id" = ? and "title" like ? order by "title" desc',
            $query->toSql(),
        );
        $this->assertSame([7, 8, '%0%'], $query->getBindings());
    }

    public function testOnlyNamedRangeBoundsCanAddConditions(): void
    {
        request()->replace(['filter' => ['score' => [
            'from' => '0',
            'lt'   => '5',
            'to'   => "10' or 'x' = 'x",
        ]]]);

        $query = FilteredPost::filter();

        $this->assertSame('select * from "posts" where "score" >= ? and "score" <= ?', $query->toSql());
        $this->assertSame(['0', "10' or 'x' = 'x"], $query->getBindings());
    }

    public function testDateRangeBindsBothValuesWithoutInterpretingSqlPunctuation(): void
    {
        $end = "2026-01-31' --";
        request()->replace(['filter' => ['published_at' => ['from' => '2026-01-01', 'to' => $end]]]);

        $query = FilteredPost::filter();

        $this->assertSame(
            FilteredPost::query()->whereDate('published_at', '>=', '2026-01-01')
                ->whereDate('published_at', '<=', '2026-01-31')->toSql(),
            $query->toSql(),
        );
        $this->assertSame(['2026-01-01', $end], $query->getBindings());
    }

    public function testArrayListPreservesSpacesAndZero(): void
    {
        $request = Request::create('/posts?filter[status][]=+draft+&filter[status][]=0');

        $query = FilteredPost::filter(httpFilter: new HttpFilter($request));

        $this->assertSame([' draft ', '0'], $query->getBindings());
    }

    public function testSqlPunctuationInFilterValuesOnlyChangesBindings(): void
    {
        $text = "O'Reilly; -- draft";

        request()->replace(['filter' => [
            'author_id' => $text,
            'title'     => $text,
            'summary'   => $text,
        ]]);

        $query = FilteredPost::filter();

        $this->assertSame(
            'select * from "posts" where "author_id" = ? and "title" like ? and "summary" like ?',
            $query->toSql(),
        );

        $this->assertSame([$text, "%$text%", "%$text%"], $query->getBindings());
    }

    public function testEachListItemIsBoundSeparatelyEvenWhenItContainsQuotesOrCommas(): void
    {
        $statuses = ['draft', "editor's pick", 'archived, pending'];

        request()->replace(['filter' => ['status' => $statuses]]);

        $query = FilteredPost::filter();

        $this->assertSame('select * from "posts" where "status" in (?, ?, ?)', $query->toSql());
        $this->assertSame($statuses, $query->getBindings());
    }

    public function testSqlExpressionsCannotReplaceDeclaredFilterOrSortKeys(): void
    {
        request()->replace([
            'filter' => [
                'lower(title)' => 'ignored',
                'author_id'    => 7,
            ],
            'sort' => ['title', 'title desc', 'title, author_id'],
        ]);

        $query = FilteredPost::query()
            ->where('published', true)
            ->filter();

        $this->assertSame(
            'select * from "posts" where "published" = ? and "author_id" = ? order by "title" asc',
            $query->toSql(),
        );

        $this->assertSame([true, 7], $query->getBindings());
    }

    #[TestWith(['metadata->rank desc'])]
    #[TestWith(['metadata.rank, title'])]
    #[TestWith(['metadata->"rank"'])]
    public function testInvalidJsonSortPathsAreIgnored(string $sort): void
    {
        $request = Request::create('/posts?'.http_build_query(['sort' => $sort]));

        $query = FilteredPost::filter(httpFilter: new HttpFilter($request));

        $this->assertSame('select * from "posts"', $query->toSql());
    }

    public function testUnknownColumnsAreIgnored(): void
    {
        request()->replace([
            'filter' => ['unknown' => 'ignored'],
            'sort'   => 'unknown',
        ]);

        $query = FilteredPost::filter();

        $this->assertSame('select * from "posts"', $query->toSql());
        $this->assertSame([], $query->getBindings());
    }

    #[TestWith(['email'])]
    #[TestWith(['content->name'])]
    public function testValidColumnNamesRemainUnchanged(string $column): void
    {
        $this->assertSame($column, HttpFilter::sanitize($column));
    }

    #[TestWith(['metadata->->name'])]
    #[TestWith(['email->"%27))%23injectedSQL'])]
    public function testInvalidColumnNamesAreRejected(string $column): void
    {
        try {
            HttpFilter::sanitize($column);
            $this->fail('Expected an invalid column name to be rejected.');
        } catch (HttpException $exception) {
            $this->assertSame(400, $exception->getStatusCode());
        }
    }
}
