<?php

declare(strict_types=1);

namespace Orchid\Filters\Types;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Orchid\Filters\ColumnFilter;

class WhereMinMax extends ColumnFilter
{
    public function shouldApply(): bool
    {
        return parent::shouldApply() && $this->bounds() !== [];
    }

    protected function apply(Builder $query, string $column): void
    {
        foreach ($this->bounds() as $operator => $bound) {
            $query->where($column, $operator, $bound);
        }
    }

    /** @return array<string, mixed> */
    private function bounds(): array
    {
        $value = Arr::wrap($this->getHttpValue());
        $bounds = array_filter(['>=' => $value['min'] ?? null, '<=' => $value['max'] ?? null], filled(...));

        return array_filter($bounds, is_array(...)) ? [] : $bounds;
    }
}
