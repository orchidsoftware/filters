<?php

declare(strict_types=1);

namespace Orchid\Filters;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Stringable;

abstract class ColumnFilter extends QueryFilter
{
    public function __construct(protected string $column)
    {
        parent::__construct();
    }

    /** @internal */
    public function forColumn(string $column): static
    {
        $filter = clone $this;
        $filter->column = $column;

        return $filter;
    }

    protected function input(): mixed
    {
        return Arr::get($this->request->array('filter'), $this->column);
    }

    /** @return scalar|Stringable|Collection<array-key, mixed>|null */
    public function value(): mixed
    {
        $value = $this->input();

        return is_scalar($value) || ($value instanceof Stringable && ! is_iterable($value)) ? $value : null;
    }

    public function shouldApply(): bool
    {
        return parent::shouldApply() && $this->value() !== null;
    }

    /** @internal */
    public function relationPath(Model $model): ?ColumnPath
    {
        $path = ColumnPath::parseRelation($this->column, $model->getTable());

        return $path && $model->isRelation(Str::before($path->relation, '.')) ? $path : null;
    }

    /**
     * @internal
     *
     * @param Builder<covariant Model> $query
     */
    public function applyRelated(Builder $query, string $column): void
    {
        $this->apply($query, $query->qualifyColumn($column));
    }

    /**
     * @template TModel of Model
     *
     * @param Builder<TModel> $builder
     *
     * @return Builder<TModel>
     */
    final public function run(Builder $builder): Builder
    {
        $path = $this->relationPath($builder->getModel());

        if ($path === null) {
            $this->apply($builder, ColumnPath::normalizeJsonPath($this->column));

            return $builder;
        }

        return $builder->whereHas(
            $path->relation,
            fn (Builder $related) => $this->applyRelated($related, $path->column),
        );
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
