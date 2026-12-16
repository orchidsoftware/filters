<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Filtering;

use Illuminate\Database\Eloquent\Builder;
use Orchestra\Testbench\TestCase;
use Orchid\Filters\QueryFilter;
use Orchid\Filters\Tests\Fixtures\User;
use PHPUnit\Framework\Attributes\TestWith;

class QueryFilterTest extends TestCase
{
    /** @param array<string, mixed> $input */
    #[TestWith(['unused', ['verified' => 0]])]
    #[TestWith(['address.*', ['address' => ['city' => 'Paris']]])]
    #[TestWith(['*.address.*', ['home.address.city' => 'Paris']])]
    #[TestWith(['address.city', ['address' => ['city' => null]]])]
    public function testMatchingPathsActivateTheFilter(string $pattern, array $input): void
    {
        request()->replace($input);

        $query = User::filterOnly([new VerifiedFilter($pattern)]);

        $this->assertSame('select * from "users" where "verified_at" is not null', $query->toSql());
    }

    public function testAParentKeyDoesNotMatchAChildPattern(): void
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

    public function shouldApply(): bool
    {
        return $this->matches($this->pattern, 'verified');
    }

    public function run(Builder $builder): Builder
    {
        return $builder->whereNotNull('verified_at');
    }
}
