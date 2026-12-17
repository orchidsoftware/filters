<?php

declare(strict_types=1);

namespace Fuzz;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Orchid\Filters\Attributes\FilterableBy;
use Orchid\Filters\Attributes\Includable;
use Orchid\Filters\Attributes\SortableBy;
use Orchid\Filters\Filterable;
use Orchid\Filters\HttpFilter;
use Orchid\Filters\QueryFilter;
use Orchid\Filters\Types\DateRange;
use Orchid\Filters\Types\Like;
use Orchid\Filters\Types\Range;
use Orchid\Filters\Types\Where;
use Orchid\Filters\Types\WhereDate;
use Orchid\Filters\Types\WhereIn;

#[FilterableBy([
    'title'              => Like::class,
    'status'             => WhereIn::class,
    'featured'           => Where::class,
    'score'              => Range::class,
    'published_at'       => DateRange::class,
    'created_at'         => WhereDate::class,
    'metadata'           => Where::class,
    'metadata->ru->name' => Like::class,
    'user.name'          => Like::class,
])]
#[SortableBy(['id', 'title', 'score', 'metadata', 'metadata->items->1', 'user.name'])]
#[Includable(['user'])]
class FuzzPost extends Model
{
    use Filterable;

    protected $table = 'posts';

    public $timestamps = false;

    public function user(): BelongsTo
    {
        return $this->belongsTo(FuzzUser::class, 'author_id');
    }
}

#[FilterableBy([
    'id'           => Where::class,
    'name'         => Like::class,
    'email'        => Like::class,
    'posts.title'  => Like::class,
    'posts.status' => WhereIn::class,
])]
#[SortableBy(['id', 'name', 'profile.city'])]
#[Includable(['posts', 'profile'])]
class FuzzUser extends Model
{
    use Filterable;

    protected $table = 'users';

    public $timestamps = false;

    public function posts(): HasMany
    {
        return $this->hasMany(FuzzPost::class, 'author_id');
    }

    public function profile(): HasOne
    {
        return $this->hasOne(FuzzProfile::class, 'user_id');
    }
}

#[FilterableBy([
    'city'        => Like::class,
    'user.email'  => Like::class,
    'parent.city' => Like::class,
])]
#[SortableBy(['city', 'user.name', 'parent.city'])]
#[Includable(['user', 'parent'])]
class FuzzProfile extends Model
{
    use Filterable;

    protected $table = 'profiles';

    public $timestamps = false;

    public function user(): BelongsTo
    {
        return $this->belongsTo(FuzzUser::class, 'user_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }
}

class FuzzNameFilter extends QueryFilter
{
    public function parameters(): array
    {
        return ['name'];
    }

    public function run(Builder $builder): Builder
    {
        return $builder->where('name', $this->request->input('name'));
    }
}

class FuzzTitleSorter
{
    /**
     * @param Builder<covariant Model> $builder
     * @param 'asc'|'desc'             $direction
     */
    public function __invoke(Builder $builder, string $property, string $direction): Builder
    {
        return $builder->orderBy('title', $direction)->orderBy('id', $direction);
    }
}

class FuzzTrashedFilter extends QueryFilter
{
    public function parameters(): array
    {
        return [];
    }

    public function run(Builder $builder): Builder
    {
        return $builder;
    }
}

class ArchivedFuzzPost extends FuzzPost
{
    use SoftDeletes;

    protected static function booted(): void
    {
        static::addGlobalScope('visible', static function (Builder $builder): void {
            $builder->where('status', '!=', 'secret');
        });
    }
}

class FuzzSanitizingHttpFilter extends HttpFilter
{
    public static function sanitize(string $column): string
    {
        abort_unless(preg_match('/\A[a-z_][\w-]*\z/i', $column) === 1, 400);

        return $column;
    }
}
