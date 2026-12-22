<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Relationships;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Orchestra\Testbench\TestCase;
use Orchid\Filters\Tests\Fixtures\FilteredPost;
use Orchid\Filters\Tests\Fixtures\FilteredUser;
use Orchid\Filters\Types\Range;
use Orchid\Filters\Types\Search;
use Orchid\Filters\Types\Where;
use Orchid\Filters\Types\WhereIn;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

class MatchingPostsTest extends TestCase
{
    private int $matchingUser;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
        });
        Schema::create('posts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('author_id');
            $table->string('status');
            $table->integer('score');
        });

        $split = DB::table('users')->insertGetId([]);
        $this->matchingUser = DB::table('users')->insertGetId([]);

        DB::table('posts')->insert([
            ['author_id' => $split, 'status' => 'published', 'score' => 10],
            ['author_id' => $split, 'status' => 'draft', 'score' => 1],
            ['author_id' => $this->matchingUser, 'status' => 'published', 'score' => 1],
            ['author_id' => $this->matchingUser, 'status' => 'draft', 'score' => 10],
        ]);
    }

    #[Test]
    public function searchAndOtherFiltersMustMatchTheSamePost(): void
    {
        request()->replace(['filter' => ['posts.term' => 'publish', 'posts.score' => 1]]);

        $query = FilteredUser::filterOnly(filterableBy: [
            'posts.term'  => new Search(['status']),
            'posts.score' => Where::class,
        ]);

        $this->assertSame([$this->matchingUser], $query->pluck('id')->all());
    }

    /** @param list<int> $expected */
    #[Test]
    #[TestWith(['-10', '0', [0, -10]])]
    #[TestWith(['0', '0', [0]])]
    #[TestWith(['0', '1', [1, 0]])]
    public function scoreRangeAcrossZeroWithAStatusFilterAndDescendingSort(
        string $from, string $to, array $expected,
    ): void {
        DB::table('posts')->insert([
            ['author_id' => $this->matchingUser, 'status' => 'published', 'score' => -10],
            ['author_id' => $this->matchingUser, 'status' => 'published', 'score' => 0],
            ['author_id' => $this->matchingUser, 'status' => 'draft', 'score' => 0],
        ]);

        request()->replace([
            'filter' => ['score' => ['from' => $from, 'to' => $to], 'status' => 'published'],
            'sort'   => '-score',
        ]);

        $this->assertSame($expected, FilteredPost::filter(sortableBy: ['score'])->pluck('score')->all());
    }

    /** @param list<int> $expected */
    #[Test]
    #[TestWith(['posts_count', [0, 2, 3]])]
    #[TestWith(['-posts_count', [3, 2, 0]])]
    public function sortingByPostCountIncludesUsersWithoutPosts(string $sort, array $expected): void
    {
        DB::table('users')->insertGetId([]);
        DB::table('posts')->insert(['author_id' => $this->matchingUser, 'status' => 'draft', 'score' => 5]);
        request()->replace(['sort' => $sort]);

        $users = FilteredUser::query()->withCount('posts')->filter(sortableBy: ['posts_count']);

        $this->assertSame($expected, $users->get()->pluck('posts_count')->all());
    }

    #[Test]
    public function thePublicSortAliasDoesNotExposeTheAggregateColumn(): void
    {
        $allowed = ['best-score' => PublishedScoreSort::class];
        $request = new Request(['sort' => '-posts_max_score']);

        $query = FilteredUser::filterOnly(request: $request, sortableBy: $allowed)->defaultSort('id');

        $this->assertSame('select * from "users" order by "id" asc', $query->toSql());
        $this->assertSame([], $query->getBindings());
    }

    /** @param list<int> $scores */
    #[Test]
    #[TestWith(['-best-score', [10, 1]])]
    #[TestWith(['best-score', [1, 10]])]
    #[TestWith(['-best<>score', [10, 1]])]
    public function customAggregateSortUsesOnlyPublishedPosts(string $sort, array $scores): void
    {
        DB::table('posts')->insert([
            'author_id' => DB::table('users')->insertGetId([]),
            'status'    => 'draft',
            'score'     => 20,
        ]);
        $request = new Request(['sort' => $sort, 'filter' => ['posts.status' => 'published']]);

        $users = FilteredUser::filterOnly(
            request: $request,
            filterableBy: ['posts.status' => Where::class],
            sortableBy: ['best-score' => PublishedScoreSort::class, 'best<>score' => PublishedScoreSort::class],
        );

        $this->assertSame($scores, $users->get()->pluck('posts_max_score')->all());
    }

    #[Test]
    public function reusingARelatedFilterAfterAnExceptionUsesTheNextRequest(): void
    {
        $filter = new class('posts.status') extends Where
        {
            protected function apply(Builder $query, string $column): void
            {
                if ($this->value() === 'invalid') {
                    throw new InvalidArgumentException('Unknown status.');
                }

                parent::apply($query, $column);
            }
        };

        try {
            FilteredUser::filterOnly([$filter], new Request(['filter' => ['posts.status' => 'invalid']]));
            $this->fail('Expected the invalid status to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Unknown status.', $exception->getMessage());
        }

        $request = Request::create('/users?filter[posts.status]=published&filter[posts.score]=1');
        $users = FilteredUser::filterOnly([$filter, new Range('posts.score')], $request);

        $this->assertSame([$this->matchingUser], $users->pluck('id')->all());
    }

    #[Test]
    public function malformedRelatedFilterLeavesItsValidSiblingInEffect(): void
    {
        DB::table('posts')->insert(['author_id' => $this->matchingUser, 'status' => 'published', 'score' => 5]);

        $request = Request::create('/users?filter[posts.status][]=draft&filter[posts.score]=5');
        $users = FilteredUser::filterOnly(request: $request, filterableBy: [
            'posts.status' => Where::class,
            'posts.score'  => Range::class,
        ]);

        $this->assertSame([$this->matchingUser], $users->pluck('id')->all());
    }

    #[Test]
    public function anEmptyRelatedListMatchesNoUsers(): void
    {
        $request = new Request(['filter' => ['posts.status' => []]]);

        $query = FilteredUser::filterOnly(request: $request, filterableBy: ['posts.status' => WhereIn::class]);

        $this->assertFalse($query->exists());
    }

    #[Test]
    public function filteringPostsDoesNotEnableIncludesOrSorting(): void
    {
        DB::table('users')->insertGetId([]);
        $request = Request::create('/users?filter[posts.status]=draft&include=posts&sort=posts.status');

        $query = FilteredUser::filterOnly(request: $request, filterableBy: ['posts.status' => Where::class]);

        $this->assertSame([], $query->getEagerLoads());
        $this->assertNull($query->getQuery()->orders);
        $this->assertSame(2, $query->count());
    }

    #[Test]
    public function theSamePostMustMatchBothFilters(): void
    {
        $request = Request::create('/users?filter[posts.status]=published&filter[posts.score]=1');
        $users = FilteredUser::filterOnly(request: $request, filterableBy: [
            'posts.status' => Where::class,
            'posts.score'  => Range::class,
        ]);

        $this->assertSame([$this->matchingUser], $users->pluck('id')->all());
    }

    #[Test]
    public function includingPostsLoadsTheEntireRelationshipOfMatchingUsers(): void
    {
        $request = Request::create('/users?filter[posts.status]=published&filter[posts.score]=1&include=posts');
        $user = FilteredUser::filterOnly(
            [new Range('posts.score')],
            request: $request,
            filterableBy: ['posts.status' => Where::class],
            includable: ['posts'],
        )->sole();

        $this->assertTrue($user->relationLoaded('posts'));
        $this->assertEqualsCanonicalizing(['published', 'draft'], $user->posts->pluck('status')->all());
    }
}

final class PublishedScoreSort
{
    /**
     * @param Builder<FilteredUser> $query
     * @param 'asc'|'desc'          $direction
     */
    public function __invoke(Builder $query, string $property, string $direction): void
    {
        $query->withMax(['posts' => fn (Builder $posts) => $posts->where('status', 'published')], 'score')
            ->orderBy('posts_max_score', $direction);
    }
}
