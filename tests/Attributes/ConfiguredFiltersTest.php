<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Attributes;

use Illuminate\Http\Request;
use Orchestra\Testbench\TestCase;
use Orchid\Filters\Attributes\FilterableBy;
use Orchid\Filters\Tests\Fixtures\FilteredUser;
use Orchid\Filters\Types\Like;
use Orchid\Filters\Types\Where;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;

class ConfiguredFiltersTest extends TestCase
{
    #[Test]
    public function filterAttributesCanBeReadBeforeARequestIsBound(): void
    {
        $request = request();
        app()->forgetInstance('request');

        try {
            $attribute = (new ReflectionClass(ConfiguredUser::class))->getAttributes(FilterableBy::class)[0];
            $filters = $attribute->newInstance()->columns;
        } finally {
            app()->instance('request', $request);
        }

        $query = FilteredUser::filterOnly(
            request: new Request(['filter' => ['name' => 'desk']]),
            filterableBy: $filters,
        );

        $this->assertSame(['%desk%'], $query->getBindings());
    }

    #[Test]
    public function filterAttributesAcceptInstancesAlongsideClassNames(): void
    {
        request()->replace(['filter' => ['active' => 1, 'name' => 'Ada']]);

        $query = ConfiguredUser::filter();

        $this->assertSame('select * from "users" where "active" = ? and "name" like ?', $query->toSql());
        $this->assertSame([1, '%Ada%'], $query->getBindings());
    }
}

#[FilterableBy([
    'active' => Where::class,
    new Like('name'),
])]
class ConfiguredUser extends FilteredUser {}
