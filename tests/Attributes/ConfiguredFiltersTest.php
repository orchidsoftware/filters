<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Attributes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Orchestra\Testbench\TestCase;
use Orchid\Filters\Attributes\FilterableBy;
use Orchid\Filters\Filter;
use Orchid\Filters\Tests\Fixtures\FilteredUser;
use Orchid\Filters\Types\Where;
use PHPUnit\Framework\Attributes\Test;

class ConfiguredFiltersTest extends TestCase
{
    #[Test]
    public function theAttributeKeySelectsTheInputForAConfiguredFilter(): void
    {
        request()->replace(['filter' => ['active' => 1, 'term' => 'Ada', 'name' => 'ignored']]);

        $query = ConfiguredUser::filter();

        $this->assertSame('select * from "users" where "active" = ? and ("name" like ? or "email" like ?)', $query->toSql());
        $this->assertSame([1, '%Ada%', '%Ada%'], $query->getBindings());
    }

    #[Test]
    public function aFilterCanBeReusedUnderDifferentKeysWithAnExplicitRequest(): void
    {
        request()->replace(['filter' => ['first' => 'ignored']]);
        $search = new ContainsText(['name']);

        $query = FilteredUser::filterOnly(
            request: new Request(['filter' => ['second' => '0']]),
            filterableBy: ['first' => $search, 'second' => $search],
        );

        $this->assertSame(['%0%'], $query->getBindings());
    }

    #[Test]
    public function configuredAndBuiltInFiltersMatchTheSameRelatedRow(): void
    {
        $query = FilteredUser::filterOnly(
            request: new Request(['filter' => ['posts' => ['score' => 0, 'status' => 'draft']]]),
            filterableBy: ['posts.score' => new Minimum, 'posts.status' => Where::class],
        );

        $this->assertSame(1, substr_count($query->toSql(), 'exists ('));
        $this->assertStringContainsString('"posts"."score" >= ?', $query->toSql());
        $this->assertSame([0, 'draft'], $query->getBindings());
    }

    #[Test]
    public function classNamesUseTheSameInputRulesAsInstances(): void
    {
        request()->replace(['filter' => ['score' => 5, 'age' => [10]]]);

        $query = FilteredUser::filterOnly(filterableBy: ['score' => Minimum::class, 'age' => new Minimum]);

        $this->assertSame('select * from "users" where "score" >= ?', $query->toSql());
        $this->assertSame([5], $query->getBindings());
    }
}

#[FilterableBy([
    'active' => Where::class,
    'term'   => new ContainsText(['name', 'email']),
])]
class ConfiguredUser extends FilteredUser {}

final readonly class ContainsText implements Filter
{
    /** @param list<string> $columns */
    public function __construct(private array $columns) {}

    /** @param Builder<covariant Model> $query */
    public function apply(Builder $query, string $column, mixed $value): void
    {
        $query->whereAny($this->columns, 'like', "%{$value}%");
    }
}

final class Minimum implements Filter
{
    /** @param Builder<covariant Model> $query */
    public function apply(Builder $query, string $column, mixed $value): void
    {
        $query->where($column, '>=', $value);
    }
}
