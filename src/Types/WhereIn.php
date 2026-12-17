<?php

declare(strict_types=1);

namespace Orchid\Filters\Types;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Orchid\Filters\ColumnFilter;

class WhereIn extends ColumnFilter
{
    public function shouldApply(): bool
    {
        return parent::shouldApply()
            && ! Collection::wrap($this->getHttpValue())->contains(fn (mixed $item) => is_array($item));
    }

    protected function apply(Builder $query, string $column): void
    {
        $value = $this->getHttpValue();

        $values = is_string($value) ? Str::of($value)->explode(',') : Collection::wrap($value);

        $query->whereIn($column, $values);
    }
}
