<?php

declare(strict_types=1);

namespace Orchid\Filters\Types;

use Illuminate\Database\Eloquent\Builder;

class DateRange extends Range
{
    protected function apply(Builder $query, string $column): void
    {
        $this->value()?->each(
            fn (mixed $date, string $op) => $query->whereDate($column, $op, self::dateValue($date)),
        );
    }
}
