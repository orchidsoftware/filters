<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Relationships;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use Orchid\Filters\Filterable;
use Orchid\Filters\Tests\Fixtures\User;
use Orchid\Filters\Types\Like;
use Orchid\Filters\Types\Where;
use PHPUnit\Framework\Attributes\TestWith;

class FolderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('folders', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('folder_code')->nullable();
            $table->foreignId('parent_id')->nullable();
        });
        Schema::create('users', fn (Blueprint $table) => $table->id());
        Schema::create('notes', function (Blueprint $table): void {
            $table->id();
            $table->morphs('subject');
            $table->string('body');
        });
    }

    public function testDeepPartialSearchDoesNotMatchAShallowerAncestor(): void
    {
        $root = Folder::create(['name' => 'Workspace']);
        $parent = $root;
        foreach (['Europe', 'Paris', 'Finance', 'Invoices'] as $name) {
            $parent = Folder::create(['name' => $name, 'parent_id' => $parent->getKey()]);
        }

        $path = 'parent.parent.parent.parent.name';
        request()->replace(['filter' => [$path => 'space']]);

        $query = Folder::filterOnly(filterableBy: [$path => Like::class]);

        $this->assertSame(['Invoices'], $query->pluck('name')->all());
    }

    public function testNestedIncludeAndIndependentMorphIncludeLoadTogether(): void
    {
        [$root] = $this->createSubjectsWithNotes();
        $parent = Folder::create(['name' => 'Reports', 'parent_id' => $root->getKey()]);
        $child = Folder::create(['name' => 'May', 'parent_id' => $parent->getKey()]);
        $child->notes()->create(['body' => 'Review']);

        request()->replace(['include' => 'parent.parent,notes,notes.subject']);

        $result = Folder::filterOnly(includable: ['parent.parent', 'notes'])->whereKey($child->getKey())->sole();

        $this->assertTrue($result->relationLoaded('parent'));
        $this->assertNotNull($result->parent);
        $this->assertTrue($result->parent->relationLoaded('parent'));
        $this->assertTrue($root->is($result->parent->parent));
        $this->assertTrue($result->relationLoaded('notes'));
        $this->assertFalse($result->notes->sole()->relationLoaded('subject'));
    }

    /** @param array<string, mixed> $filter */
    #[TestWith(['name', ['parent.name' => 'Photos', 'parent.parent.name' => 'Work']])]
    #[TestWith(['folder_code', ['parent' => ['folder_code' => 'P', 'parent' => ['folder_code' => 'W']]]])]
    public function testTheSameRelationCanBeFilteredAtTwoDepths(string $column, array $filter): void
    {
        foreach (['Work', 'Home'] as $root) {
            $folder = Folder::create(['name' => $root, 'folder_code' => $root[0]]);
            foreach (['Photos', 'Letters'] as $name) {
                $parent = Folder::create(['name' => $name, 'folder_code' => $name[0], 'parent_id' => $folder->getKey()]);
                Folder::create(['name' => "$root $name", 'parent_id' => $parent->getKey()]);
            }
        }

        request()->replace(['filter' => $filter]);

        $folders = Folder::filterOnly(filterableBy: [
            "parent.$column"        => Where::class,
            "parent.parent.$column" => Where::class,
        ]);

        $this->assertSame(['Work Photos'], $folders->pluck('name')->all());
    }

    public function testSortingByParentKeepsRootsAndUsesTheParentName(): void
    {
        $work = Folder::create(['name' => 'Work']);
        $home = Folder::create(['name' => 'Home']);
        Folder::create(['name' => 'B', 'parent_id' => $work->getKey()]);
        Folder::create(['name' => 'A', 'parent_id' => $home->getKey()]);

        request()->replace(['sort' => ['-parent.name', 'name']]);

        $folders = Folder::filterOnly(sortableBy: ['parent.name', 'name']);

        $this->assertSame(['B', 'A', 'Home', 'Work'], $folders->pluck('name')->all());
    }

    public function testMorphManyFiltersAndIncludesRespectTheSubjectType(): void
    {
        [$folder, $user] = $this->createSubjectsWithNotes();
        $this->assertSame($folder->getKey(), $user->getKey());

        request()->replace(['include' => 'notes']);
        $result = Folder::filterOnly(includable: ['notes'])->sole();
        $this->assertTrue($result->relationLoaded('notes'));
        $this->assertSame(['Report'], $result->notes->pluck('body')->all());

        request()->replace(['filter' => ['notes.body' => 'Private']]);
        $this->assertFalse(Folder::filterOnly(filterableBy: ['notes.body' => Like::class])->exists());
    }

    /** @return array{Folder, User} */
    private function createSubjectsWithNotes(): array
    {
        $folder = Folder::create(['name' => 'Work']);
        $user = User::create();
        $folder->notes()->create(['body' => 'Report']);
        $note = new Note(['body' => 'Private']);
        $note->subject()->associate($user)->save();

        return [$folder, $user];
    }

    public function testReverseMorphIncludeLoadsEachConcreteModel(): void
    {
        [$folder, $user] = $this->createSubjectsWithNotes();
        request()->replace(['include' => 'subject']);
        $this->expectsDatabaseQueryCount(3);

        $notes = Note::filterOnly(includable: ['subject'])->orderBy('id')->get();

        $this->assertCount(2, $notes);
        foreach ([$folder, $user] as $index => $subject) {
            $this->assertTrue($notes[$index]->relationLoaded('subject'));
            $this->assertTrue($subject->is($notes[$index]->subject));
        }
    }
}

class Folder extends Model
{
    use Filterable;

    public $timestamps = false;
    protected $fillable = ['name', 'parent_id', 'folder_code'];

    /** @return BelongsTo<self, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return MorphMany<Note, $this> */
    public function notes(): MorphMany
    {
        return $this->morphMany(Note::class, 'subject');
    }
}

class Note extends Model
{
    use Filterable;

    public $timestamps = false;
    protected $fillable = ['body'];

    /** @return MorphTo<Model, $this> */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}
