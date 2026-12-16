<?php

declare(strict_types=1);

namespace Orchid\Filters\Types;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Orchid\Filters\ColumnFilter;

class WhereBetween extends ColumnFilter
{
    protected function apply(Builder $query, string $column): void
    {
        $values = Arr::wrap($this->getHttpValue());

        abort_unless(
            count($values) === 2 && Arr::every($values, fn (mixed $value) => is_scalar($value)),
            400,
            'Expected two bounds.'
        );

        $query->whereBetween($column, $values);
    }
}
