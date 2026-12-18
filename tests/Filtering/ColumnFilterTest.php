<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Filtering;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase;
use Orchid\Filters\ColumnFilter;
use Orchid\Filters\Tests\Fixtures\FilteredPost;
use Orchid\Filters\Types\Like;
use Orchid\Filters\Types\Where;
use Orchid\Filters\Types\WhereIn;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

class ColumnFilterTest extends TestCase
{
    #[Test]
    public function columnFiltersRequireBothTheParameterAndTheValue(): void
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

    #[Test]
    public function aReusedFilterReflectsTheCurrentInput(): void
    {
        $filter = new Like('title');

        $this->assertFalse($filter->shouldApply());

        request()->replace(['filter' => ['title' => '0']]);

        $this->assertTrue($filter->shouldApply());
        $this->assertSame(['%0%'], FilteredPost::filterOnly([$filter])->getBindings());

        request()->replace(['filter' => ['title' => ['unexpected']]]);

        $this->assertFalse($filter->shouldApply());
    }

    #[Test]
    public function dateFiltersAcceptDateObjectsAndScalarInput(): void
    {
        request()->replace(['filter' => [
            'created_at'   => new DateTimeImmutable('2026-01-15 12:00'),
            'published_at' => ['from' => 20260101, 'to' => new DateTimeImmutable('2026-01-31')],
        ]]);

        $this->assertSame(['2026-01-15', '20260101', '2026-01-31'], FilteredPost::filter()->getBindings());
    }

    #[Test]
    public function customColumnFiltersAcceptSingleValuesByDefault(): void
    {
        $filter = new class('published') extends ColumnFilter
        {
            protected function apply(Builder $query, string $column): void
            {
                $query->where($column, $this->value());
            }
        };

        request()->replace(['filter' => ['published' => [true, false]]]);
        $this->assertSame('select * from "posts"', FilteredPost::filterOnly([$filter])->toSql());

        request()->replace(['filter' => ['published' => false]]);
        $this->assertSame([false], FilteredPost::filterOnly([$filter])->getBindings());
    }

    #[Test]
    public function anExplicitlyEmptyListMatchesNoPosts(): void
    {
        request()->replace(['filter' => ['status' => []]]);

        $this->assertSame('select * from "posts" where 0 = 1', FilteredPost::filter()->toSql());
    }

    #[Test]
    public function aListFilterCanReadFromAnotherSource(): void
    {
        $filter = new class('status') extends WhereIn
        {
            protected function input(): mixed
            {
                return $this->request->input('statuses');
            }
        };

        request()->replace(['statuses' => 'draft,published']);

        $query = FilteredPost::filterOnly([$filter]);

        $this->assertSame('select * from "posts" where "status" in (?, ?)', $query->toSql());
        $this->assertSame(['draft', 'published'], $query->getBindings());
    }

    #[Test]
    public function aCollectionIsNotASearchTermEvenThoughItIsStringable(): void
    {
        request()->replace(['filter' => ['title' => collect(['Orchid'])]]);

        $this->assertSame('select * from "posts"', FilteredPost::filter()->toSql());
    }

    #[Test]
    public function likeAcceptsAStringableSearchTerm(): void
    {
        request()->replace(['filter' => ['title' => Str::of('Orchid')]]);

        $this->assertSame(['%Orchid%'], FilteredPost::filter()->getBindings());
    }

    #[Test]
    public function likeMatchesPartOfTheTitle(): void
    {
        request()->replace(['filter' => ['title' => 'Laravel']]);

        $query = FilteredPost::filter();

        $this->assertStringContainsString('"title" like ?', $query->toSql());
        $this->assertSame(['%Laravel%'], $query->getBindings());
    }

    #[Test]
    public function likeUsesCaseInsensitiveSearchOnPostgres(): void
    {
        config(['database.default' => 'pgsql']);
        request()->replace(['filter' => ['summary' => 'orchid']]);

        $query = FilteredPost::filter();

        $this->assertStringContainsString(' ilike ?', $query->toSql());
        $this->assertSame(['%orchid%'], $query->getBindings());
    }

    /** @param string|list<string> $statuses */
    #[Test]
    #[TestWith(['draft,published'])]
    #[TestWith(['draft, published'])]
    #[TestWith([['draft', 'published']])]
    public function whereInAcceptsBothFormsOfTheStatusList(string|array $statuses): void
    {
        request()->replace(['filter' => ['status' => $statuses]]);

        $query = FilteredPost::filter();

        $this->assertStringContainsString('"status" in (?, ?)', $query->toSql());
        $this->assertSame(['draft', 'published'], $query->getBindings());
    }

    #[Test]
    #[TestWith(['author_id', [1, 2]])]
    #[TestWith(['created_at', ['2026-01-15']])]
    #[TestWith(['published_at', ['start' => '2023-01-01', 'end' => '2023-02-01']])]
    #[TestWith(['published_at', ['from' => ['unexpected']]])]
    #[TestWith(['published_at', ['from' => ['invalid'], 'to' => '2026-01-15']])]
    #[TestWith(['score', [2, 10]])]
    #[TestWith(['score', ['min' => 1, 'max' => 5]])]
    #[TestWith(['score', ['from' => [10]]])]
    #[TestWith(['score', ['to' => []]])]
    #[TestWith(['score', ''])]
    #[TestWith(['published_at', '   '])]
    #[TestWith(['created_at', ['from' => '2026-01-15']])]
    #[TestWith(['score', [[2], 10]])]
    #[TestWith(['score', ['from' => [], 'to' => 0]])]
    #[TestWith(['score', [2]])]
    #[TestWith(['score', [2, 5, 10]])]
    #[TestWith(['score', ['from' => [10], 'to' => 20]])]
    #[TestWith(['status', [['draft']]])]
    #[TestWith(['status', ['draft', ['published']]])]
    #[TestWith(['summary', ['unexpected']])]
    #[TestWith(['title', ['unexpected']])]
    public function unsupportedInputSkipsOnlyThatFilter(string $column, mixed $value): void
    {
        request()->replace(['filter' => [$column => $value]]);

        $query = FilteredPost::query()->where('published', true)->filter();

        $this->assertSame('select * from "posts" where "published" = ?', $query->toSql());
        $this->assertSame([true], $query->getBindings());
    }

    #[Test]
    public function anUnsupportedDateBoundSkipsTheWholeRange(): void
    {
        request()->replace(['filter' => [
            'published_at' => ['from' => new \stdClass, 'to' => '2026-01-31'],
        ]]);

        $this->assertSame('select * from "posts"', FilteredPost::filter()->toSql());
    }

    #[Test]
    public function anUnsupportedSearchTermDoesNotDiscardOtherFilters(): void
    {
        request()->replace(['filter' => ['title' => ['invalid'], 'author_id' => 42]]);

        $query = FilteredPost::filter();

        $this->assertSame('select * from "posts" where "author_id" = ?', $query->toSql());
        $this->assertSame([42], $query->getBindings());
    }

    #[Test]
    public function whereInAcceptsASingleNumericValue(): void
    {
        request()->replace(['filter' => ['status' => 0]]);

        $this->assertSame([0], FilteredPost::filter()->getBindings());
    }

    #[Test]
    #[TestWith(['10'])]
    #[TestWith([0])]
    public function aSingleScoreMatchesExactly(string|int $score): void
    {
        request()->replace(['filter' => ['score' => $score]]);

        $query = FilteredPost::filter();

        $this->assertSame('select * from "posts" where "score" = ?', $query->toSql());
        $this->assertSame([$score], $query->getBindings());
    }

    #[Test]
    public function aSinglePublicationDateMatchesTheCalendarDay(): void
    {
        request()->replace(['filter' => ['published_at' => new DateTimeImmutable('2026-01-15 12:00')]]);

        $query = FilteredPost::filter();

        $this->assertStringContainsString(
            'where strftime(\'%Y-%m-%d\', "published_at") = cast(? as text)',
            $query->toSql(),
        );
        $this->assertSame(['2026-01-15'], $query->getBindings());
    }

    /** @param array{from: int, to: int} $bounds */
    #[Test]
    #[TestWith([['from' => 2, 'to' => 10]])]
    #[TestWith([['to' => 10, 'from' => 2]])]
    public function scoreRangeUsesNamedBoundsInEitherOrder(array $bounds): void
    {
        request()->replace(['filter' => ['score' => $bounds]]);

        $query = FilteredPost::filter();

        $this->assertSame('select * from "posts" where "score" >= ? and "score" <= ?', $query->toSql());
        $this->assertSame([2, 10], $query->getBindings());
    }

    #[Test]
    #[TestWith(['from', 1, '>='])]
    #[TestWith(['from', 0, '>='])]
    #[TestWith(['to', 0, '<='])]
    public function scoreRangeAcceptsASingleBound(string $key, int $score, string $operator): void
    {
        request()->replace(['filter' => ['score' => [$key => $score]]]);

        $query = FilteredPost::filter();

        $this->assertSame('select * from "posts" where "score" '.$operator.' ?', $query->toSql());
        $this->assertSame([$score], $query->getBindings());
    }

    #[Test]
    public function publicationRangeIncludesBothDates(): void
    {
        request()->replace(['filter' => [
            'published_at' => ['from' => '2023-01-01', 'to' => '2023-02-01'],
        ]]);

        $query = FilteredPost::filter();

        $date = 'strftime(\'%Y-%m-%d\', "published_at")';
        $this->assertStringContainsString(
            "where $date >= cast(? as text) and $date <= cast(? as text)",
            $query->toSql(),
        );
        $this->assertSame(['2023-01-01', '2023-02-01'], $query->getBindings());
    }

    /** @param array<string, string> $bounds */
    #[Test]
    #[TestWith([['from' => '2023-01-01'], '>='])]
    #[TestWith([['from' => '', 'to' => '2023-01-01'], '<='])]
    public function publicationRangeAcceptsASingleDate(array $bounds, string $operator): void
    {
        request()->replace(['filter' => ['published_at' => $bounds]]);

        $query = FilteredPost::filter();

        $date = 'strftime(\'%Y-%m-%d\', "published_at")';
        $this->assertStringContainsString("where $date $operator cast(? as text)", $query->toSql());
        $this->assertSame(['2023-01-01'], $query->getBindings());
    }

    #[Test]
    public function exactAndPartialMatchesApplyTogether(): void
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
