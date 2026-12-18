<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Filtering;

use Illuminate\Database\Eloquent\Builder;
use Orchestra\Testbench\TestCase;
use Orchid\Filters\QueryFilter;
use Orchid\Filters\Tests\Fixtures\User;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

class QueryFilterTest extends TestCase
{
    /** @param array<string, mixed> $input */
    #[Test]
    #[TestWith(['unused', ['verified' => 0]])]
    #[TestWith(['address.*', ['address' => ['city' => 'Paris']]])]
    #[TestWith(['*.address.*', ['home.address.city' => 'Paris']])]
    #[TestWith(['address.city', ['address' => ['city' => null]]])]
    public function matchingPathsActivateTheFilter(string $pattern, array $input): void
    {
        request()->replace($input);

        $query = User::filterOnly([new VerifiedFilter($pattern)]);

        $this->assertSame('select * from "users" where "verified_at" is not null', $query->toSql());
    }

    #[Test]
    public function aFilterCanRequireAnExplicitOptIn(): void
    {
        $filter = new class extends QueryFilter
        {
            public function shouldApply(): bool
            {
                return $this->request->boolean('verified');
            }

            public function run(Builder $builder): Builder
            {
                return $builder->whereNotNull('verified_at');
            }
        };

        request()->replace(['verified' => '0']);
        $this->assertSame('select * from "users"', User::filterOnly([$filter])->toSql());

        request()->replace(['verified' => '1']);
        $this->assertSame('select * from "users" where "verified_at" is not null', User::filterOnly([$filter])->toSql());
    }

    #[Test]
    public function aParentKeyDoesNotMatchAChildPattern(): void
    {
        request()->replace(['address' => 'Paris']);

        $query = User::filterOnly([new VerifiedFilter('address.*')]);

        $this->assertSame('select * from "users"', $query->toSql());
    }
}

class VerifiedFilter extends QueryFilter
{
    public function __construct(private readonly string $pattern)
    {
        parent::__construct();
    }

    public function parameters(): array
    {
        return [$this->pattern, 'verified'];
    }

    public function run(Builder $builder): Builder
    {
        return $builder->whereNotNull('verified_at');
    }
}
