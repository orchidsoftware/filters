<?php

declare(strict_types=1);

namespace Orchid\Filters\Types;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Orchid\Filters\ColumnFilter;

class WhereIn extends ColumnFilter
{
    /** @return Collection<array-key, mixed>|null */
    public function value(): ?Collection
    {
        $value = $this->input();
        $values = is_string($value)
            ? Str::of($value)->explode(',')->map(static fn (string $item) => trim($item))
            : Collection::wrap($value);

        return $value === null || $values->contains(fn (mixed $item) => is_array($item)) ? null : $values;
    }

    protected function apply(Builder $query, string $column): void
    {
        $query->whereIn($column, $this->value());
    }
}
