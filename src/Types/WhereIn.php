<?php

declare(strict_types=1);

namespace Orchid\Filters\Types;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Orchid\Filters\ColumnFilter;

class WhereIn extends ColumnFilter
{
    public function shouldApply(): bool
    {
        return parent::shouldApply() && ! array_filter(Arr::wrap($this->getHttpValue()), is_array(...));
    }

    protected function apply(Builder $query, string $column): void
    {
        $value = $this->getHttpValue();

        $query->whereIn($column, is_string($value) ? Str::of($value)->explode(',') : Arr::wrap($value));
    }
}
