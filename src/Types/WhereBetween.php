<?php

declare(strict_types=1);

namespace Orchid\Filters\Types;

use Illuminate\Database\Eloquent\Builder;
use Orchid\Filters\ColumnFilter;

class WhereBetween extends ColumnFilter
{
    /**
     * Constrain the column to the submitted value range.
     */
    public function run(Builder $builder): Builder
    {
        $values = $this->getHttpValue();

        abort_unless(
            is_array($values)
                && count($values) === 2
                && collect($values)->every(fn ($value) => is_scalar($value)),
            400,
            'Expected two bounds.'
        );

        return $this->applyToColumn(
            $builder,
            fn (Builder $query, string $column) => $query->whereBetween($column, $values),
        );
    }
}
