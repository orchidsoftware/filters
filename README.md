# Orchid Filters

[![Tests](https://github.com/orchidsoftware/filters/actions/workflows/tests.yml/badge.svg)](https://github.com/orchidsoftware/filters/actions/workflows/tests.yml)
[![Quality](https://github.com/orchidsoftware/filters/actions/workflows/quality.yml/badge.svg)](https://github.com/orchidsoftware/filters/actions/workflows/quality.yml)

Let clients filter, sort and include relationships in Eloquent queries. You decide which fields and relationships are available.

```http
GET /products?filter[status]=active&sort=-price&include=category
```

```php
return Product::filter()->paginate()->withQueryString();
```

This returns active products with their categories, most expensive first. Orchid Filters works in Laravel applications without the Orchid admin panel.

## Installation

Requires PHP 8.3 or later and Laravel 12.4+ or 13.47+.

To try the development branch before the first release, add the Git repository to your application and install `dev-main`.

```sh
composer config repositories.orchid-filters vcs https://github.com/orchidsoftware/filters
composer require orchid/filters:dev-main
```

If your version of Orchid Platform already ships the `Orchid\Filters` namespace, use its built-in filters until Platform switches to the standalone package.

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
use Orchid\Filters\Types\Where;
use Orchid\Filters\Types\WhereMinMax;

#[FilterableBy([
    'name' => Like::class,
    'status' => Where::class,
    'price' => WhereMinMax::class,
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

Call `filter()` before you fetch the results. Use `defaultSort()` to set the order when the query has none. Laravel's `withQueryString()` keeps the current parameters in pagination links.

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
| `?filter[price][min]=50` | Prices of 50 or more |
| `?sort=price` | Lowest prices first |
| `?sort[]=-price&sort[]=name` | Highest prices first, then names in ascending order |
| `?include=category` | Eager load the category for each product |

Undeclared paths are ignored. Each list is inherited independently from the nearest parent that declares it. An empty attribute such as `#[Includable([])]` disables the inherited list.

## Column filters

Import the following classes from `Orchid\Filters\Types`. Map each column to a filter in `#[FilterableBy]`.

| Filter | Example | Matches |
| --- | --- | --- |
| `Where` | `filter[status]=active` | Exact value |
| `Like` | `filter[name]=desk` | Substring using Laravel's `whereLike` |
| `ILike` | `filter[name]=desk` | Case-insensitive substring using PostgreSQL `ILIKE` |
| `WhereIn` | `filter[id]=2,5` | Any listed value, also accepts `filter[id][]=2&filter[id][]=5` |
| `WhereBetween` | `filter[price][]=10&filter[price][]=50` | Both bounds, inclusive |
| `WhereMinMax` | `filter[price][max]=50` | One or both of `min` and `max` |
| `WhereDate` | `filter[created_at]=2026-01-15` | Calendar date |
| `WhereDateBetween` | `filter[created_at][start]=2026-01-01` | One or both of `start` and `end` |

Use a single value for `Where`, `Like` and `ILike`. For multiple values, use `WhereIn` with a flat list. `WhereBetween` expects exactly two values. Invalid input shapes, such as a list in `filter[price][min]`, return HTTP 400.

### Related columns and JSON

Use a dot for relationships and `->` for JSON keys. For example, to search by category name and sort by a JSON value, you can configure a single query.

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

List each sortable JSON path explicitly. Allowing `metadata` only permits sorting by the column itself. To keep accepting `?sort=metadata.weight`, add `metadata->weight` to `#[SortableBy]`. For array indexes, `metadata->scores->0` also accepts `?sort=metadata.scores[0]`.

Filtering on a relationship restricts which products match. To return the related records as well, allow the relationship and request it with `include`.

## Including relationships

If Laravel has already resolved a product through route model binding, call `loadIncludes()` on that instance.

```php
public function show(Product $product)
{
    return $product->loadIncludes();
}
```

For `GET /products/1?include=category`, Orchid uses Eloquent's `loadMissing()`. The product isn't queried again. If its category is already loaded, no additional query is needed.

Separate paths with commas. To accept `include=category,category.parent`, declare both paths in `#[Includable(['category', 'category.parent'])]`. Allowing `category` alone does not allow `category.parent`.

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

Keep these lists in application code. Apply authorization and tenant restrictions independently of any client-supplied parameters.

## Custom filters

Extend `QueryFilter` to reuse a query condition. The following filter runs when the request contains `min_stock`.

```php
namespace App\Filters;

use Illuminate\Database\Eloquent\Builder;
use Orchid\Filters\QueryFilter;

class MinimumStock extends QueryFilter
{
    public function shouldApply(): bool
    {
        return $this->request->has('min_stock');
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

For `?min_stock=5&filter[status]=active`, the first query returns active products with at least five units in stock. The second applies only the stock condition.

By default, a `QueryFilter` runs on every request. Override `shouldApply()` to decide when to run it. Use `$this->request->has('min_stock')` to include zero, or `$this->request->boolean('in_stock')` for a checkbox.

To match any of several keys, including nested input, use `$this->matches('city', 'addresses.*.city')`. The filter runs once even if several keys match.

A `ColumnFilter` such as `Where` runs when `getHttpValue()` returns a non-null value. Both `0` and `false` are valid values.

### Upgrading custom filters

Rename `isApply()` to `shouldApply()` in overrides and callers. If a `QueryFilter` previously returned keys from `parameters()`, move the condition to `shouldApply()` as shown above. Otherwise the filter will run on every request. For column filters, override `getHttpValue()` to read a different input or `shouldApply()` to change the condition.

Only Orchid Platform's `Orchid\Screen\Filter` uses `parameters()` for its form, active label and reset link.

## Development

```sh
composer install
composer test
composer quality
```

The tests use SQLite in memory. The quality checks run Pint, PHPStan at level `max` with Larastan, Rector in dry-run mode and Soda.

### Mutation testing

With PCOV or Xdebug enabled, run:

```sh
composer infection
```

Infection runs PHPUnit and PHPStan against mutations in `src`. CI requires a mutation score (MSI) of at least 95% with no timeouts.

## License

Orchid Filters is available under the [MIT license](LICENSE).
