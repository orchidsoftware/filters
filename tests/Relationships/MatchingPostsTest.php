<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Relationships;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use Orchid\Filters\Tests\Fixtures\FilteredUser;
use Orchid\Filters\Types\Range;
use Orchid\Filters\Types\Where;
use Orchid\Filters\Types\WhereIn;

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

    public function testMalformedRelatedFilterLeavesItsValidSiblingInEffect(): void
    {
        DB::table('posts')->insert(['author_id' => $this->matchingUser, 'status' => 'published', 'score' => 5]);

        $request = Request::create('/users?filter[posts.status][]=draft&filter[posts.score]=5');
        $users = FilteredUser::filterOnly(request: $request, filterableBy: [
            'posts.status' => Where::class,
            'posts.score'  => Range::class,
        ]);

        $this->assertSame([$this->matchingUser], $users->pluck('id')->all());
    }

    public function testAnEmptyRelatedListMatchesNoUsers(): void
    {
        $request = new Request(['filter' => ['posts.status' => []]]);

        $query = FilteredUser::filterOnly(request: $request, filterableBy: ['posts.status' => WhereIn::class]);

        $this->assertFalse($query->exists());
    }

    public function testFilteringPostsDoesNotEnableIncludesOrSorting(): void
    {
        DB::table('users')->insertGetId([]);
        $request = Request::create('/users?filter[posts.status]=draft&include=posts&sort=posts.status');

        $query = FilteredUser::filterOnly(request: $request, filterableBy: ['posts.status' => Where::class]);

        $this->assertSame([], $query->getEagerLoads());
        $this->assertNull($query->getQuery()->orders);
        $this->assertSame(2, $query->count());
    }

    public function testTheSamePostMustMatchBothFilters(): void
    {
        $request = Request::create('/users?filter[posts.status]=published&filter[posts.score]=1');
        $users = FilteredUser::filterOnly(request: $request, filterableBy: [
            'posts.status' => Where::class,
            'posts.score'  => Range::class,
        ]);

        $this->assertSame([$this->matchingUser], $users->pluck('id')->all());
    }

    public function testIncludingPostsLoadsTheEntireRelationshipOfMatchingUsers(): void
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
