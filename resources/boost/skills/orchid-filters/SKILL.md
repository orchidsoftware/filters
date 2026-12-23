---
name: orchid-filters
description: "Build and test Laravel endpoints that filter, sort or eager load Eloquent models from URL parameters using orchid/filters. Use for Filterable, filterOnly, relationship and JSON paths, custom QueryFilter or ColumnFilter classes, and debugging ignored query parameters."
---

# Orchid Filters

## Choose the scope

1. Check the URL that the client sends.
2. Check the model, its parent classes, and its relationships.
3. Add the `Orchid\Filters\Filterable` trait once.
4. Keep authorization, tenant, and visibility constraints on the existing Eloquent builder.
5. Apply one scope before `get()` or `paginate()`.

| Requirement | Scope | Effect |
| --- | --- | --- |
| Use the model defaults | `->filter()` | Each list comes from the nearest class that declares it. |
| Disable includes only | `->filter(includable: [])` | Model filters and sorts still apply. |
| Allow only price sorting | `->filterOnly(sortableBy: ['price'])` | All other lists are empty. |

A supplied list replaces the entire list. An empty list disables that feature.
If only one endpoint needs new rules, use `filterOnly()` on that endpoint.

Filtering reads data. Do not add or change `$fillable`, `$guarded`, or casts for filtering.
Keep existing response resources and pagination. Orchid Platform is optional.

## Configure the model

For example, find desks priced at least 50. Show the highest prices first. Load each product's category.

```http
GET /products?filter[name]=desk&filter[price][from]=50&sort=-price&include=category
```

```php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Orchid\Filters\Attributes\FilterableBy;
use Orchid\Filters\Attributes\Includable;
use Orchid\Filters\Attributes\SortableBy;
use Orchid\Filters\Filterable;
use Orchid\Filters\Types\Like;
use Orchid\Filters\Types\Range;

#[FilterableBy(['name' => Like::class, 'price' => Range::class])]
#[SortableBy(['price', 'name'])]
#[Includable(['category'])]
class Product extends Model
{
    use Filterable;

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
```

```php
return Product::query()
    ->where('is_published', true)
    ->filter()
    ->defaultSort('name')
    ->paginate();
```

Define allowed paths and handler classes in application code. Never build these lists from request input.
Unknown keys are ignored. If the endpoint must reject invalid input, validate it before building the query.

## Select a filter

Import the filter from `Orchid\Filters\Types`.
Map the exact key inside `filter[...]` to the class in `#[FilterableBy]` or the `filterableBy:` argument.

| Need | Class | Example |
| --- | --- | --- |
| Exact match | `Where` | `filter[status]=active` |
| Substring, with SQL wildcards | `Like` | `filter[name]=desk` |
| Any listed value | `WhereIn` | `filter[id]=2,5` or `filter[id][]=2&filter[id][]=5` |
| Inclusive numeric bounds | `Range` | `filter[price][from]=0&filter[price][to]=50` |
| Calendar day | `WhereDate` | `filter[created_at]=2026-01-15` |
| Inclusive calendar dates | `DateRange` | `filter[created_at][to]=2026-01-31` |

For either range, supply one or both bounds. A single scalar requests equality. Preserve zero.

## Sort results

- For descending order in a URL, use `?sort=-price`.
- For multiple columns, use `?sort[]=-price&sort[]=name`. A comma-separated string is one sort key.
- For a fallback order, call `defaultSort()` after the filter scope. It applies only if the query has no order.
- In PHP, pass the direction separately. For newest first, use `->defaultSort('created_at', 'desc')`. Never prefix a PHP column name with `-`.
- For a direct `BelongsTo` or `HasOne` sort, declare a path such as `category.name`.
- For a collection, nested path, or polymorphic relationship, register a custom sorter with `#[SortableBy(['rating' => HighestRating::class])]`.
- Implement `public function __invoke(Builder $query, string $property, string $direction): void`. Use the Eloquent builder. Apply the requested direction to one value per parent.
- To sort by the highest review score, use `$query->withMax('reviews', 'score')->orderBy('reviews_max_score', $direction)` inside the sorter.

## Query relationships and JSON

- For a related column, use `category.name`. For a JSON key, use `metadata->color`. JSON filtering needs no array cast.
- Allow only the operations the endpoint needs. A filter does not enable sorting or eager loading.
- For multiple includes, use `?include=category,category.parent`. Allow each requested path explicitly.
- For an authorized route-bound model, use `$product->loadIncludes()`. This preserves relationships already loaded.
- For a join, qualify ambiguous columns. Select the intended model columns explicitly. Preserve aliases, subqueries, and computed columns.

Column filters on one relationship path must match the same row.
For example, `variants.color` and `variants.size` must match one variant.
Adding `include=variants` loads all visible variants of each matching product.
Keep child visibility constraints on the relationship or its query.

## Add a custom query filter

For a top-level key or a condition across columns, extend `Orchid\Filters\QueryFilter`.
For `?in_stock=1`, import `App\Filters\InStock` and call `->filter([InStock::class])`.

```php
namespace App\Filters;

use Illuminate\Database\Eloquent\Builder;
use Orchid\Filters\QueryFilter;

class InStock extends QueryFilter
{
    public function shouldApply(): bool
    {
        return $this->request->boolean('in_stock');
    }

    public function run(Builder $builder): Builder
    {
        return $builder->where('stock', '>', 0);
    }
}
```

- Pass filter classes in an array. A bare class string represents an iterable group.
- Let Laravel resolve the class. The base constructor takes no arguments. Never pass `request()` to it.
- Read `$this->request` inside the filter. Do not pass request values through its constructor.
- To check a value, override `shouldApply()`.
- To check key presence, override `parameters(): array` instead. Any listed key activates the filter, even with value `0`. An empty list always activates it.

## Configure a column filter

For a custom `ColumnFilter` with constructor options, use a named entry such as
`'query' => new Search(['name', 'code'])` in `#[FilterableBy]` or `filterableBy:`.
In this example, the application defines `Search`. Its constructor stores only the columns.
Read `$this->value()` inside `apply()` after Orchid binds the key and request to a copy.
Do not pass an instance without a column to the positional `filter([...])` list.

## Add a reusable column operator

For a condition on one column, extend `Orchid\Filters\ColumnFilter`.
For a minimum stock level, map `'stock' => AtLeast::class` in `#[FilterableBy]`. Use `?filter[stock]=5`.

```php
namespace App\Filters;

use Illuminate\Database\Eloquent\Builder;
use Orchid\Filters\ColumnFilter;

class AtLeast extends ColumnFilter
{
    protected function apply(Builder $query, string $column): void
    {
        $query->where($column, '>=', $this->value());
    }
}
```

- Use the supplied `$column` in `apply()`. The package resolves relationship paths before this call.
- To read a different key, override `protected function input(): mixed`.
- To normalize input, override `public function value(): mixed`. Keep this method public.
- Return `null` from `value()` to skip the condition. Keep zero valid when appropriate.
- Leave `run()` to the base class.

## Verify the endpoint

Test the requested URL, an empty request, and a disallowed field.
Check that required constraints still apply in all three cases.
Compare SQL and bindings for query changes.
For relationship filters, test a product with red small and blue medium variants against one with a red medium variant.
Only the second product should match red and medium together.
