<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Relationships;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use Orchid\Filters\Filterable;
use Orchid\Filters\Types\Where;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

class BookTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('writers', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->softDeletes();
        });
        Schema::create('books', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('author_code');
            $table->string('editor_code');
        });

        DB::table('writers')->insert([
            ['code' => 'a', 'name' => 'Amy', 'deleted_at' => null],
            ['code' => 'b', 'name' => 'Ben', 'deleted_at' => null],
            ['code' => 'z', 'name' => 'Zoe', 'deleted_at' => now()],
        ]);
        DB::table('books')->insert([
            ['title' => 'First', 'author_code' => 'z', 'editor_code' => 'b'],
            ['title' => 'Second', 'author_code' => 'a', 'editor_code' => 'b'],
            ['title' => 'Third', 'author_code' => 'b', 'editor_code' => 'a'],
        ]);
    }

    /** @param array<string, string> $filters */
    #[Test]
    #[TestWith([['author.name' => 'Amy', 'editor.name' => 'Ben']])]
    #[TestWith([['editor.name' => 'Ben', 'author.name' => 'Amy']])]
    public function twoRelationsToTheSameTableKeepTheirOwnConditionsInEitherOrder(array $filters): void
    {
        DB::table('books')->insert(['title' => 'Fourth', 'author_code' => 'a', 'editor_code' => 'a']);
        request()->replace(['filter' => $filters]);

        $books = Book::filterOnly(filterableBy: ['author.name' => Where::class, 'editor.name' => Where::class]);

        $this->assertSame(['Second'], $books->pluck('title')->all());
    }

    /** @param list<string> $expected */
    #[Test]
    #[TestWith(['author.name', ['Third', 'Second', 'First']])]
    #[TestWith(['originalAuthor.name', ['First', 'Third', 'Second']])]
    public function relatedSortRespectsTheSoftDeleteScopeOfEachRelation(string $path, array $expected): void
    {
        request()->replace(['sort' => '-'.$path]);

        $books = Book::filterOnly(sortableBy: [$path]);

        $this->assertSame($expected, $books->pluck('title')->all());
    }

    /** @param list<string> $expected */
    #[Test]
    #[TestWith(['author.name', []])]
    #[TestWith(['originalAuthor.name', ['First']])]
    public function relatedFilterCannotWidenTheSoftDeleteScope(string $path, array $expected): void
    {
        request()->replace(['filter' => [$path => 'Zoe', 'trashed' => 'with']]);

        $books = Book::filterOnly(filterableBy: [$path => Where::class]);

        $this->assertSame($expected, $books->pluck('title')->all());
    }

    #[Test]
    public function sortingAndFilteringUseTheCorrectRelationWhenTheTableIsAlreadyJoined(): void
    {
        request()->replace(['filter' => ['editor.name' => 'Ben'], 'sort' => 'originalAuthor.name']);

        $books = Book::query()
            ->join('writers as editors', 'editors.code', '=', 'books.editor_code')
            ->select('books.title', 'editors.name as editor_name')
            ->filterOnly(filterableBy: ['editor.name' => Where::class], sortableBy: ['originalAuthor.name'])
            ->get();

        $this->assertSame([
            ['title' => 'Second', 'editor_name' => 'Ben'],
            ['title' => 'First', 'editor_name' => 'Ben'],
        ], $books->toArray());
    }
}

class Book extends Model
{
    use Filterable;

    /** @return BelongsTo<Writer, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(Writer::class, 'author_code', 'code');
    }

    /** @return BelongsTo<Writer, $this> */
    public function originalAuthor(): BelongsTo
    {
        return $this->author()->withTrashed();
    }

    /** @return BelongsTo<Writer, $this> */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(Writer::class, 'editor_code', 'code');
    }
}

class Writer extends Model
{
    use SoftDeletes;
}
