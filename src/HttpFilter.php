<?php

declare(strict_types=1);

namespace Orchid\Filters;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Reflector;
use Illuminate\Support\Str;
use LogicException;
use Orchid\Filters\Attributes\FilterableBy;
use Orchid\Filters\Attributes\Includable;
use Orchid\Filters\Attributes\SortableBy;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** @phpstan-type FilterItem QueryFilter|class-string<QueryFilter> */
class HttpFilter
{
    /**
     * A column followed by optional JSON keys and numeric indexes, e.g. metadata->scores[0].
     */
    private const COLUMN_REGEX = '/\A[a-z_][\w-]*(?:->(?:[\w-]+|\[\d+\])(?:\[\d+\])*)*\z/i';

    /** @var array<string, class-string<QueryFilter>|ColumnFilter>|null */
    private ?array $filterableBy = null;

    /** @var array<array-key, string>|null */
    private ?array $sortableBy = null;

    /** @var list<string>|null */
    private ?array $includable = null;

    protected Request $request;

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
        foreach ($this->request()->collect('sort') as $sort) {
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
     * @param array<string, class-string<QueryFilter>|ColumnFilter>|null $filterableBy
     * @param array<int|string, string>|null                             $sortableBy
     * @param list<string>|null                                          $includable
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
        $filter->filterableBy = $filterableBy ?? $this->filterableBy;
        $filter->sortableBy = $sortableBy ?? $this->sortableBy;
        $filter->includable = $includable ?? $this->includable;

        return $filter;
    }

    /**
     * @template TModel of Model
     *
     * @param Builder<TModel>                 $builder
     * @param iterable<array-key, FilterItem> $filters
     *
     * @return Builder<TModel>
     */
    public function build(Builder $builder, iterable $filters = []): Builder
    {
        return $this->buildWithRequest($builder, $filters, $this->request());
    }

    /**
     * @internal A null request preserves the request of each filter passed to filterOnly().
     *
     * @template TModel of Model
     *
     * @param Builder<TModel>                 $builder
     * @param iterable<array-key, FilterItem> $filters
     *
     * @return Builder<TModel>
     */
    public function buildWithRequest(Builder $builder, iterable $filters, ?Request $request): Builder
    {
        $query = $this->applyFilters($builder, $filters, $request);
        $this->addSortsToQuery($query);

        $includes = $this->includes($query->getModel());

        if ($includes !== []) {
            // Eloquent adds parent paths for nested includes. Keep their existing constraints.
            $existing = $query->getEagerLoads();
            $query->with($includes);
            $query->setEagerLoads($existing + $query->getEagerLoads());
        }

        return $query;
    }

    /**
     * @return list<string>
     */
    public function includes(Model $model): array
    {
        $include = $this->request()->input('include');

        if (! is_string($include) || $include === '') {
            return [];
        }

        $allowed = $this->includable
            ?? Reflector::getClassAttribute($model, Includable::class, ascend: true)->relations
            ?? [];

        $requested = Str::of($include)->explode(',')
            ->map(static fn (string $path) => trim($path));

        return array_values(array_intersect($allowed, $requested->all()));
    }

    /** @throws HttpException */
    public static function sanitize(string $column): string
    {
        abort_unless(Str::isMatch(self::COLUMN_REGEX, $column), 400);

        return $column;
    }

    /**
     * @param iterable<array-key, FilterItem> $filters
     *
     * @return iterable<QueryFilter>
     */
    private function filters(Model $model, iterable $filters, ?Request $request): iterable
    {
        $allowed = $this->filterableBy
            ?? Reflector::getClassAttribute($model, FilterableBy::class, ascend: true)->columns
            ?? [];

        foreach ($allowed as $column => $definition) {
            if ($definition instanceof ColumnFilter) {
                yield ColumnFilter::bind($definition, $request, $column);

                continue;
            }

            $filter = resolve($definition, ['column' => $column]);

            if (! $filter instanceof QueryFilter) {
                throw new LogicException("Filter [$column] must resolve to a QueryFilter.");
            }

            yield $filter->forRequest($request);
        }

        foreach ($filters as $filter) {
            $instance = is_string($filter) ? app()->get($filter) : $filter;

            yield $instance instanceof ColumnFilter
                ? ColumnFilter::bind($instance, $request)
                : $instance->forRequest($request);
        }
    }

    /**
     * @template TModel of Model
     *
     * @param Builder<TModel>                 $builder
     * @param iterable<array-key, FilterItem> $filters
     *
     * @return Builder<TModel>
     */
    private function applyFilters(Builder $builder, iterable $filters, ?Request $request): Builder
    {
        $query = $builder;
        $relations = [];

        foreach ($this->filters($builder->getModel(), $filters, $request) as $filter) {
            $path = $filter instanceof ColumnFilter ? $filter->relationPath($query->getModel()) : null;

            if ($path === null) {
                $query = $filter->filter($query);

                continue;
            }

            if ($filter->shouldApply()) {
                $relations[$path->relation][] = [$filter, $path->column];
            }
        }

        foreach ($relations as $relation => $conditions) {
            $query->whereHas($relation, function (Builder $related) use ($conditions): void {
                foreach ($conditions as [$filter, $column]) {
                    $filter->applyRelated($related, $column);
                }
            });
        }

        return $query;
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

        $allowed = $this->sortableBy
            ?? Reflector::getClassAttribute($builder->getModel(), SortableBy::class, ascend: true)->columns
            ?? [];

        [$customSorts, $columns] = collect($allowed)->partition(
            static fn (string $sort, int|string $key): bool => is_string($key),
        );

        $columns = $columns->flip();

        foreach ($sorts as $property => $direction) {
            $property = (string) $property;
            $customSort = $customSorts->get($property);

            if ($customSort !== null) {
                $this->applyCustomSort($builder, $customSort, $property, $direction);
            } elseif ($columns->has($property)) {
                $this->applyColumnSort($builder, $property, $direction);
            }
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
     * @param Builder<TModel> $query
     * @param 'asc'|'desc'    $direction
     */
    private function applyColumnSort(
        Builder $query,
        string $property,
        string $direction,
    ): void {
        $path = ColumnPath::parseRelation($property, $query->getModel()->getTable());

        if ($path !== null) {
            RelationSort::apply($query, $path, $direction);

            return;
        }

        $column = ColumnPath::normalizeJsonPath($property);

        // Exact matches come from the model. Honor custom sanitizers for standard column names.
        if (static::class !== self::class && Str::isMatch(self::COLUMN_REGEX, $column)) {
            $column = static::sanitize($column);
        }

        $query->orderBy($column, $direction);
    }

    public function isSortedBy(string $property): bool
    {
        return $this->sortDirection($property) !== null;
    }

    /** @return 'asc'|'desc'|null */
    public function sortDirection(string $property): ?string
    {
        return $this->requestedSorts()[$property] ?? null;
    }

    /**
     * Read a filter value by key, with dot notation for nested values.
     */
    public function filterValue(string $property): mixed
    {
        return Arr::get($this->request()->array('filter'), $property);
    }
}
