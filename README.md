# Orchid Filters

[![Tests](https://github.com/orchidsoftware/filters/actions/workflows/tests.yml/badge.svg)](https://github.com/orchidsoftware/filters/actions/workflows/tests.yml)
[![Quality](https://github.com/orchidsoftware/filters/actions/workflows/quality.yml/badge.svg)](https://github.com/orchidsoftware/filters/actions/workflows/quality.yml)
[![Coverage](https://raw.githubusercontent.com/orchidsoftware/filters/main/.github/badges/coverage.svg)](https://github.com/orchidsoftware/filters/actions/workflows/coverage.yml)

Let clients filter, sort and include relationships in Eloquent queries. You decide which fields and relationships are
available.

```http
GET /products?filter[status]=active&sort=-price&include=category
```

```php
return Product::filter()->paginate()->withQueryString();
```

This returns active products with their categories, most expensive first. Orchid Filters works in Laravel applications
without the Orchid admin panel.

## Installation

Requires PHP 8.3 or later and Laravel 12.77+ or 13.47+.

To try the development branch before the first release, add the Git repository to your application and install
`dev-main`.

```sh
composer config repositories.orchid-filters vcs https://github.com/orchidsoftware/filters
composer require orchid/filters:dev-main
```

If your version of Orchid Platform already ships the `Orchid\Filters` namespace, use its built-in filters until
Platform switches to the standalone package.

## Getting started

Add the `Filterable` trait to your model. Each attribute defines a separate list of allowed request parameters.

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
use Orchid\Filters\Types\Where;

#[FilterableBy([
    'name' => Like::class,
    'status' => Where::class,
    'price' => Range::class,
])]
#[SortableBy(['name', 'price'])]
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

Call `filter()` before you fetch the results. Use `defaultSort()` to set the order when the query has none. Laravel's
`withQueryString()` keeps the current parameters in pagination links.

```php
public function index()
{
    return Product::filter()
        ->defaultSort('name')
        ->paginate()
        ->withQueryString();
}
```

| Request | Result |
| --- | --- |
| `?filter[name]=desk` | Names containing “desk” |
| `?filter[price][from]=50` | Prices of 50 or more |
| `?sort=price` | Lowest prices first |
| `?sort[]=-price&sort[]=name` | Highest prices first, then names in ascending order |
| `?include=category` | Eager load the category for each product |

Undeclared paths are ignored. Each list is inherited independently from the nearest parent that declares it. An empty
attribute such as `#[Includable([])]` disables the inherited list.

## Column filters

Import the following classes from `Orchid\Filters\Types`. Map each column to a filter in `#[FilterableBy]`.

| Filter | Example | Matches |
| --- | --- | --- |
| `Where` | `filter[status]=active` | Exact value |
| `Like` | `filter[name]=desk` | Substring using Laravel's `whereLike` |
| `WhereIn` | `filter[id]=2,5` | Any listed value, also accepts `filter[id][]=2&filter[id][]=5` |
| `Range` | `filter[price][from]=10&filter[price][to]=50` | Values from 10 through 50 |
| `WhereDate` | `filter[created_at]=2026-01-15` | Calendar date |
| `DateRange` | `filter[created_at][to]=2026-01-31` | Dates up to and including January 31 |

### Filtering by a range

Use `from` and `to` for both numbers and dates. Each bound is inclusive. You may omit either one.

```http
GET /products?filter[price][from]=10
GET /products?filter[price][to]=50
GET /products?filter[price][from]=10&filter[price][to]=50
```

Zero is a valid bound. If both bounds are missing or blank, Orchid skips the filter.

### Validating filter input

Orchid skips a filter when the input has the wrong shape. For example, `?filter[name][]=desk` passes a list
to `Like`, which expects a single value. Other filters still apply.

Use a flat list for `WhereIn`. If either range bound is a list, Orchid skips the entire range.

To reject invalid requests or enforce rules such as a minimum price, validate the input before calling `filter()`.

```php
$request->validate([
    'filter.name' => ['string'],
    'filter.price.from' => ['numeric', 'min:0'],
]);

return Product::filter()->paginate();
```

Keep authorization constraints on the query itself. Request filters are optional.

### Related columns and JSON

Use a dot for relationships and `->` for JSON keys. For example, to search by category name and sort by a JSON value,
you can configure a single query.

```php
use App\Models\Product;
use Orchid\Filters\Types\Like;

Product::filterOnly(
    filterableBy: ['category.name' => Like::class],
    sortableBy: ['metadata->weight'],
)->get();
```

```http
GET /products?filter[category.name]=Office&sort=-metadata->weight
```

List each sortable JSON path explicitly. Allowing `metadata` only permits sorting by the column itself. To keep
accepting `?sort=metadata.weight`, add `metadata->weight` to `#[SortableBy]`. For array indexes, `metadata->scores->0`
also accepts `?sort=metadata.scores[0]`.

Filtering on a relationship restricts which products match. To return the related records as well, allow the
relationship and request it with `include`.

## Including relationships

If Laravel has already resolved a product through route model binding, call `loadIncludes()` on that instance.

```php
public function show(Product $product)
{
    return $product->loadIncludes();
}
```

For `GET /products/1?include=category`, Orchid uses Eloquent's `loadMissing()`. The product isn't queried again. If
its category is already loaded, no additional query is needed.

Separate paths with commas. To accept `include=category,category.parent`, declare both paths in
`#[Includable(['category', 'category.parent'])]`. Allowing `category` alone does not allow `category.parent`.

## Configuring a single query

Use `filter()` to replace individual lists and inherit the others. Pass `[]` to disable a list.

```php
Product::filter(includable: [])->get();
```

Use `filterOnly()` to start with empty lists. This query accepts sorting by price and ignores URL filters and includes.

```php
Product::filterOnly(sortableBy: ['price'])->get();
```

You can also override the list on a single model with `$product->loadIncludes(['category'])`.

Keep these lists in application code. Apply authorization and tenant restrictions independently of any client-supplied
parameters.

## Custom filters

Extend `QueryFilter` to reuse a query condition. The following filter runs when the request contains `min_stock`.

```php
namespace App\Filters;

use Illuminate\Database\Eloquent\Builder;
use Orchid\Filters\QueryFilter;

class MinimumStock extends QueryFilter
{
    public function parameters(): array
    {
        return ['min_stock'];
    }

    public function run(Builder $builder): Builder
    {
        return $builder->where('stock', '>=', $this->request->integer('min_stock'));
    }
}
```

Pass a list of filter classes or instances to either method.

```php
use App\Filters\MinimumStock;
use App\Models\Product;

Product::filter([MinimumStock::class])->get();
Product::filterOnly([MinimumStock::class])->get();
```

For `?min_stock=5&filter[status]=active`, the first query returns active products with at least five units in stock.
The second applies only the stock condition.

Omit `parameters()` to run a query filter on every request. If you list several keys, any one of them activates the
filter. Use `*` to match nested input, such as `addresses.*.city`.

To check a value instead of its presence, override `shouldApply()`. For example, return
`$this->request->boolean('in_stock')` to skip `?in_stock=0`.

### Custom column filters

To reuse a condition across columns, extend `ColumnFilter` and implement `apply()`. Orchid resolves relationships and
JSON paths before passing the column to your method.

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

With `#[FilterableBy(['stock' => AtLeast::class])]`, the request `?filter[stock]=5` selects products with at least
five units in stock. By default, column filters accept a single scalar or stringable value. An array skips the
filter. Zero and `false` are valid.

Override `input()` to read from a different request key. For example, to accept `?statuses=draft,published`
for the `status` column, extend `WhereIn` and keep its list handling.

```php
namespace App\Filters;

use Orchid\Filters\Types\WhereIn;

class Statuses extends WhereIn
{
    protected function input(): mixed
    {
        return $this->request->input('statuses');
    }
}
```

With `#[FilterableBy(['status' => Statuses::class])]`, `input()` returns the string `draft,published` and
`value()` returns a collection containing both statuses.

Override `value()` only to change how a filter interprets its input. Returning `null` skips the filter.
An empty list passed to `WhereIn` matches no rows.

### Upgrading

Update your filter declarations, forms and saved URLs together. Requests that only use the old keys no longer
apply a range.

| Previous filter | Previous input | New filter | New input |
| --- | --- | --- | --- |
| `WhereMinMax` | `[min]`, `[max]` | `Range` | `[from]`, `[to]` |
| `WhereBetween` | `[]`, `[]` in order | `Range` | `[from]`, `[to]` |
| `WhereDateBetween` | `[start]`, `[end]` | `DateRange` | `[from]`, `[to]` |

- Replace calls to `getHttpValue()` with `value()`. Move custom request lookups to `input()` and custom
  transformations to `value()`. List and range filters return a collection or `null`. Use `WhereDate` for date objects.
- Built-in column filters now skip unsupported input instead of returning HTTP 400. Validate requests in your
  application if clients depend on an error response.
- Rename `isApply()` to `shouldApply()` in overrides and callers. Keep `parameters()` on query filters. On column
  filters, any keys you declare are an additional condition. The column value must also be non-null.
- Move custom column conditions from `run()` or `applyToColumn()` callbacks into `apply()`. Use the supplied `$column`
  and modify `$query` in place. Replace calls to `applyRange()` with explicit comparisons and return `null` from
  `value()` for empty ranges.
- Replace `ILike` with `Like`. Laravel's `whereLike()` already uses `ILIKE` on PostgreSQL. Existing URLs stay the same.

## Development

```sh
composer install
composer test
composer quality
```

The tests use SQLite in memory. The quality checks run Pint, PHPStan at level `max` with Larastan, Rector in dry-run
mode and Soda.

CI tests Laravel 12 and 13 on Linux and Windows with both lowest and stable dependencies.
The coverage workflow requires at least 95% statement coverage and publishes HTML, Clover and JSON reports.

### Mutation testing

With PCOV or Xdebug enabled, run:

```sh
composer infection
```

Infection runs PHPUnit and PHPStan against mutations in `src`. CI requires a mutation score (MSI) of at least 95% with
no timeouts.

## License

Orchid Filters is available under the [MIT license](LICENSE).
