<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Fixtures;

use Illuminate\Database\Eloquent\Builder;
use Orchid\Filters\QueryFilter;

class NameFilter extends QueryFilter
{
    public function shouldApply(): bool
    {
        return $this->request->has('name');
    }

    public function run(Builder $builder): Builder
    {
        return $builder->where('name', $this->request->input('name'));
    }
}
