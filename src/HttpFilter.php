<?php

declare(strict_types=1);

namespace Orchid\Filters;

use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LogicException;
use Orchid\Filters\Attributes\FilterableBy;
use Orchid\Filters\Attributes\Includable;
use Orchid\Filters\Attributes\SortableBy;
use ReflectionClass;
use Symfony\Component\HttpKernel\Exception\HttpException;

class HttpFilter
{
    /**
     * A column followed by optional JSON keys and numeric indexes, e.g. metadata->scores[0].
     */
    private const string VALID_COLUMN_NAME_REGEX = '/\A[a-z_][\w-]*(?:->(?:[\w-]+|\[\d+\])(?:\[\d+\])*)*\z/i';

    /**
     * The request used by both the table helpers and the Eloquent filters.
     */
    protected Request $request;

    /** @var array<class-string, array<array-key, string>> */
    private array $overrides = [];

    public function __construct(?Request $request = null)
    {
        $this->request = $request ?? request();
    }

    public function request(): Request
    {
        return $this->request;
    }

    /**
     * Read the requested order when applying the query or rendering a table header.
     *
     * @return array<array-key, 'asc'|'desc'>
     */
    private function requestedSorts(): array
    {
        $sorts = [];

        // Reassigning a key preserves its first position and uses its last direction.
        foreach ($this->request->collect('sort') as $sort) {
            if (! is_string($sort)) {
                continue;
            }

            $sorts[ltrim($sort, '-')] = str_starts_with($sort, '-') ? 'desc' : 'asc';
        }

        return $sorts;
    }

    /**
     * Override only the lists supplied for this query, including empty lists.
     *
     * @param array<string, class-string<QueryFilter>>|null $filterableBy
     * @param array<int|string, string>|null                $sortableBy
     * @param list<string>|null                             $includable
     */
    public function withOptions(
        ?array $filterableBy = null,
        ?array $sortableBy = null,
        ?array $includable = null,
    ): static {
        if ($filterableBy === null && $sortableBy === null && $includable === null) {
            return $this;
        }

        $filter = clone $this;
        $filter->overrides = Arr::whereNotNull([
            FilterableBy::class => $filterableBy,
            SortableBy::class   => $sortableBy,
            Includable::class   => $includable,
        ]) + $this->overrides;

        return $filter;
    }

    /**
     * @template TModel of Model
     *
     * @param Builder<TModel> $builder
     *
     * @throws BindingResolutionException
     *
     * @return Builder<TModel>
     */
    public function build(Builder $builder): Builder
    {
        $this->addFiltersToQuery($builder);
        $this->addSortsToQuery($builder);

        $includes = $this->includes($builder->getModel());

        if ($includes !== []) {
            // Eloquent adds parent paths for nested includes. Keep their existing constraints.
            $existing = $builder->getEagerLoads();
            $builder->with($includes);
            $builder->setEagerLoads($existing + $builder->getEagerLoads());
        }

        return $builder;
    }

    /**
     * @return list<string>
     */
    public function includes(Model $model): array
    {
        $include = $this->request->input('include');

        if (! is_string($include) || $include === '') {
            return [];
        }

        $allowed = $this->allowedValues($model, Includable::class);

        $requested = Str::of($include)->explode(',')
            ->map(static fn (string $path) => trim($path));

        return array_values($allowed->intersect($requested)->all());
    }

    /**
     * Use the nearest declaration, including an explicitly empty list.
     *
     * @param class-string<FilterableBy|SortableBy|Includable> $attribute
     *
     * @return Collection<array-key, string>
     */
    private function allowedValues(Model $model, string $attribute): Collection
    {
        if (isset($this->overrides[$attribute])) {
            return collect($this->overrides[$attribute]);
        }

        $class = new ReflectionClass($model);

        while ($class !== false) {
            $attributes = $class->getAttributes($attribute);

            if ($attributes !== []) {
                $instance = $attributes[0]->newInstance();

                return collect($instance instanceof Includable ? $instance->relations : $instance->columns);
            }

            $class = $class->getParentClass();
        }

        return new Collection;
    }

    /** @throws HttpException */
    public static function sanitize(string $column): string
    {
        abort_unless(Str::isMatch(self::VALID_COLUMN_NAME_REGEX, $column), Response::HTTP_BAD_REQUEST);

        return $column;
    }

    /** @param Builder<covariant Model> $builder */
    private function addFiltersToQuery(Builder $builder): void
    {
        $allowedFilters = $this->allowedValues($builder->getModel(), FilterableBy::class);

        if ($allowedFilters->isEmpty()) {
            return;
        }

        $filters = $allowedFilters->map(
            static fn ($filter, string $column) => app()->make($filter, ['column' => $column]),
        );

        // @phpstan-ignore method.notFound (The scope is supplied by Filterable.)
        $builder->filterOnly($filters, $this->request);
    }

    /**
     * @template TModel of Model
     *
     * @param Builder<TModel> $builder
     */
    private function addSortsToQuery(Builder $builder): void
    {
        $sorts = $this->requestedSorts();

        if ($sorts === []) {
            return;
        }

        $allowed = $this->allowedValues($builder->getModel(), SortableBy::class);

        if ($allowed->isEmpty()) {
            return;
        }

        [$customSorts, $columns] = $allowed->partition(
            static fn (string $sort, int|string $key): bool => is_string($key),
        );

        $columns = $columns->mapWithKeys(
            static fn (string $property): array => [$property => ColumnPath::normalizeJsonPath($property)],
        );

        foreach ($sorts as $property => $direction) {
            $property = (string) $property;
            $customSort = $customSorts->get($property);

            if ($customSort !== null) {
                $this->applyCustomSort($builder, $customSort, $property, $direction);

                continue;
            }

            $this->applyColumnSort($builder, $columns, $property, $direction);
        }
    }

    /**
     * @param Builder<covariant Model> $builder
     * @param 'asc'|'desc'             $direction
     */
    private function applyCustomSort(
        Builder $builder,
        string $customSort,
        string $property,
        string $direction,
    ): void {
        $handler = resolve($customSort);

        if (! is_callable($handler)) {
            throw new LogicException("Custom sort [$customSort] must be callable.");
        }

        $handler($builder, $property, $direction);
    }

    /**
     * @template TModel of Model
     *
     * @param Builder<TModel>               $query
     * @param Collection<array-key, string> $columns
     * @param 'asc'|'desc'                  $direction
     */
    private function applyColumnSort(
        Builder $query,
        Collection $columns,
        string $property,
        string $direction,
    ): void {
        $column = $columns->get($property);

        if ($column === null) {
            // Older URLs used dots for JSON paths. Never interpret them as undeclared relations.
            $column = ColumnPath::normalizeJsonPath(str_replace('.', '->', $property));

            if (! $columns->containsStrict($column)) {
                return;
            }

            $query->orderBy(static::sanitize($column), $direction);

            return;
        }

        $path = ColumnPath::parseRelation($property);

        if ($path !== null) {
            $this->applyRelationSort($query, $path, $direction);

            return;
        }

        // Exact matches come from the model. Honor custom sanitizers for standard column names.
        if (static::class !== self::class && Str::isMatch(self::VALID_COLUMN_NAME_REGEX, $column)) {
            $column = static::sanitize($column);
        }

        $query->orderBy($column, $direction);
    }

    /**
     * @template TModel of Model
     *
     * @param Builder<TModel> $query
     * @param 'asc'|'desc'    $direction
     */
    private function applyRelationSort(Builder $query, ColumnPath $path, string $direction): void
    {
        $name = $path->relation;
        $relation = $query->getModel()->isRelation($name) ? $query->getRelation($name) : null;

        if (
            $relation instanceof MorphTo
            || ! ($relation instanceof HasOne || $relation instanceof BelongsTo)
        ) {
            $property = $name.'.'.$path->column;

            throw new LogicException(
                "Sort [$property] requires a HasOne or BelongsTo relationship or a custom sorter."
            );
        }

        $related = $relation->getRelationExistenceQuery($relation->getRelated()->newQuery(), $query)
            ->mergeConstraintsFrom($relation->getQuery());

        $this->copyRelationOrder($related, $relation->getBaseQuery());
        $column = $related->qualifyColumn($path->column);

        $query->orderBy($related->select($column)->limit(1), $direction);
    }

    /**
     * Like mergeConstraintsFrom, qualify columns against the alias Laravel assigns to self-relations.
     *
     * @param Builder<covariant Model> $related
     */
    private function copyRelationOrder(Builder $related, QueryBuilder $source): void
    {
        if (empty($source->orders)) {
            return;
        }

        $from = $source->from;
        $to = $related->getModel()->getTable();
        $qualify = is_string($from) && $from !== $to;

        foreach ($source->orders as $order) {
            if (is_array($order) && is_string($order['column'] ?? null) && $qualify) {
                $order['column'] = Str::replaceStart($from.'.', $to.'.', $order['column']);
            }

            $related->getQuery()->orders[] = $order;
        }

        $related->getQuery()->addBinding($source->getRawBindings()['order'], 'order');
    }

    /**
     * Check the named sort. Without a property, check whether the sort list is empty.
     */
    public function isSort(?string $property = null): bool
    {
        $sorts = $this->requestedSorts();

        return $property === null ? $sorts === [] : isset($sorts[$property]);
    }

    /**
     * Toggle the sort key. Start with ascending order.
     */
    public function revertSort(string $property): string
    {
        return $this->getSort($property) === 'asc'
            ? '-'.$property
            : $property;
    }

    /**
     * Return asc for an explicit ascending sort key and desc otherwise.
     */
    public function getSort(string $property): string
    {
        return $this->requestedSorts()[$property] ?? 'desc';
    }

    /**
     * Read a filter value by key, with dot notation for nested values.
     *
     * @return mixed
     */
    public function getFilter(string $property)
    {
        return Arr::get($this->request->array('filter'), $property);
    }
}
