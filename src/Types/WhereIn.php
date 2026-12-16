<?php

declare(strict_types=1);

namespace Orchid\Filters\Types;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Orchid\Filters\ColumnFilter;

class WhereIn extends ColumnFilter
{
    /**
     * Constrain the column to an array or comma-separated list of values.
     */
    public function run(Builder $builder): Builder
    {
        $value = $this->getHttpValue();
        $values = Collection::wrap(is_string($value) ? explode(',', $value) : $value);

        abort_if($values->contains(fn ($item) => is_array($item)), 400, 'Expected a flat list.');

        return $this->applyToColumn(
            $builder,
            fn (Builder $query, string $column) => $query->whereIn($column, $values),
        );
    }
}
