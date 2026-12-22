<?php

declare(strict_types=1);

namespace Orchid\Filters\Types;

use Illuminate\Database\Eloquent\Builder;
use Orchid\Filters\ColumnFilter;

class Search extends ColumnFilter
{
    /** @param non-empty-list<string> $columns */
    public function __construct(private readonly array $columns)
    {
        parent::__construct('query');
    }

    protected function apply(Builder $query, string $column): void
    {
        $pattern = "%{$this->value()}%";

        $query->where(function (Builder $query) use ($pattern): void {
            foreach ($this->columns as $field) {
                $query->orWhereLike($field, $pattern);
            }
        });
    }
}
