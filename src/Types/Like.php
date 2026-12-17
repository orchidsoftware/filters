<?php

declare(strict_types=1);

namespace Orchid\Filters\Types;

use Illuminate\Database\Eloquent\Builder;
use Orchid\Filters\ColumnFilter;

class Like extends ColumnFilter
{
    protected function apply(Builder $query, string $column): void
    {
        $query->whereLike($column, "%{$this->value()}%");
    }
}
