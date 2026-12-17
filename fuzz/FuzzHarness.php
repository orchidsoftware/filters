<?php

declare(strict_types=1);

namespace Fuzz;

use Error;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\Foundation\Application;
use Orchid\Filters\HttpFilter;
use Orchid\Filters\Types\Like;
use Orchid\Filters\Types\Range;
use Orchid\Filters\Types\Where;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

/**
 * Fuzzing harness for the filter pipeline.
 *
 * Every iteration treats the raw query string as hostile user input and runs it
 * through a real SQLite database. Only HttpException (the 400 abort from
 * sanitize) is expected; QueryException, TypeError, ErrorException from
 * warnings and LogicException are reported as fuzzer crashes.
 */
class FuzzHarness
{
    private const int SCENARIO_COUNT = 10;

    /**
     * Titles seeded into the posts table. The LIKE oracle compares query
     * results against this list.
     *
     * @var list<string>
     */
    private const array TITLES = [
        'Alpha',
        'Alpha Beta',
        "O'Reilly %_ C:\\Books \"q\"",
        "Alpha\x00Beta",
        'Привет мир',
        'zzz',
    ];

    public static function boot(): self
    {
        $app = Application::create(options: [
            'load_environment_variables' => false,
        ]);
        $app->boot();

        $config = $app['config'];
        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', [
            'driver'                  => 'sqlite',
            'database'                => ':memory:',
            'prefix'                  => '',
            'foreign_key_constraints' => false,
        ]);

        self::migrate();
        self::seed();

        return new self;
    }

    public function run(string $input): void
    {
        $scenario = $input === '' ? 0 : (ord($input[0]) - 48) % self::SCENARIO_COUNT;

        $params = self::parseQuery(substr($input, 1));
        $request = Request::create('/fuzz', SymfonyRequest::METHOD_GET, $params);
        app()->instance('request', $request);

        $filter = new HttpFilter($request);
        $filter->isSortedBy('title');
        $filter->sortDirection('title');
        $filter->filterValue('title');
        $filter->includes(new FuzzPost);

        $probe = $request->input('probe');
        if (is_string($probe)) {
            HttpFilter::sanitize($probe);
        }

        $query = $this->pipeline($scenario, $request);

        if ($query === null) {
            if ($scenario === 6) {
                FuzzProfile::query()->firstOrFail()->loadIncludes();
            }

            return;
        }

        // Security oracle: the identical pipeline fed with canary data of the
        // same shape must compile to byte-identical SQL. A difference means
        // user input was interpolated into the statement instead of bound.
        $canary = $this->pipeline($scenario, Request::create('/fuzz', SymfonyRequest::METHOD_GET, self::canaryized($params)));
        app()->instance('request', $request);
        $this->assertUserInputStaysBound($query, $canary);

        try {
            $rows = $query->get();
        } finally {
            if ($scenario === 7) {
                DB::table('posts')->where('title', 'Trashed Probe')->delete();
            }
        }

        if ($scenario === 0) {
            $this->assertLikeMatches($request, $rows);
        }

        if ($scenario === 7) {
            $this->assertProtectedRowsStayHidden($rows);
        }
    }

    /**
     * Build the query of one scenario against the given request.
     */
    private function pipeline(int $scenario, Request $request): ?Builder
    {
        app()->instance('request', $request);

        return match ($scenario) {
            0 => FuzzPost::filter(),
            1 => FuzzPost::filterOnly(filterableBy: [
                'title'              => Like::class,
                'score'              => Range::class,
                'metadata'           => Where::class,
                'metadata->ru->name' => Like::class,
            ], sortableBy: ['title', 'metadata->items->1']),
            2       => FuzzUser::filter(),
            3       => FuzzProfile::filter(),
            4       => FuzzUser::filter([FuzzNameFilter::class]),
            5       => (new FuzzSanitizingHttpFilter($request))->build(FuzzPost::query()),
            6       => null,
            7       => $this->exercisesProtectedRows(),
            8       => FuzzPost::filterOnly(sortableBy: ['title' => FuzzTitleSorter::class, 'score']),
            9       => FuzzUser::filterOnly([FuzzNameFilter::class], request: $request,
                filterableBy: ['name' => Like::class], sortableBy: ['name'], includable: ['posts']),
            default => null,
        };
    }

    /**
     * Filter an archive that soft-deletes and hides rows. A trashed probe row
     * is inserted for every run and removed afterwards.
     *
     * @return Builder<ArchivedFuzzPost>
     */
    private function exercisesProtectedRows(): Builder
    {
        DB::table('posts')->insert([
            'title'      => 'Trashed Probe',
            'status'     => 'public',
            'featured'   => 0,
            'score'      => 1,
            'deleted_at' => '2026-01-01 00:00:00',
        ]);

        return ArchivedFuzzPost::filter();
    }

    /**
     * @param iterable<int, ArchivedFuzzPost> $rows
     */
    private function assertProtectedRowsStayHidden(iterable $rows): void
    {
        foreach ($rows as $row) {
            if ($row->status === 'secret' || $row->title === 'Trashed Probe') {
                throw new Error(sprintf(
                    'Scope bypass: protected row [%s / %s] is visible to the user.',
                    $row->title,
                    $row->status,
                ));
            }
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function parseQuery(string $queryString): array
    {
        $params = [];

        if ($queryString === '') {
            return $params;
        }

        // PHP-core query-string parsing limits are not part of the library
        // contract. The error-control operator silences them without churning
        // error handlers, which leaks memory on every call under PHP 8.5.
        @parse_str($queryString, $params);

        return $params;
    }

    /**
     * Replace every piece of filter data with same-shaped junk. Comma counts
     * and emptiness are preserved, so the query structure cannot change, only
     * the content that gets bound. Whitespace-only segments stay empty: the
     * library legitimately drops blank bounds (filled()). Sort, include and
     * probe are selectors over developer whitelists, not data, and stay
     * untouched.
     *
     * @param array<array-key, mixed> $params
     *
     * @return array<array-key, mixed>
     */
    private static function canaryized(array $params): array
    {
        foreach ($params as $key => $value) {
            if ($key === 'sort' || $key === 'include' || $key === 'probe') {
                continue;
            }

            $params[$key] = self::canaryValue($value);
        }

        return $params;
    }

    private static function canaryValue(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::canaryValue(...), $value);
        }

        if (! is_string($value)) {
            return $value;
        }

        return implode(',', array_map(
            static fn (string $segment): string => trim($segment) === '' ? '' : str_repeat('x', strlen($segment)),
            explode(',', $value),
        ));
    }

    /**
     * Security oracle: user data may enter the query only as a bound parameter.
     * If any input were interpolated into the SQL text, the canary build would
     * compile to a different string.
     */
    private function assertUserInputStaysBound(Builder $query, Builder $canary): void
    {
        $sql = $query->toSql();
        $canarySql = $canary->toSql();

        // Self-relation subqueries share an incremental alias counter that
        // depends on build order, not on user input.
        $sql = preg_replace('/laravel_reserved_\d+/', 'laravel_reserved_N', $sql);
        $canarySql = preg_replace('/laravel_reserved_\d+/', 'laravel_reserved_N', $canarySql);

        if ($sql !== $canarySql) {
            throw new Error(sprintf(
                "User input reached the SQL text instead of a binding.\nWith input:  %s\nWith canary: %s",
                $sql,
                $canarySql,
            ));
        }
    }

    /**
     * A LIKE search must return exactly the rows containing the term, even
     * when the term holds null bytes, quotes or unicode.
     *
     * @param iterable<int, FuzzPost> $rows
     */
    private function assertLikeMatches(Request $request, iterable $rows): void
    {
        $needle = $request->input('filter.title');

        // Wildcards and escapes legitimately alter matching, so only plain
        // substrings are compared against the seeded titles. Titles holding a
        // null byte are skipped because SQLite LIKE can miss text after it.
        // See PostEndpointTest::testLikeMatchesEloquentForTitlesContainingANullByte.
        // Any further filter key narrows the result set for its own reasons,
        // so the oracle only speaks when the search is the sole constraint.
        if (! is_string($needle) || $needle === ''
            || strpbrk($needle, '%_\\') !== false || str_contains($needle, "\x00")) {
            return;
        }

        $filters = $request->input('filter');

        if (! is_array($filters) || array_keys($filters) !== ['title']) {
            return;
        }

        $returned = [];

        foreach ($rows as $row) {
            $title = (string) $row->title;
            $returned[] = $title;

            if (! self::asciiContains($title, $needle)) {
                throw new Error(sprintf(
                    'LIKE leak: row [%s] matched search [%s] though it does not contain the term.',
                    addcslashes($title, "\0..\37"),
                    addcslashes($needle, "\0..\37"),
                ));
            }
        }

        foreach (self::TITLES as $title) {
            if (str_contains($title, "\x00")) {
                continue;
            }

            if (self::asciiContains($title, $needle) && ! in_array($title, $returned, true)) {
                throw new Error(sprintf(
                    'LIKE gap: row [%s] contains the search term [%s] but was not returned.',
                    addcslashes($title, "\0..\37"),
                    addcslashes($needle, "\0..\37"),
                ));
            }
        }
    }

    private static function asciiContains(string $haystack, string $needle): bool
    {
        return str_contains(self::asciiLower($haystack), self::asciiLower($needle));
    }

    /**
     * SQLite LIKE folds ASCII case only, mirror that exactly.
     */
    private static function asciiLower(string $value): string
    {
        return strtr($value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    }

    private static function migrate(): void
    {
        Schema::create('users', function ($table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
        });

        Schema::create('posts', function ($table): void {
            $table->id();
            $table->string('title');
            $table->string('status');
            $table->boolean('featured');
            $table->integer('score')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->text('metadata')->nullable();
            $table->integer('author_id')->nullable();
            $table->timestamp('deleted_at')->nullable();
        });

        Schema::create('profiles', function ($table): void {
            $table->id();
            $table->integer('user_id')->nullable();
            $table->string('city');
            $table->integer('parent_id')->nullable();
        });
    }

    private static function seed(): void
    {
        DB::table('users')->insert([
            ['id' => 1, 'name' => 'Alpha User', 'email' => 'alpha@example.com'],
            ['id' => 2, 'name' => 'Beta User', 'email' => 'beta@example.com'],
            ['id' => 3, 'name' => 'Gamma User', 'email' => 'gamma@example.com'],
        ]);

        DB::table('posts')->insert([
            [
                'title'        => 'Alpha',
                'status'       => 'public',
                'featured'     => 1,
                'score'        => 10,
                'published_at' => '2026-01-31 23:59:59',
                'created_at'   => '2026-01-01 10:00:00',
                'metadata'     => '{"ru":{"name":"Alpha RU"},"items":["first","second"],"01":"lead"}',
                'author_id'    => 1,
            ],
            [
                'title'        => 'Alpha Beta',
                'status'       => 'draft',
                'featured'     => 0,
                'score'        => 5,
                'published_at' => '2026-02-01 00:00:00',
                'created_at'   => '2026-01-15 10:00:00',
                'metadata'     => '{"ru":{"name":"Beta RU"},"items":[]}',
                'author_id'    => 1,
            ],
            [
                'title'        => "O'Reilly %_ C:\\Books \"q\"",
                'status'       => 'public',
                'featured'     => 0,
                'score'        => null,
                'published_at' => null,
                'created_at'   => '2026-02-28 10:00:00',
                'metadata'     => null,
                'author_id'    => 2,
            ],
            [
                'title'        => "Alpha\x00Beta",
                'status'       => 'secret',
                'featured'     => 1,
                'score'        => 0,
                'published_at' => '2026-01-31 00:00:00',
                'created_at'   => '2026-01-31 10:00:00',
                'metadata'     => '{"ru":{"name":"NUL RU"},"items":["only"]}',
                'author_id'    => 2,
            ],
            [
                'title'        => 'Привет мир',
                'status'       => 'public',
                'featured'     => 0,
                'score'        => -3,
                'published_at' => null,
                'created_at'   => '2026-03-01 10:00:00',
                'metadata'     => '{"ru":{"name":"Привет RU"},"items":[0,1,2]}',
                'author_id'    => 3,
            ],
            [
                'title'        => 'zzz',
                'status'       => 'draft',
                'featured'     => 1,
                'score'        => 100,
                'published_at' => '2026-06-30 12:00:00',
                'created_at'   => '2026-06-30 12:00:00',
                'metadata'     => '{"ru":{"name":"Zed"},"items":[7,8,9]}',
                'author_id'    => 3,
            ],
        ]);

        DB::table('profiles')->insert([
            ['id' => 1, 'user_id' => 1, 'city' => 'Berlin', 'parent_id' => null],
            ['id' => 2, 'user_id' => 2, 'city' => 'Alaska', 'parent_id' => 1],
            ['id' => 3, 'user_id' => 3, 'city' => 'berlin', 'parent_id' => 2],
        ]);
    }
}
