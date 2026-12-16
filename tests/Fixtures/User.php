<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Orchid\Filters\Attributes\FilterableBy;
use Orchid\Filters\Attributes\SortableBy;
use Orchid\Filters\Filterable;
use Orchid\Filters\Types\Where;

#[FilterableBy(['id' => Where::class])]
#[SortableBy(['id', 'created_at'])]
class User extends Model
{
    use Filterable;

    protected $table = 'users';
    public $timestamps = false;

    /** @return BelongsToMany<Role, $this> */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_user', 'user_id', 'role_id');
    }
}
