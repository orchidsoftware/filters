<?php

declare(strict_types=1);

namespace Orchid\Filters\Tests\Relationships;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use Orchid\Filters\Filterable;
use Orchid\Filters\QueryFilter;
use Orchid\Filters\Tests\Fixtures\User;
use Orchid\Filters\Types\Like;
use Orchid\Filters\Types\Where;
use PHPUnit\Framework\Attributes\Test;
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
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->default('Amy');
        });
        Schema::create('notes', function (Blueprint $table): void {
            $table->id();
            $table->morphs('subject');
            $table->string('body');
        });
    }

    #[Test]
    #[TestWith(['Work', 'Report'])]
    #[TestWith(['Amy', 'Private'])]
    public function filteringAMorphToByACommonFieldKeepsTheCorrectSubjectType(string $name, string $body): void
    {
        [$folder, $user] = $this->createSubjectsWithNotes();
        $this->assertSame($folder->getKey(), $user->getKey());
        request()->replace(['filter' => ['subject.name' => $name], 'include' => 'subject']);

        $note = Note::filterOnly(filterableBy: ['subject.name' => Where::class], includable: ['subject'])->sole();

        $this->assertSame($body, $note->getAttribute('body'));
        $this->assertTrue($note->relationLoaded('subject'));
        $this->assertSame($name, $note->subject?->getAttribute('name'));
    }

    #[Test]
    public function filteringTheMorphColumnsDirectlyNeedsNoSubjectQuery(): void
    {
        [, $user] = $this->createSubjectsWithNotes();
        request()->replace(['filter' => ['subject_type' => $user->getMorphClass(), 'subject_id' => $user->getKey()]]);
        $this->expectsDatabaseQueryCount(1);

        $notes = Note::filterOnly(filterableBy: ['subject_type' => Where::class, 'subject_id' => Where::class]);

        $this->assertSame(['Private'], $notes->pluck('body')->all());
    }

    #[Test]
    public function sortingByParentKeepsTheNoteCountAndOnlyTheSelectedFolderColumns(): void
    {
        $work = Folder::create(['name' => 'Work']);
        $home = Folder::create(['name' => 'Home']);
        $report = Folder::create(['name' => 'Report', 'parent_id' => $work->getKey()]);
        Folder::create(['name' => 'Letters', 'parent_id' => $home->getKey()]);
        $report->notes()->create(['body' => 'Review']);
        $report->notes()->create(['body' => 'Sign']);

        request()->replace(['sort' => 'parent.name']);

        $folders = Folder::query()->whereNotNull('parent_id')
            ->select('name')->withCount('notes')
            ->filterOnly(sortableBy: ['parent.name'])->get();

        $this->assertSame([
            ['name' => 'Letters', 'notes_count' => 0],
            ['name' => 'Report', 'notes_count' => 2],
        ], $folders->toArray());
    }

    #[Test]
    public function secondParentSortBreaksTiesWithoutChangingTheFirstPriority(): void
    {
        foreach (['Sales', 'Accounts', 'Sales'] as $index => $name) {
            $parent = Folder::create(['name' => $name]);
            Folder::create(['name' => "Report $index", 'parent_id' => $parent->getKey()]);
        }

        request()->replace(['sort' => ['parent.name', '-parent.id']]);

        $reports = Folder::query()->whereNotNull('parent_id')
            ->filterOnly(sortableBy: ['parent.name', 'parent.id']);

        $this->assertSame(['Report 1', 'Report 2', 'Report 0'], $reports->pluck('name')->all());
    }

    #[Test]
    public function nestedIncludeStopsAtAMissingParentWithoutQueryingAncestors(): void
    {
        Folder::create(['name' => 'Root']);
        request()->replace(['include' => 'parent.parent']);
        $this->expectsDatabaseQueryCount(1);

        $root = Folder::filterOnly(includable: ['parent.parent'])->sole();

        $this->assertTrue($root->relationLoaded('parent'));
        $this->assertNull($root->parent);
    }

    #[Test]
    public function rootOrNoteSearchKeepsMatchesWithoutNotesAndRespectsTheBaseQuery(): void
    {
        Folder::create(['name' => 'Budget']);
        $reports = Folder::create(['name' => 'Reports']);
        $reports->notes()->create(['body' => 'Budget']);
        $private = Folder::create(['name' => 'Private']);
        $private->notes()->create(['body' => 'Budget']);
        Folder::create(['name' => 'Other']);

        $search = new class extends QueryFilter
        {
            public function run(Builder $builder): Builder
            {
                $term = $this->request->input('search');

                return $builder->where('name', $term)->orWhereRelation('notes', 'body', $term);
            }
        };

        request()->replace(['search' => 'Budget']);

        $folders = Folder::query()->where('name', '!=', 'Private')->filterOnly([$search])->orderBy('name');

        $this->assertSame(['Budget', 'Reports'], $folders->pluck('name')->all());
    }

    #[Test]
    public function deepPartialSearchDoesNotMatchAShallowerAncestor(): void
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

    #[Test]
    public function nestedIncludeAndIndependentMorphIncludeLoadTogether(): void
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
    #[Test]
    #[TestWith(['name', ['parent.name' => 'Photos', 'parent.parent.name' => 'Work']])]
    #[TestWith(['folder_code', ['parent' => ['folder_code' => 'P', 'parent' => ['folder_code' => 'W']]]])]
    public function theSameRelationCanBeFilteredAtTwoDepths(string $column, array $filter): void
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

    #[Test]
    public function sortingByParentKeepsRootsAndUsesTheParentName(): void
    {
        $work = Folder::create(['name' => 'Work']);
        $home = Folder::create(['name' => 'Home']);
        Folder::create(['name' => 'B', 'parent_id' => $work->getKey()]);
        Folder::create(['name' => 'A', 'parent_id' => $home->getKey()]);

        request()->replace(['sort' => ['-parent.name', 'name']]);

        $folders = Folder::filterOnly(sortableBy: ['parent.name', 'name']);

        $this->assertSame(['B', 'A', 'Home', 'Work'], $folders->pluck('name')->all());
    }

    #[Test]
    public function morphManyFiltersAndIncludesRespectTheSubjectType(): void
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

    #[Test]
    public function reverseMorphIncludeLoadsEachConcreteModel(): void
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
