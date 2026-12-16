<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Fixtures;

use Illuminate\Database\Eloquent\Builder;
use Orchid\Filters\QueryFilter;

class EmailFilter extends QueryFilter
{
    public function shouldApply(): bool
    {
        return $this->request->has('email');
    }

    public function run(Builder $builder): Builder
    {
        return $builder->where('email', $this->request->input('email'));
    }
}
