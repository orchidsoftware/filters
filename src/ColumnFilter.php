<?php

declare(strict_types=1);

namespace Orchid\Filters;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

abstract class ColumnFilter extends QueryFilter
{
    public function __construct(protected string $column)
    {
        parent::__construct();
    }

    public function getHttpValue(): mixed
    {
        return Arr::get($this->request->array('filter'), $this->column);
    }

    public function shouldApply(): bool
    {
        return parent::shouldApply() && $this->getHttpValue() !== null;
    }

    /**
     * @template TModel of Model
     *
     * @param Builder<TModel> $builder
     *
     * @return Builder<TModel>
     */
    public function run(Builder $builder): Builder
    {
        $path = ColumnPath::parseRelation($this->column);

        // A qualified SQL column may also contain a dot.
        if ($path === null || ! $builder->getModel()->isRelation(Str::before($path->relation, '.'))) {
            $this->apply($builder, ColumnPath::normalizeJsonPath($this->column));

            return $builder;
        }

        return $builder->whereHas(
            $path->relation,
            fn (Builder $related) => $this->apply($related, $related->qualifyColumn($path->column)),
        );
    }

    /** @param Builder<covariant Model> $query */
    abstract protected function apply(Builder $query, string $column): void;
}
