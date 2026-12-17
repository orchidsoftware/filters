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
use Orchid\Filters\Types\Where;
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

    public function testSearchCannotSilentlyTruncateTheTermAtANullByte(): void
    {
        $response = $this->getJson('/posts?filter[title]=Alpha%00Beta');

        $this->assertContains($response->status(), [200, 400, 422]);
        $response->assertJsonMissing(['title' => 'Alpha']);
    }

    #[TestWith(['Привет, мир'])]
    #[TestWith(['"quoted phrase"'])]
    #[TestWith(['C:\\Books'])]
    #[TestWith(["O'Reilly"])]
    public function testSearchKeepsTheEntirePhrase(string $phrase): void
    {
        $title = "Read $phrase today";
        DB::table('posts')->insert(['title' => $title, 'status' => 'public', 'featured' => false]);

        $this->getJson('/posts?filter[title]='.rawurlencode($phrase))->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.title', $title);
    }

    public function testDateAndBooleanFiltersApplyTogether(): void
    {
        Route::get('/archive', fn () => ArchivedPost::filterOnly(filterableBy: [
            'featured'     => Where::class,
            'published_at' => DateRange::class,
        ])->pluck('title'));

        $this->getJson('/archive?filter[featured]=1&filter[published_at][to]=2026-01-31')
            ->assertOk()->assertExactJson(['Beta']);
    }

    #[TestWith(['-title', 'Delta', 'Beta', 'Alpha'])]
    #[TestWith(['unknown', 'Beta', 'Alpha', 'Delta'])]
    public function testCursorNavigationPreservesTheFilterAndOrder(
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

    public function testDetailLookupRespectsTheRequestedFilter(): void
    {
        Route::get('/posts/{title}', fn (string $title) => ArchivedPost::filter()->where('title', $title)->firstOrFail());

        $this->getJson('/posts/Beta?filter[status]=public')->assertOk()->assertJsonPath('title', 'Beta');
        $this->getJson('/posts/Beta?filter[status]=draft')->assertNotFound();
    }

    public function testRequestedStatusesCannotOverrideTheVisibilityScope(): void
    {
        request()->replace(['filter' => ['status' => 'draft,public'], 'sort' => 'title']);

        $posts = ArchivedPost::query()
            ->withGlobalScope('visible', fn (Builder $query) => $query->where('status', 'public'))
            ->filter();

        $this->assertSame(['Alpha', 'Beta', 'Delta'], $posts->pluck('title')->all());
    }

    public function testClonedQueriesKeepIndependentFiltersAndOrders(): void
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

    public function testFilteringKeepsTheSoftDeleteCallback(): void
    {
        request()->replace(['filter' => ['title' => 'Beta']]);

        $this->assertSame(1, ArchivedPost::filter()->delete());
        $this->assertSame(['Beta'], ArchivedPost::onlyTrashed()->pluck('title')->all());
    }

    public function testNextPageKeepsTheFilterAndDescendingOrder(): void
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

    public function testMalformedParametersDoNotDiscardValidFiltersAndSorts(): void
    {
        $this->getJson('/posts?filter[title][]=Alpha&filter[status]=public&sort[0][]=id&sort[]=-title')
            ->assertOk()
            ->assertJsonPath('total', 3)
            ->assertJsonPath('data.0.title', 'Delta');
    }

    public function testUndeclaredTrashedFilterCannotExposeDeletedPosts(): void
    {
        DB::table('posts')->where('title', 'Beta')->update(['deleted_at' => now()]);

        $this->getJson('/posts?filter[trashed]=with&filter[title]=Beta')
            ->assertOk()
            ->assertJsonPath('total', 0)
            ->assertJsonPath('data', []);
    }

    public function testJsonFalseIsAnExactFilterValue(): void
    {
        Route::post('/search', fn () => ArchivedPost::filterOnly(filterableBy: ['featured' => Where::class])
            ->orderBy('title')->pluck('title'));

        $this->postJson('/search', ['filter' => ['featured' => false]])
            ->assertOk()->assertExactJson(['Alpha', 'Gamma']);
    }

    #[TestWith(['filter[published_at]=2026-01-31'])]
    #[TestWith(['filter[published_at][from]=2026-01-31&filter[published_at][to]=2026-01-31'])]
    public function testCalendarDayIncludesBothEndpointsAndExcludesNull(string $query): void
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
