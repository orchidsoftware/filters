<?php

declare(strict_types=1);

namespace Orchid\Filters;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

abstract class ColumnFilter extends InputFilter
{
    public function __construct(protected string $column)
    {
        parent::__construct();
    }

    /** @internal */
    public function forKey(string $key): static
    {
        $filter = clone $this;
        $filter->column = $key;

        return $filter;
    }

    protected function key(): string
    {
        return $this->column;
    }

    /** @internal */
    public function applyTo(Builder $query, ?ColumnPath $path = null): void
    {
        if ($path !== null) {
            $this->applyRelated($query, $path->column);

            return;
        }

        $this->apply($query, ColumnPath::normalizeJsonPath($this->column));
    }

    /**
     * @internal
     *
     * @param Builder<covariant Model> $query
     */
    public function applyRelated(Builder $query, string $column): void
    {
        $this->apply($query, ColumnPath::qualify($query->getModel(), $column));
    }

    /** @param Builder<covariant Model> $query */
    abstract protected function apply(Builder $query, string $column): void;

    protected static function dateValue(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return is_scalar($value) ? (string) $value : null;
    }
}
