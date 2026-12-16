<?php

declare(strict_types=1);

namespace Orchid\Filters;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Traversable;

/**
 * @phpstan-type FilterItem QueryFilter|class-string<QueryFilter>
 * @phpstan-type FilterSet iterable<FilterItem>|class-string<Traversable<array-key, FilterItem>>
 */
trait Filterable
{
    /**
     * @param Builder<static>                               $builder
     * @param FilterSet|null                                $filters
     * @param array<string, class-string<QueryFilter>>|null $filterableBy
     * @param array<int|string, string>|null                $sortableBy
     * @param list<string>|null                             $includable
     *
     * @return Builder<static>
     */
    #[Scope]
    protected function filter(
        Builder $builder,
        iterable|string|null $filters = null,
        ?HttpFilter $httpFilter = null,
        ?array $filterableBy = null,
        ?array $sortableBy = null,
        ?array $includable = null,
    ): Builder {
        $http = ($httpFilter ?? new HttpFilter)->withOptions($filterableBy, $sortableBy, $includable);

        $query = $http->build($builder);

        return $filters === null
            ? $query
            : $this->filterOnly($query, $filters, $http->request());
    }

    /**
     * Apply only the supplied filters, sorts and includes.
     *
     * @param Builder<static>                          $query
     * @param FilterSet                                $filters
     * @param array<string, class-string<QueryFilter>> $filterableBy
     * @param array<int|string, string>                $sortableBy
     * @param list<string>                             $includable
     *
     * @return Builder<static>
     */
    #[Scope]
    protected function filterOnly(
        Builder $query,
        iterable|string $filters = [],
        ?Request $request = null,
        array $filterableBy = [],
        array $sortableBy = [],
        array $includable = [],
    ): Builder {
        $builder = $filterableBy || $sortableBy || $includable
            ? (new HttpFilter($request))
                ->withOptions($filterableBy, $sortableBy, $includable)
                ->build($query)
            : $query;

        foreach ($this->resolveFilters($filters) as $filter) {
            $filter = is_string($filter) ? app()->get($filter) : $filter;

            // A caller may reuse the same filter instance with a different request.
            $original = $filter->request;
            $filter->request = $request ?? $original;

            try {
                $builder = $filter->filter($builder);
            } finally {
                $filter->request = $original;
            }
        }

        return $builder;
    }

    /**
     * Load requested relationships that are missing from this model.
     *
     * @param list<string>|null $includable
     */
    public function loadIncludes(?array $includable = null): static
    {
        $filter = (new HttpFilter)->withOptions(includable: $includable);

        return $this->loadMissing($filter->includes($this));
    }

    /**
     * @param FilterSet $filters
     *
     * @return iterable<FilterItem>
     */
    private function resolveFilters(iterable|string $filters): iterable
    {
        return is_string($filters) ? app()->get($filters) : $filters;
    }

    /**
     * @param Builder<static> $builder
     * @param 'asc'|'desc'    $direction
     *
     * @return Builder<static>
     */
    #[Scope]
    protected function defaultSort(Builder $builder, string $column, string $direction = 'asc')
    {
        if (empty($builder->getQuery()->orders)) {
            $builder->orderBy($column, $direction);
        }

        return $builder;
    }
}
