<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Orchid\Filters\Attributes\FilterableBy;
use Orchid\Filters\Attributes\SortableBy;
use Orchid\Filters\Filterable;
use Orchid\Filters\Types\DateRange;
use Orchid\Filters\Types\Like;
use Orchid\Filters\Types\Range;
use Orchid\Filters\Types\Where;
use Orchid\Filters\Types\WhereDate;
use Orchid\Filters\Types\WhereIn;

#[FilterableBy([
    'author_id'    => Where::class,
    'title'        => Like::class,
    'summary'      => Like::class,
    'status'       => WhereIn::class,
    'score'        => Range::class,
    'created_at'   => WhereDate::class,
    'published_at' => DateRange::class,
])]
#[SortableBy(['title', 'metadata', 'metadata->items->1->01', 'metadata->ru->name'])]
class FilteredPost extends Model
{
    use Filterable;

    protected $table = 'posts';
}
