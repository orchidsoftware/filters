<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Orchid\Filters\Attributes\FilterableBy;
use Orchid\Filters\Attributes\SortableBy;
use Orchid\Filters\Filterable;
use Orchid\Filters\Types\ILike;
use Orchid\Filters\Types\Like;
use Orchid\Filters\Types\Where;
use Orchid\Filters\Types\WhereBetween;
use Orchid\Filters\Types\WhereDate;
use Orchid\Filters\Types\WhereDateBetween;
use Orchid\Filters\Types\WhereIn;
use Orchid\Filters\Types\WhereMinMax;

#[FilterableBy([
    'author_id'    => Where::class,
    'title'        => Like::class,
    'summary'      => ILike::class,
    'status'       => WhereIn::class,
    'views'        => WhereBetween::class,
    'score'        => WhereMinMax::class,
    'created_at'   => WhereDate::class,
    'published_at' => WhereDateBetween::class,
])]
#[SortableBy(['title', 'metadata', 'metadata->items->1->01', 'metadata->ru->name'])]
class FilteredPost extends Model
{
    use Filterable;

    protected $table = 'posts';
}
