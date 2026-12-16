<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Filtering;

use Orchestra\Testbench\TestCase;
use Orchid\Filters\Tests\Fixtures\FilteredPost;

class WhereDateTest extends TestCase
{
    public function testTheCreationDateIsBoundAsADate(): void
    {
        request()->replace(['filter' => ['created_at' => '2023-01-15']]);

        $query = FilteredPost::filter();

        $this->assertStringContainsString(
            'where strftime(\'%Y-%m-%d\', "created_at") = cast(? as text)',
            $query->toSql(),
        );
        $this->assertSame(['2023-01-15'], $query->getBindings());
    }

    public function testMissingDateLeavesTheQueryUnchanged(): void
    {
        $query = FilteredPost::filter();

        $this->assertSame('select * from "posts"', $query->toSql());
        $this->assertSame([], $query->getBindings());
    }
}
