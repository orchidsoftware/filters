<?php

declare(strict_types=1);

namespace Orchid\Filters;

use Illuminate\Database\Eloquent\Builder;
use LogicException;

/** @internal */
final class ConfiguredFilter extends ColumnFilter
{
    private function __construct(string $column, private readonly Filter $filter)
    {
        parent::__construct($column);
    }

    /** @param Filter|class-string<Filter|QueryFilter> $definition */
    public static function resolve(string $column, Filter|string $definition): QueryFilter
    {
        $filter = is_string($definition) ? resolve($definition, ['column' => $column]) : $definition;

        if ($filter instanceof Filter) {
            return new self($column, $filter);
        }

        if (! $filter instanceof QueryFilter) {
            throw new LogicException("Filter [$column] must resolve to a QueryFilter.");
        }

        return $filter;
    }

    protected function apply(Builder $query, string $column): void
    {
        $value = $this->value();

        if ($value !== null) {
            $this->filter->apply($query, $column, $value);
        }
    }
}
