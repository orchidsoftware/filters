<?php

declare(strict_types=1);

namespace Orchid\Filters\Types;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Orchid\Filters\ColumnFilter;

class WhereDateBetween extends ColumnFilter
{
    public function shouldApply(): bool
    {
        return parent::shouldApply() && $this->bounds() !== [];
    }

    protected function apply(Builder $query, string $column): void
    {
        foreach ($this->bounds() as $operator => $bound) {
            $query->whereDate($column, $operator, $bound);
        }
    }

    /** @return array<string, string|DateTimeInterface> */
    private function bounds(): array
    {
        $value = Arr::wrap($this->getHttpValue());
        $bounds = array_filter(['>=' => $value['start'] ?? null, '<=' => $value['end'] ?? null], filled(...));

        $dates = array_filter(
            $bounds,
            fn (mixed $date) => is_string($date) || $date instanceof DateTimeInterface,
        );

        return $dates === $bounds ? $dates : [];
    }
}
