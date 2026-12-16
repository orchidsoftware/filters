<?php

declare(strict_types=1);

namespace Orchid\Filters;

use Closure;
use DateTimeInterface;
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

    /** @return list<string> */
    public function parameters(): array
    {
        return ['filter.'.$this->column];
    }

    public function getHttpValue(): mixed
    {
        return Arr::get($this->request->array('filter'), $this->column);
    }

    public function isApply(): bool
    {
        if ($this->parameters() === ['filter.'.$this->column]) {
            return $this->getHttpValue() !== null;
        }

        return parent::isApply();
    }

    protected static function dateValue(mixed $value): string|DateTimeInterface
    {
        if ($value instanceof DateTimeInterface) {
            return $value;
        }

        abort_unless(is_scalar($value), 400, 'Expected a date.');

        return (string) $value;
    }

    /**
     * @template TModel of Model
     *
     * @param Builder<TModel>     $builder
     * @param 'where'|'whereDate' $method
     *
     * @return Builder<TModel>
     */
    protected function applyRange(Builder $builder, string $from, string $to, string $method): Builder
    {
        $value = $this->getHttpValue();
        abort_unless(is_array($value), 400, 'Expected a range.');

        $bounds = collect([
            '>=' => $value[$from] ?? null,
            '<=' => $value[$to] ?? null,
        ]);

        abort_if($bounds->contains(fn ($bound) => is_array($bound)), 400, 'Expected one value per bound.');

        $bounds = $bounds->filter(filled(...));

        // An empty whereHas would exclude models without a related row.
        if ($bounds->isEmpty()) {
            return $builder;
        }

        return $this->applyToColumn(
            $builder,
            static function (Builder $query, string $column) use ($bounds, $method): void {
                foreach ($bounds as $operator => $bound) {
                    if ($method === 'whereDate') {
                        $query->whereDate($column, $operator, self::dateValue($bound));

                        continue;
                    }

                    $query->where($column, $operator, $bound);
                }
            },
        );
    }

    /**
     * @template TModel of Model
     *
     * @param Builder<TModel>                                  $builder
     * @param Closure(Builder<covariant Model>, string): mixed $filter
     *
     * @return Builder<TModel>
     */
    protected function applyToColumn(Builder $builder, Closure $filter): Builder
    {
        $path = ColumnPath::parseRelation($this->column);

        // A qualified SQL column may also contain a dot.
        if ($path === null || ! $builder->getModel()->isRelation(Str::before($path->relation, '.'))) {
            $filter($builder, ColumnPath::normalizeJsonPath($this->column));

            return $builder;
        }

        return $builder->whereHas(
            $path->relation,
            fn (Builder $related) => $filter($related, $related->qualifyColumn($path->column)),
        );
    }
}
