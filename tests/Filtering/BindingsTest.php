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
