<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Filtering;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use Orchid\Filters\Tests\Fixtures\FilteredPost;
use Orchid\Filters\Types\DateRange;
use Orchid\Filters\Types\Search;
use Orchid\Filters\Types\Where;
use Orchid\Filters\Types\WhereIn;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

class PostEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('posts', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('status');
            $table->boolean('featured');
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        DB::table('posts')->insert([
            ['title' => 'Beta', 'status' => 'public', 'featured' => true, 'published_at' => '2026-01-31 23:59:59'],
            ['title' => 'Alpha', 'status' => 'public', 'featured' => false, 'published_at' => '2026-01-31 00:00:00'],
            ['title' => 'Gamma', 'status' => 'draft', 'featured' => false, 'published_at' => null],
            ['title' => 'Delta', 'status' => 'public', 'featured' => true, 'published_at' => '2026-02-01 00:00:00'],
        ]);

        Route::get('/posts', fn () => ArchivedPost::filter()->defaultSort('id')->paginate(2)->withQueryString());
    }

    /** @param list<string> $expected */
    #[Test]
    #[TestWith(['filter[term]=PUBLIC', ['Beta', 'Delta']])]
    #[TestWith(['filter[term]=elt', ['Delta']])]
    #[TestWith(['filter[term][]=draft', ['Beta', 'Delta']])]
    #[TestWith(['filter[query]=draft', ['Beta', 'Delta']])]
    public function searchKeepsTheBaseConstraint(string $query, array $expected): void
    {
        Route::get('/featured', fn () => ArchivedPost::where('featured', true)
            ->filterOnly(filterableBy: ['term' => new Search(['title', 'status'])])
            ->orderBy('title')
            ->pluck('title'));

        $this->getJson('/featured?'.$query)->assertOk()->assertExactJson($expected);
    }

    #[Test]
    public function timestampListDistinguishesTwoPublicationsOnTheSameDay(): void
    {
        $times = '2026-01-31 00:00:00,2026-02-01 00:00:00';
        request()->replace(['filter' => ['published_at' => $times], 'sort' => 'title']);

        $posts = ArchivedPost::filter(filterableBy: ['published_at' => WhereIn::class]);

        $this->assertSame(['Alpha', 'Delta'], $posts->pluck('title')->all());
    }

    #[Test]
    #[TestWith(['public,', 3])]
    #[TestWith(['public,,draft', 4])]
    #[TestWith([',', 0])]
    public function emptyListSegmentsDoNotDropTheStatusConstraint(string $statuses, int $total): void
    {
        DB::table('posts')->insert(['title' => 'Other', 'status' => 'hidden', 'featured' => false]);

        $this->getJson('/posts?filter[status]='.rawurlencode($statuses))
            ->assertOk()->assertJsonPath('total', $total);
    }

    #[Test]
    public function cursorUsesTheSecondSortWhenPublicationTimesMatchAcrossPages(): void
    {
        DB::table('posts')->where('title', 'Alpha')->update(['published_at' => '2026-01-31 23:59:59']);
        DB::table('posts')->where('title', 'Gamma')->update(['published_at' => '2026-01-30 12:00:00']);
        Route::get('/archive', fn () => ArchivedPost::filter(sortableBy: ['published_at', 'title'])
            ->cursorPaginate(2)->withQueryString());

        $next = $this->getJson('/archive?filter[published_at][from]=2026-01-31&sort[]=-published_at&sort[]=title')
            ->assertOk()->assertJsonPath('data.0.title', 'Delta')->assertJsonPath('data.1.title', 'Alpha')
            ->json('next_page_url');

        $this->assertIsString($next);
        $this->getJson($next)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Beta')->assertJsonPath('next_page_url', null);
    }

    #[Test]
    public function emptyFilteredCursorPageHasNoNavigationLinks(): void
    {
        Route::get('/feed', fn () => ArchivedPost::filter()->cursorPaginate(2));

        $this->getJson('/feed?filter[status]=missing&sort=-title')->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('next_page_url', null)
            ->assertJsonPath('prev_page_url', null);
    }

    #[Test]
    public function simplePaginationKeepsBothListValuesInTheNextLink(): void
    {
        DB::table('posts')->insert(['title' => 'Charlie', 'status' => 'hidden', 'featured' => false]);
        Route::get('/feed', fn () => ArchivedPost::filter()->simplePaginate(2)->withQueryString());

        $next = $this->getJson('/feed?filter[status][]=draft&filter[status][]=public&sort=title')
            ->assertOk()->assertJsonPath('data.0.title', 'Alpha')->assertJsonPath('data.1.title', 'Beta')
            ->json('next_page_url');

        $this->assertIsString($next);
        $this->getJson($next)->assertOk()->assertJsonPath('data.0.title', 'Delta')
            ->assertJsonPath('data.1.title', 'Gamma')->assertJsonPath('next_page_url', null);
    }

    #[Test]
    public function filteringAnArchivePreservesTheServerSelectedSoftDeleteScope(): void
    {
        DB::table('posts')->whereIn('title', ['Alpha', 'Gamma'])->update(['deleted_at' => now()]);
        request()->replace(['filter' => ['status' => 'public', 'trashed' => 'with'], 'sort' => 'title']);

        $this->assertSame(['Alpha'], ArchivedPost::onlyTrashed()->filter()->pluck('title')->all());
        $this->assertSame(['Alpha', 'Beta', 'Delta'], ArchivedPost::withTrashed()->filter()->pluck('title')->all());
    }

    #[Test]
    public function partialSearchIgnoresAsciiCase(): void
    {
        $this->getJson('/posts?filter[title]=LpH')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.title', 'Alpha');
    }

    #[Test]
    public function likeMatchesEloquentForTitlesContainingANullByte(): void
    {
        DB::table('posts')->insert(['title' => "Alpha\x00Beta", 'status' => 'public', 'featured' => false]);

        // SQLite stores the full title, but LIKE can miss text after a null byte.
        // Orchid should return the same rows as Eloquent on the current database.
        $expected = ArchivedPost::query()->whereLike('title', '%Beta%')->orderBy('id')->pluck('id')->all();

        $this->getJson('/posts?filter[title]=Beta')->assertOk()
            ->assertJsonPath('total', count($expected))
            ->assertJsonPath('data.*.id', $expected);
    }

    #[Test]
    #[TestWith(['Привет, мир'])]
    #[TestWith(['"quoted phrase"'])]
    #[TestWith(['C:\\Books'])]
    #[TestWith(["O'Reilly"])]
    public function searchKeepsTheEntirePhrase(string $phrase): void
    {
        $title = "Read $phrase today";
        DB::table('posts')->insert(['title' => $title, 'status' => 'public', 'featured' => false]);

        $this->getJson('/posts?filter[title]='.rawurlencode($phrase))->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.title', $title);
    }

    #[Test]
    public function dateAndBooleanFiltersApplyTogether(): void
    {
        Route::get('/archive', fn () => ArchivedPost::filterOnly(filterableBy: [
            'featured'     => Where::class,
            'published_at' => DateRange::class,
        ])->pluck('title'));

        $this->getJson('/archive?filter[featured]=1&filter[published_at][to]=2026-01-31')
            ->assertOk()->assertExactJson(['Beta']);
    }

    #[Test]
    #[TestWith(['-title', 'Delta', 'Beta', 'Alpha'])]
    #[TestWith(['unknown', 'Beta', 'Alpha', 'Delta'])]
    public function cursorNavigationPreservesTheFilterAndOrder(
        string $sort, string $first, string $second, string $last,
    ): void {
        Route::get('/feed', fn () => ArchivedPost::filter()->defaultSort('id')->cursorPaginate(2)->withQueryString());

        $next = $this->getJson('/feed?filter[status]=public&sort='.$sort)
            ->assertOk()->assertJsonPath('data.0.title', $first)->assertJsonPath('data.1.title', $second)
            ->json('next_page_url');
        $this->assertIsString($next);

        $previous = $this->getJson($next)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', $last)
            ->json('prev_page_url');
        $this->assertIsString($previous);

        $this->getJson($previous)->assertOk()
            ->assertJsonPath('data.0.title', $first)->assertJsonPath('data.1.title', $second);
    }

    #[Test]
    public function detailLookupRespectsTheRequestedFilter(): void
    {
        Route::get('/posts/{title}', fn (string $title) => ArchivedPost::filter()->where('title', $title)->firstOrFail());

        $this->getJson('/posts/Beta?filter[status]=public')->assertOk()->assertJsonPath('title', 'Beta');
        $this->getJson('/posts/Beta?filter[status]=draft')->assertNotFound();
    }

    #[Test]
    public function requestedStatusesCannotOverrideTheVisibilityScope(): void
    {
        request()->replace(['filter' => ['status' => 'draft,public'], 'sort' => 'title']);

        $posts = ArchivedPost::query()
            ->withGlobalScope('visible', fn (Builder $query) => $query->where('status', 'public'))
            ->filter();

        $this->assertSame(['Alpha', 'Beta', 'Delta'], $posts->pluck('title')->all());
    }

    #[Test]
    public function clonedQueriesKeepIndependentFiltersAndOrders(): void
    {
        $base = ArchivedPost::query()->where('featured', false);

        request()->replace(['filter' => ['status' => 'public'], 'sort' => 'title']);
        $public = $base->clone()->filter();

        request()->replace(['filter' => ['status' => 'draft'], 'sort' => '-title']);
        $draft = $base->clone()->filter();

        $this->assertSame(['Alpha'], $public->pluck('title')->all());
        $this->assertSame(['Gamma'], $draft->pluck('title')->all());
        $this->assertSame(['Alpha', 'Gamma'], $base->orderBy('title')->pluck('title')->all());
        $this->assertStringEndsWith('order by "title" desc', $draft->toSql());
    }

    #[Test]
    public function filteringKeepsTheSoftDeleteCallback(): void
    {
        request()->replace(['filter' => ['title' => 'Beta']]);

        $this->assertSame(1, ArchivedPost::filter()->delete());
        $this->assertSame(['Beta'], ArchivedPost::onlyTrashed()->pluck('title')->all());
    }

    #[Test]
    public function nextPageKeepsTheFilterAndDescendingOrder(): void
    {
        $page = $this->getJson('/posts?filter[status]=public&sort=-title')
            ->assertOk()
            ->assertJsonPath('total', 3)
            ->assertJsonPath('data.0.title', 'Delta')
            ->assertJsonPath('data.1.title', 'Beta');

        $next = $page->json('next_page_url');
        $this->assertIsString($next);

        $this->getJson($next)->assertOk()
            ->assertJsonPath('total', 3)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Alpha');
    }

    #[Test]
    public function malformedParametersDoNotDiscardValidFiltersAndSorts(): void
    {
        $this->getJson('/posts?filter[title][]=Alpha&filter[status]=public&sort[0][]=id&sort[]=-title')
            ->assertOk()
            ->assertJsonPath('total', 3)
            ->assertJsonPath('data.0.title', 'Delta');
    }

    #[Test]
    public function undeclaredTrashedFilterCannotExposeDeletedPosts(): void
    {
        DB::table('posts')->where('title', 'Beta')->update(['deleted_at' => now()]);

        $this->getJson('/posts?filter[trashed]=with&filter[title]=Beta')
            ->assertOk()
            ->assertJsonPath('total', 0)
            ->assertJsonPath('data', []);
    }

    #[Test]
    public function jsonFalseIsAnExactFilterValue(): void
    {
        Route::post('/search', fn () => ArchivedPost::filterOnly(filterableBy: ['featured' => Where::class])
            ->orderBy('title')->pluck('title'));

        $this->postJson('/search', ['filter' => ['featured' => false]])
            ->assertOk()->assertExactJson(['Alpha', 'Gamma']);
    }

    #[Test]
    #[TestWith(['filter[published_at]=2026-01-31'])]
    #[TestWith(['filter[published_at][from]=2026-01-31&filter[published_at][to]=2026-01-31'])]
    public function calendarDayIncludesBothEndpointsAndExcludesNull(string $query): void
    {
        $this->getJson('/posts?'.$query.'&sort=title')->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.title', 'Alpha')
            ->assertJsonPath('data.1.title', 'Beta');
    }
}

class ArchivedPost extends FilteredPost
{
    use SoftDeletes;
}
