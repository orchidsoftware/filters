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

```sh
composer require orchid/filters
```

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
use Orchid\Filters\Types\DateRange;
use Orchid\Filters\Types\Like;
use Orchid\Filters\Types\Range;
use Orchid\Filters\Types\Where;

#[FilterableBy([
    'name' => Like::class,
    'status' => Where::class,
    'price' => Range::class,
    'created_at' => DateRange::class,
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

Keep authorization constraints on the query itself. Request filters are optional.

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

Orchid skips filters that receive an unexpected input format. For example, `Like` ignores `?filter[name][]=desk`
because it expects a single value. Other filters still apply.

`Like` wraps the search term in `%`. SQL wildcards still apply. For example, `filter[name]=A_y` matches both Amy and Aly.
`WhereIn` trims spaces around comma-separated values. Pass an array to preserve spaces.

### Filtering by a range

Pass a single value to `Range` to match an exact price. With `DateRange`, a single date matches the entire
calendar day, regardless of the time.

```http
GET /products?filter[price]=50
GET /products?filter[created_at]=2026-01-15
```

Use `from` and `to` for an inclusive range of numbers or dates. You may omit either bound.

```http
GET /products?filter[price][from]=10
GET /products?filter[price][to]=50
GET /products?filter[price][from]=10&filter[price][to]=50
```

Zero is a valid bound. Orchid skips the range if both bounds are blank or missing, or if either is a list.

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

List each sortable JSON path in `#[SortableBy]` and use the same path in the URL. For example, declare
`metadata->scores->0` to sort by the first score, then request `?sort=-metadata->scores->0`.

Each `->` selects a nested key. A dot inside a JSON key is literal. For example, `metadata->section.name`
selects the key `section.name`, while `metadata->section->name` selects `name` inside `section`.

When you filter several columns on the same relationship, one related row must match all the conditions.

```http
GET /users?filter[posts.status]=published&filter[posts.score]=1&include=posts
```

This returns users who have a published post with a score of 1. `include=posts` loads all posts for those users,
including drafts. Conditions are grouped by their full relationship path. For example, `posts.status` and
`posts.comments.flagged` can match different posts. Use a custom query filter to require both conditions on one post.

Orchid uses Eloquent's `whereHas()` for related columns. If a relationship relies on a join that `whereHas()`
doesn't preserve, apply that join in a custom query filter.

### Sorting by a relationship

Use `category.name` to sort by a `BelongsTo` or `HasOne` relationship. For a collection of related records, decide
which value to sort by. For example, to sort products by their highest review score, register a custom sorter
with `#[SortableBy(['rating' => HighestRating::class])]`.

```php
use Illuminate\Database\Eloquent\Builder;

class HighestRating
{
    public function __invoke(Builder $query, string $property, string $direction): void
    {
        $query->withMax('reviews', 'score')->orderBy('reviews_max_score', $direction);
    }
}
```

Clients can now request `?sort=-rating`. Use a custom sorter for nested or polymorphic relationships and for
self-relations that use joins.

To display the current sort, call `$filter->sortDirection('price')` on an `Orchid\Filters\HttpFilter` instance.
It returns `asc`, `desc` or `null` if the column wasn't requested. Use `isSortedBy('price')` to check for either
direction and `filterValue('price')` to read the submitted filter value.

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

By default, `filter()` uses the current request. To run a query with another request, pass it to `filterOnly()`.

```php
Product::filterOnly([MinimumStock::class], request: $request)->get();
```

The supplied request applies to both column and custom filters for this query. If you reuse a filter instance,
calling `filterOnly()` without a request preserves the instance's own request.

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

## Fuzzing

URL parameters are untrusted input, so the pipeline is continuously fuzzed with
[nikic/php-fuzzer](https://github.com/nikic/php-fuzzer). The harness in `fuzz/` feeds random query
strings through `parse_str` into a real SQLite database across several models, whitelists and custom
filters. Only the documented 400 abort from `sanitize()` is expected; any `QueryException`, `TypeError`
or warning is a bug. A differential oracle additionally checks that a `Like` search returns exactly the
rows containing the term, catching silent truncation without waiting for an exception. A second
differential oracle rebuilds every query with canary data of identical shape and requires byte-identical
SQL, so user input can only ever reach the statement as a bound parameter, never as interpolated text.

Run it locally:

```shell
composer fuzz
```

A crash is written to `crash-*.txt` in the project root. Reduce it and inspect the trace:

```shell
vendor/bin/php-fuzzer minimize-crash fuzz/target.php crash-HASH.txt
vendor/bin/php-fuzzer run-single fuzz/target.php crash-HASH.txt
```

Every crash becomes a regression test in `tests/` before the fix lands. Known crashes that already have
a failing reproduction test are kept in `fuzz/crashes/` and excluded from the oracle so the fuzzer keeps
exploring unknown classes.

## License

Orchid Filters is available under the [MIT license](LICENSE).
