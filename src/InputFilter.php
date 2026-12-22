<?php

declare(strict_types=1);

namespace Orchid\Filters;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Stringable;

abstract class InputFilter extends QueryFilter
{
    /** @internal */
    abstract public function forKey(string $key): static;

    abstract protected function key(): string;

    protected function input(): mixed
    {
        return Arr::get($this->request->array('filter'), $this->key());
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
        $path = ColumnPath::parseRelation($this->key(), $model->getTable());

        return $path && $model->isRelation(Str::before($path->relation, '.')) ? $path : null;
    }

    /**
     * @internal
     *
     * @param Builder<covariant Model> $query
     */
    public function applyRelated(Builder $query, string $column): void
    {
        $this->applyTo($query);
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
            $this->applyTo($builder);

            return $builder;
        }

        return $builder->whereHas(
            $path->relation,
            fn (Builder $related) => $this->applyRelated($related, $path->column),
        );
    }

    /** @param Builder<covariant Model> $query */
    abstract protected function applyTo(Builder $query): void;
}
