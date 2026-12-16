<?php

declare(strict_types=1);

namespace Orchid\Filters\Types;

use Illuminate\Database\Eloquent\Builder;
use Orchid\Filters\ColumnFilter;
use Stringable;

class Like extends ColumnFilter
{
    public function shouldApply(): bool
    {
        return parent::shouldApply() && $this->term() !== null;
    }

    private function term(): ?string
    {
        $value = $this->getHttpValue();

        return is_scalar($value) || $value instanceof Stringable ? (string) $value : null;
    }

    protected function apply(Builder $query, string $column): void
    {
        $query->whereLike($column, "%{$this->term()}%");
    }
}
