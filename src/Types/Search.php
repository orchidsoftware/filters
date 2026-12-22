<?php

declare(strict_types=1);

namespace Orchid\Filters\Types;

use Illuminate\Database\Eloquent\Builder;
use Orchid\Filters\ColumnPath;
use Orchid\Filters\InputFilter;

class Search extends InputFilter
{
    private string $key;

    /** @param non-empty-list<string> $columns */
    public function __construct(private readonly array $columns)
    {
        parent::__construct();
    }

    /** @internal */
    public function forKey(string $key): static
    {
        $filter = clone $this;
        $filter->key = $key;

        return $filter;
    }

    protected function key(): string
    {
        return $this->key ?? 'query';
    }

    /** @internal */
    public function applyTo(Builder $query, ?ColumnPath $path = null): void
    {
        $pattern = "%{$this->value()}%";

        $query->where(function (Builder $query) use ($pattern, $path): void {
            foreach ($this->columns as $field) {
                $column = ColumnPath::normalizeJsonPath($field);

                if ($path !== null) {
                    $column = ColumnPath::qualify($query->getModel(), $column);
                }

                $query->orWhereLike($column, $pattern);
            }
        });
    }
}
