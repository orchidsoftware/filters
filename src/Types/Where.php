<?php

declare(strict_types=1);

namespace Orchid\Filters\Types;

use Illuminate\Database\Eloquent\Builder;
use Orchid\Filters\ColumnFilter;

class Where extends ColumnFilter
{
    public function shouldApply(): bool
    {
        return parent::shouldApply() && ! is_array($this->getHttpValue());
    }

    protected function apply(Builder $query, string $column): void
    {
        $query->where($column, $this->getHttpValue());
    }
}
