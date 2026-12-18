## Orchid Filters

- For URL filters, sorting, or includes on Eloquent models, use the `orchid-filters` skill if available.
- Add the `Orchid\Filters\Filterable` trait to the model. Keep existing authorization, tenant, and visibility constraints.
- For shared rules, declare `#[FilterableBy]`, `#[SortableBy]`, and `#[Includable]` from `Orchid\Filters\Attributes` as needed. Call `->filter()` before fetching records.
- For endpoint-specific rules, use `->filterOnly(...)`. Omitted lists are empty. With `->filter(...)`, omitted lists inherit model defaults.
- Define allowed fields in application code. Never use request keys as the list of allowed fields.
- Filtering reads data. Do not change mass assignment or casts to enable filtering.
