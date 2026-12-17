<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Filtering;

use DateTimeImmutable;
use Orchestra\Testbench\TestCase;
use Orchid\Filters\Tests\Fixtures\FilteredPost;
use Orchid\Filters\Types\Like;
use Orchid\Filters\Types\Where;
use PHPUnit\Framework\Attributes\TestWith;

class ColumnFilterTest extends TestCase
{
    public function testColumnFiltersRequireBothTheParameterAndTheValue(): void
    {
        $filter = new class('author_id') extends Where
        {
            public function parameters(): array
            {
                return ['by_author'];
            }
        };

        request()->replace(['filter' => ['author_id' => 42]]);
        $this->assertSame('select * from "posts"', FilteredPost::filterOnly([$filter])->toSql());

        request()->replace(['by_author' => 1]);
        $this->assertSame('select * from "posts"', FilteredPost::filterOnly([$filter])->toSql());

        request()->replace(['by_author' => 1, 'filter' => ['author_id' => 0]]);
        $this->assertSame([0], FilteredPost::filterOnly([$filter])->getBindings());
    }

    public function testAReusedFilterReflectsTheCurrentInput(): void
    {
        $filter = new Like('title');

        $this->assertFalse($filter->shouldApply());

        request()->replace(['filter' => ['title' => '0']]);

        $this->assertTrue($filter->shouldApply());
        $this->assertSame(['%0%'], FilteredPost::filterOnly([$filter])->getBindings());

        request()->replace(['filter' => ['title' => ['unexpected']]]);

        $this->assertFalse($filter->shouldApply());
    }

    public function testDateFiltersAcceptDateObjectsAndScalarInput(): void
    {
        request()->replace(['filter' => [
            'created_at'   => new DateTimeImmutable('2026-01-15 12:00'),
            'published_at' => ['start' => 20260101, 'end' => new DateTimeImmutable('2026-01-31')],
        ]]);

        $this->assertSame(['2026-01-15', '20260101', '2026-01-31'], FilteredPost::filter()->getBindings());
    }

    public function testLikeMatchesPartOfTheTitle(): void
    {
        request()->replace(['filter' => ['title' => 'Laravel']]);

        $query = FilteredPost::filter();

        $this->assertStringContainsString('"title" like ?', $query->toSql());
        $this->assertSame(['%Laravel%'], $query->getBindings());
    }

    public function testLikeUsesCaseInsensitiveSearchOnPostgres(): void
    {
        config(['database.default' => 'pgsql']);
        request()->replace(['filter' => ['summary' => 'orchid']]);

        $query = FilteredPost::filter();

        $this->assertStringContainsString(' ilike ?', $query->toSql());
        $this->assertSame(['%orchid%'], $query->getBindings());
    }

    /** @param string|list<string> $statuses */
    #[TestWith(['draft,published'])]
    #[TestWith([['draft', 'published']])]
    public function testWhereInAcceptsBothFormsOfTheStatusList(string|array $statuses): void
    {
        request()->replace(['filter' => ['status' => $statuses]]);

        $query = FilteredPost::filter();

        $this->assertStringContainsString('"status" in (?, ?)', $query->toSql());
        $this->assertSame(['draft', 'published'], $query->getBindings());
    }

    /** @param array<array-key, int> $bounds */
    #[TestWith([[2, 10]])]
    #[TestWith([['from' => 2, 'to' => 10]])]
    public function testBetweenPreservesTheOrderOfTheBounds(array $bounds): void
    {
        request()->replace(['filter' => ['views' => $bounds]]);

        $query = FilteredPost::filter();

        $this->assertStringContainsString('"views" between ? and ?', $query->toSql());
        $this->assertSame([2, 10], $query->getBindings());
    }

    #[TestWith(['author_id', [1, 2]])]
    #[TestWith(['status', [['draft']]])]
    #[TestWith(['score', ['min' => [10]]])]
    #[TestWith(['score', ['max' => []]])]
    #[TestWith(['score', '10'])]
    #[TestWith(['views', [[2], 10]])]
    #[TestWith(['views', '2'])]
    #[TestWith(['views', [2]])]
    #[TestWith(['views', [2, 5, 10]])]
    #[TestWith(['title', ['unexpected']])]
    #[TestWith(['summary', ['unexpected']])]
    #[TestWith(['created_at', ['2026-01-15']])]
    #[TestWith(['published_at', ['start' => ['unexpected']]])]
    #[TestWith(['score', ['min' => [10], 'max' => 20]])]
    #[TestWith(['published_at', ['start' => ['invalid'], 'end' => '2026-01-15']])]
    #[TestWith(['status', ['draft', ['published']]])]
    public function testUnsupportedInputSkipsOnlyThatFilter(string $column, mixed $value): void
    {
        request()->replace(['filter' => [$column => $value]]);

        $query = FilteredPost::query()->where('published', true)->filter();

        $this->assertSame('select * from "posts" where "published" = ?', $query->toSql());
        $this->assertSame([true], $query->getBindings());
    }

    public function testAnUnsupportedSearchTermDoesNotDiscardOtherFilters(): void
    {
        request()->replace(['filter' => ['title' => ['invalid'], 'author_id' => 42]]);

        $query = FilteredPost::filter();

        $this->assertSame('select * from "posts" where "author_id" = ?', $query->toSql());
        $this->assertSame([42], $query->getBindings());
    }

    public function testWhereInAcceptsASingleNumericValue(): void
    {
        request()->replace(['filter' => ['status' => 0]]);

        $this->assertSame([0], FilteredPost::filter()->getBindings());
    }

    public function testScoreRangeIncludesBothBounds(): void
    {
        request()->replace(['filter' => ['score' => ['min' => 1, 'max' => 5]]]);

        $query = FilteredPost::filter();

        $this->assertStringContainsString('"score" >= ? and "score" <= ?', $query->toSql());
        $this->assertSame([1, 5], $query->getBindings());
    }

    public function testMinimumScoreDoesNotRequireAMaximum(): void
    {
        request()->replace(['filter' => ['score' => ['min' => 1]]]);

        $query = FilteredPost::filter();

        $this->assertSame('select * from "posts" where "score" >= ?', $query->toSql());
        $this->assertSame([1], $query->getBindings());
    }

    public function testAnUpperBoundOfZeroIsNotEmpty(): void
    {
        request()->replace(['filter' => ['score' => ['max' => 0]]]);

        $query = FilteredPost::filter();

        $this->assertSame('select * from "posts" where "score" <= ?', $query->toSql());
        $this->assertSame([0], $query->getBindings());
    }

    public function testPublicationRangeIncludesBothDates(): void
    {
        request()->replace(['filter' => [
            'published_at' => ['start' => '2023-01-01', 'end' => '2023-02-01'],
        ]]);

        $query = FilteredPost::filter();

        $date = 'strftime(\'%Y-%m-%d\', "published_at")';
        $this->assertStringContainsString(
            "where $date >= cast(? as text) and $date <= cast(? as text)",
            $query->toSql(),
        );
        $this->assertSame(['2023-01-01', '2023-02-01'], $query->getBindings());
    }

    public function testStartDateDoesNotRequireAnEndDate(): void
    {
        request()->replace(['filter' => ['published_at' => ['start' => '2023-01-01']]]);

        $query = FilteredPost::filter();

        $this->assertStringContainsString(
            'where strftime(\'%Y-%m-%d\', "published_at") >= cast(? as text)',
            $query->toSql(),
        );
        $this->assertSame(['2023-01-01'], $query->getBindings());
    }

    public function testExactAndPartialMatchesApplyTogether(): void
    {
        request()->replace(['filter' => [
            'author_id' => 42,
            'title'     => 'Laravel',
        ]]);

        $query = FilteredPost::filter();

        $this->assertStringContainsString('"author_id" = ? and "title" like ?', $query->toSql());
        $this->assertSame([42, '%Laravel%'], $query->getBindings());
    }
}
