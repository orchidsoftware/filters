<?php

declare(strict_types=1);

namespace Orchid\Filters\Types;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Orchid\Filters\ColumnFilter;

class WhereBetween extends ColumnFilter
{
    public function shouldApply(): bool
    {
        $values = Arr::wrap($this->getHttpValue());

        return parent::shouldApply()
            && count($values) === 2
            && Arr::every($values, fn (mixed $value) => is_scalar($value));
    }

    protected function apply(Builder $query, string $column): void
    {
        $query->whereBetween($column, Arr::wrap($this->getHttpValue()));
    }
}
