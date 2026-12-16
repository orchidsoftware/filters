<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Fixtures;

use IteratorAggregate;
use Orchid\Filters\QueryFilter;
use Traversable;

/** @implements IteratorAggregate<int, class-string<QueryFilter>> */
class ContactFilters implements IteratorAggregate
{
    public function getIterator(): Traversable
    {
        yield NameFilter::class;
        yield EmailFilter::class;
    }
}
