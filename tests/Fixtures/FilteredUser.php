<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Orchid\Filters\Filterable;

class FilteredUser extends Model
{
    use Filterable;

    protected $table = 'users';

    /** @return HasMany<FilteredPost, $this> */
    public function posts(): HasMany
    {
        return $this->hasMany(FilteredPost::class, 'author_id');
    }
}
