<?php

declare(strict_types=1);

namespace Orchid\Filters;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Stringable;

interface Filter
{
    /**
     * @param Builder<covariant Model> $query
     * @param scalar|Stringable        $value
     */
    public function apply(Builder $query, string $column, mixed $value): void;
}
