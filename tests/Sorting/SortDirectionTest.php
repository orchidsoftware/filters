<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Sorting;

use Illuminate\Http\Request;
use Orchestra\Testbench\TestCase;
use Orchid\Filters\HttpFilter;
use Orchid\Filters\Tests\Fixtures\FilteredPost;
use PHPUnit\Framework\Attributes\TestWith;

class SortDirectionTest extends TestCase
{
    #[TestWith(['--author_id'])]
    #[TestWith(['title desc'])]
    #[TestWith(['author_id'])]
    public function testInvalidSortKeepsTheDefaultOrder(string $sort): void
    {
        request()->replace(['sort' => $sort]);

        $query = FilteredPost::filter()->defaultSort('id');

        $this->assertSame('select * from "posts" order by "id" asc', $query->toSql());
    }

    public function testUnlistedSortsDoNotChangeThePriorityOfAllowedColumns(): void
    {
        request()->replace(['sort' => ['author_id', '-title', 'score', 'metadata']]);

        $query = FilteredPost::filter();

        $this->assertSame('select * from "posts" order by "title" desc, "metadata" asc', $query->toSql());
    }

    public function testAnUnsortedColumnHasNoDirection(): void
    {
        $filter = new HttpFilter(new Request(['sort' => 'name']));

        $this->assertFalse($filter->isSortedBy('title'));
        $this->assertNull($filter->sortDirection('title'));
    }

    #[TestWith(['title', 'asc'])]
    #[TestWith(['-title', 'desc'])]
    #[TestWith(['--title', 'desc'])]
    public function testReportedDirectionMatchesTheQuery(string $sort, string $direction): void
    {
        $filter = new HttpFilter(new Request(['sort' => $sort]));

        $query = FilteredPost::filter(httpFilter: $filter);

        $this->assertTrue($filter->isSortedBy('title'));
        $this->assertSame($direction, $filter->sortDirection('title'));
        $this->assertStringContainsString('order by "title" '.$direction, $query->toSql());
    }

    public function testNumericJsonKeysWithLeadingZerosRemainObjectKeys(): void
    {
        request()->replace(['sort' => 'metadata->items->1->01']);

        $query = FilteredPost::filter();

        $this->assertStringContainsString(
            "json_extract(\"metadata\", '$.\"items\"[1].\"01\"')",
            $query->toSql(),
        );
    }

    public function testInvalidSortValuesDoNotPreventSortingByAllowedColumns(): void
    {
        request()->replace(['sort' => [['unexpected'], '0', '42', '-title']]);

        $query = FilteredPost::filter();

        $this->assertSame('select * from "posts" order by "title" desc', $query->toSql());
    }

    #[TestWith(['metadata->ru->name', 'asc'])]
    #[TestWith(['-metadata->ru->name', 'desc'])]
    public function testJsonSortPreservesTheDirection(string $sort, string $direction): void
    {
        request()->replace(['sort' => $sort]);

        $filter = new HttpFilter;
        $query = FilteredPost::filter(httpFilter: $filter);
        $this->assertTrue($filter->isSortedBy('metadata->ru->name'));
        $this->assertSame($direction, $filter->sortDirection('metadata->ru->name'));

        $this->assertStringContainsString(
            "order by json_extract(\"metadata\", '$.\"ru\".\"name\"') $direction",
            $query->toSql(),
        );
    }
}
