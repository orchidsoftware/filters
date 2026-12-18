<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Scopes;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Orchestra\Testbench\TestCase;
use Orchid\Filters\QueryFilter;
use Orchid\Filters\Tests\Fixtures\ContactFilters;
use Orchid\Filters\Tests\Fixtures\EmailFilter;
use Orchid\Filters\Tests\Fixtures\NameFilter;
use Orchid\Filters\Tests\Fixtures\User;
use PHPUnit\Framework\Attributes\Test;
use stdClass;
use TypeError;

class FilterableTest extends TestCase
{
    #[Test]
    public function overriddenScopePreservesParentAndQueryChaining(): void
    {
        $user = new class extends User
        {
            #[Scope]
            protected function defaultSort(Builder $query, string $column, string $direction = 'asc'): Builder
            {
                return parent::defaultSort($query, $column, $direction)->orderBy('name');
            }
        };

        $this->assertSame(
            'select * from "users" order by "id" desc, "name" asc',
            $user->newQuery()->defaultSort('id', 'desc')->toSql(),
        );
    }

    #[Test]
    public function missingRequestKeysLeaveTheQueryUnchanged(): void
    {
        $sql = User::filterOnly([
            NameFilter::class,
            EmailFilter::class,
        ])->toSql();

        $this->assertEquals('select * from "users"', $sql);
    }

    #[Test]
    public function onlyTheMatchingFilterRuns(): void
    {
        request()->merge([
            'name' => 'Alexandr',
        ]);

        $sql = User::filterOnly([
            NameFilter::class,
            EmailFilter::class,
        ])->toSql();

        $this->assertEquals('select * from "users" where "name" = ?', $sql);
    }

    #[Test]
    public function allMatchingFiltersRun(): void
    {
        request()->merge([
            'name'  => 'Alexandr',
            'email' => 'alex@example.com',
        ]);

        $sql = User::filterOnly([
            NameFilter::class,
            EmailFilter::class,
        ])->toSql();

        $this->assertEquals('select * from "users" where "name" = ? and "email" = ?', $sql);
    }

    #[Test]
    public function explicitFiltersCanBeChainedWithFilterAndDefaultSort(): void
    {
        request()->merge([
            'name'  => 'Alexandr',
            'email' => 'alex@example.com',
        ]);

        $sql = User::filterOnly([
            NameFilter::class,
            EmailFilter::class,
        ])
            ->filter()
            ->defaultSort('created_at', 'asc')
            ->toSql();

        $this->assertEquals('select * from "users" where "name" = ? and "email" = ? order by "created_at" asc', $sql);
    }

    #[Test]
    public function defaultSort(): void
    {
        $sql = User::filter()->defaultSort('created_at')->toSql();

        $this->assertEquals('select * from "users" order by "created_at" asc', $sql);

        $sql = User::filter()->defaultSort('created_at', 'desc')->toSql();

        $this->assertEquals('select * from "users" order by "created_at" desc', $sql);
    }

    #[Test]
    public function defaultSortWithParams(): void
    {
        request()->merge([
            'sort' => '-created_at',
        ]);

        $sql = User::filter()->defaultSort('created_at')->toSql();

        $this->assertEquals('select * from "users" order by "created_at" desc', $sql);

        request()->merge([
            'sort' => 'created_at',
        ]);

        $sql = User::filter()->defaultSort('created_at', 'desc')->toSql();

        $this->assertEquals('select * from "users" order by "created_at" asc', $sql);
    }

    #[Test]
    public function aGroupAppliesTheSameFiltersAsAnArray(): void
    {
        request()->merge([
            'name'  => 'Alexandr',
            'email' => 'alex@example.com',
        ]);

        $sqlApply = User::filterOnly([
            NameFilter::class,
            EmailFilter::class,
        ])->toSql();

        $sqlGroup = User::filterOnly(ContactFilters::class)->toSql();

        $this->assertSame($sqlApply, $sqlGroup);
    }

    #[Test]
    public function filterOnlySkipsModelFiltersAndSorting(): void
    {
        request()->replace(['filter' => ['id' => 42], 'sort' => '-id', 'name' => 'Jane']);

        $explicit = User::filterOnly(ContactFilters::class);
        $combined = User::filter(filters: ContactFilters::class);

        $this->assertSame('select * from "users" where "name" = ?', $explicit->toSql());
        $this->assertSame(['Jane'], $explicit->getBindings());
        $this->assertSame('select * from "users" where "id" = ? and "name" = ? order by "id" desc', $combined->toSql());
        $this->assertSame([42, 'Jane'], $combined->getBindings());
    }

    #[Test]
    public function filterAcceptsArraysAndGroupClasses(): void
    {
        request()->merge([
            'name'  => 'Alexandr',
            'email' => 'alex@example.com',
        ]);

        $sqlApply = User::filterOnly([
            NameFilter::class,
            EmailFilter::class,
        ])->toSql();

        $shortSqlApply = User::filter([
            NameFilter::class,
            EmailFilter::class,
        ])->toSql();

        $this->assertSame($sqlApply, $shortSqlApply);

        $sqlGroup = User::filterOnly(ContactFilters::class)->toSql();
        $shortSqlGroup = User::filter(ContactFilters::class)->toSql();

        $this->assertSame($sqlGroup, $shortSqlGroup);
    }

    #[Test]
    public function queryFilterCanBeAppliedWithoutAScreen(): void
    {
        $filter = new class extends QueryFilter
        {
            public function run(Builder $builder): Builder
            {
                return $builder->whereNotNull('email_verified_at');
            }
        };

        $this->assertSame([], $filter->parameters());
        $this->assertTrue($filter->shouldApply());

        $query = User::filter([$filter]);

        $this->assertSame(
            'select * from "users" where "email_verified_at" is not null',
            $query->toSql(),
        );
    }

    #[Test]
    public function groupCanYieldFilterClassesAndInstances(): void
    {
        request()->merge(['name' => 'Jane', 'email' => 'jane@example.com']);

        $group = (static function () {
            yield NameFilter::class;
            yield new EmailFilter;
        })();

        $query = User::filterOnly($group);

        $this->assertSame('select * from "users" where "name" = ? and "email" = ?', $query->toSql());
        $this->assertSame(['Jane', 'jane@example.com'], $query->getBindings());
    }

    #[Test]
    public function invalidGroupCannotSilentlySkipFilters(): void
    {
        app()->instance(ContactFilters::class, new stdClass);

        $this->expectException(TypeError::class);

        User::filter(ContactFilters::class);
    }
}
