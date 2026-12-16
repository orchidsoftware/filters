<?php

declare(strict_types=1);

namespace Orchid\Filters\Types;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Orchid\Filters\ColumnFilter;

class WhereDate extends ColumnFilter
{
    public function shouldApply(): bool
    {
        return parent::shouldApply() && $this->date() !== null;
    }

    private function date(): string|DateTimeInterface|null
    {
        $value = $this->getHttpValue();

        return is_string($value) || $value instanceof DateTimeInterface ? $value : null;
    }

    protected function apply(Builder $query, string $column): void
    {
        $query->whereDate($column, $this->date());
    }
}
