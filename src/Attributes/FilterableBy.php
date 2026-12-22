<?php

declare(strict_types=1);

namespace Orchid\Filters\Attributes;

use Attribute;
use Orchid\Filters\HttpFilter;

/**
 * Declare the columns and filter types accepted from the URL.
 *
 * @phpstan-import-type FilterItem from HttpFilter
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class FilterableBy
{
    /**
     * @param array<array-key, FilterItem> $columns
     */
    public function __construct(public array $columns) {}
}
