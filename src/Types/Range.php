<?php

declare(strict_types=1);

namespace Orchid\Filters\Types;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Orchid\Filters\ColumnFilter;

class Range extends ColumnFilter
{
    /** @return Collection<string, mixed>|null */
    public function value(): ?Collection
    {
        $value = $this->input();

        $bounds = collect(is_array($value)
            ? ['>=' => $value['from'] ?? null, '<=' => $value['to'] ?? null]
            : ['=' => $value]);

        $valid = $bounds->whereNotNull()->every(
            fn (mixed $bound) => is_scalar($bound) || $bound instanceof DateTimeInterface,
        );

        $bounds = $bounds->filter(filled(...));

        return $valid && $bounds->isNotEmpty() ? $bounds : null;
    }

    protected function apply(Builder $query, string $column): void
    {
        $this->value()?->each(
            fn (mixed $bound, string $operator) => $query->where($column, $operator, $bound),
        );
    }
}
