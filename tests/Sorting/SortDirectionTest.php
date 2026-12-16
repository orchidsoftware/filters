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
    public function testTheFirstClickSortsAscendingAndSubsequentClicksToggleDirection(): void
    {
        $request = new Request;
        $filter = new HttpFilter($request);

        $this->assertTrue($filter->isSort());
        $this->assertSame('title', $filter->revertSort('title'));

        $request->replace(['sort' => 'title']);
        $this->assertFalse($filter->isSort());
        $this->assertSame('-title', $filter->revertSort('title'));

        $request->replace(['sort' => '-title']);
        $this->assertSame('title', $filter->revertSort('title'));
    }

    #[TestWith(['title', 'asc'])]
    #[TestWith(['-title', 'desc'])]
    public function testReportedDirectionMatchesTheQuery(string $sort, string $direction): void
    {
        $filter = new HttpFilter(new Request(['sort' => $sort]));

        $query = FilteredPost::filter(httpFilter: $filter);

        $this->assertTrue($filter->isSort('title'));
        $this->assertSame($direction, $filter->getSort('title'));
        $this->assertStringContainsString('order by "title" '.$direction, $query->toSql());
    }

    public function testNumericJsonKeysWithLeadingZerosRemainObjectKeys(): void
    {
        request()->replace(['sort' => 'metadata.items.1.01']);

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

    #[TestWith(['metadata.ru.name', 'asc'])]
    #[TestWith(['-metadata.ru.name', 'desc'])]
    public function testLegacyJsonSortPreservesTheDirection(string $sort, string $direction): void
    {
        request()->replace(['sort' => $sort]);

        $query = FilteredPost::filter();

        $this->assertStringContainsString(
            "order by json_extract(\"metadata\", '$.\"ru\".\"name\"') $direction",
            $query->toSql(),
        );
    }
}
