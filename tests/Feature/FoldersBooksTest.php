<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Personal\Groupings;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * W-0605: note folders, contact books and media libraries of one person.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class FoldersBooksTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials',
            '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_13_120000_create_households',
            '2026_12_22_120000_create_person_change_feed', '2026_12_24_120000_create_personal_groupings',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Makes one grouping through the route and returns its id. */
    private function make(User $u, string $kind, string $name): string
    {
        return (string) $this->actingAs($u)->postJson("/workspace/groupings/$kind", ['name' => $name])->assertCreated()->json('data.id');
    }

    /** The ids in the data list of a response, sorted. */
    private function ids($response): array
    {
        $ids = array_column($response->assertOk()->json('data'), 'id');
        sort($ids);

        return $ids;
    }

    private function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    public function test_note_folders_hold_notes_and_the_list_shows_one_folder_or_all(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $work = $this->make($a, 'note_folder', 'Work');
        $home = $this->make($a, 'note_folder', 'Home');
        $theirs = $this->make($b, 'note_folder', 'Bo folder');

        $n1 = $this->actingAs($a)->postJson('/workspace/api/notes', ['body' => 'First'])->assertCreated()->json('data.id');
        $n2 = $this->actingAs($a)->postJson('/workspace/api/notes', ['body' => 'Second'])->assertCreated()->json('data.id');
        // A new note is in no folder. No row was rewritten to say so.
        $this->assertNull(DB::table('personal_notes')->where('id', $n1)->value('grouping_id'));
        $this->assertSame($this->sorted([$n1, $n2]), $this->ids($this->actingAs($a)->getJson('/workspace/api/notes?grouping=default')));

        $this->actingAs($a)->postJson('/workspace/groupings/note_folder/move', ['item' => $n1, 'grouping' => $work])->assertOk();
        $this->assertSame([$n1], $this->ids($this->actingAs($a)->getJson("/workspace/api/notes?grouping=$work")));
        $this->assertSame([], $this->ids($this->actingAs($a)->getJson("/workspace/api/notes?grouping=$home")));
        $this->assertSame([$n2], $this->ids($this->actingAs($a)->getJson('/workspace/api/notes?grouping=default')));
        $this->assertSame($this->sorted([$n1, $n2]), $this->ids($this->actingAs($a)->getJson('/workspace/api/notes')));
        $this->assertSame($this->sorted([$n1, $n2]), $this->ids($this->actingAs($a)->getJson('/workspace/api/notes?grouping=all')));

        // The move from one folder to the other.
        $this->actingAs($a)->postJson('/workspace/groupings/note_folder/move', ['item' => $n1, 'grouping' => $home])->assertOk();
        $this->assertSame([], $this->ids($this->actingAs($a)->getJson("/workspace/api/notes?grouping=$work")));
        $this->assertSame([$n1], $this->ids($this->actingAs($a)->getJson("/workspace/api/notes?grouping=$home")));
        // The move wrote one change feed row that names the note.
        $this->assertTrue(DB::table('person_change_feed')->where('user_id', $a->id)->where('kind', 'note')->where('item_id', $n1)->where('act', 'changed')->exists());

        // Another person's folder is refused: as a place to move to, as a list, and as a thing to change.
        $this->actingAs($a)->postJson('/workspace/groupings/note_folder/move', ['item' => $n2, 'grouping' => $theirs])->assertNotFound();
        $this->actingAs($a)->getJson("/workspace/api/notes?grouping=$theirs")->assertNotFound();
        $this->actingAs($a)->patchJson("/workspace/groupings/note_folder/$theirs", ['name' => 'Mine now'])->assertNotFound();
        $this->actingAs($a)->deleteJson("/workspace/groupings/note_folder/$theirs")->assertNotFound();
        // Another person cannot move Ann's note, and does not see Ann's folders.
        $this->actingAs($b)->postJson('/workspace/groupings/note_folder/move', ['item' => $n2, 'grouping' => $theirs])->assertNotFound();
        $this->assertNull(DB::table('personal_notes')->where('id', $n2)->value('grouping_id'));
        $this->assertSame([$theirs], $this->ids($this->actingAs($b)->getJson('/workspace/groupings/note_folder')));
        $this->assertSame('Bo folder', DB::table('personal_groupings')->where('id', $theirs)->value('name'));

        // Back to no folder.
        $this->actingAs($a)->postJson('/workspace/groupings/note_folder/move', ['item' => $n1, 'grouping' => null])->assertOk();
        $this->assertSame($this->sorted([$n1, $n2]), $this->ids($this->actingAs($a)->getJson('/workspace/api/notes?grouping=default')));
    }

    public function test_a_grouping_is_made_renamed_and_deleted_only_when_empty(): void
    {
        $a = $this->person('ann@example.test');
        $work = $this->make($a, 'note_folder', '  Work   notes ');
        $this->assertSame('Work notes', DB::table('personal_groupings')->where('id', $work)->value('name'));
        // The same name again is refused, in large or small letters. The same name in another kind is fine.
        $this->actingAs($a)->postJson('/workspace/groupings/note_folder', ['name' => 'work NOTES'])->assertStatus(422);
        $this->make($a, 'contact_book', 'Work notes');
        $this->actingAs($a)->postJson('/workspace/groupings/note_folder', ['name' => '   '])->assertStatus(422);
        $this->actingAs($a)->postJson('/workspace/groupings/note_folder', ['name' => str_repeat('x', 81)])->assertStatus(422);
        // An unknown kind matches no write route. Since the GET fallback page (commit 684bee9c7) answers every
        // address, a write to an unknown address is refused with 405 instead of 404. Either way nothing is made.
        $before = DB::table('personal_groupings')->count();
        $this->assertContains($this->actingAs($a)->postJson('/workspace/groupings/other_kind', ['name' => 'X'])->status(), [404, 405]);
        $this->assertSame($before, DB::table('personal_groupings')->count());

        $this->actingAs($a)->patchJson("/workspace/groupings/note_folder/$work", ['name' => 'Office'])->assertOk()->assertJsonPath('data.name', 'Office');
        // A folder id is not a contact book id.
        $this->actingAs($a)->patchJson("/workspace/groupings/contact_book/$work", ['name' => 'Office'])->assertNotFound();

        $note = $this->actingAs($a)->postJson('/workspace/api/notes', ['body' => 'Kept'])->assertCreated()->json('data.id');
        $this->actingAs($a)->postJson('/workspace/groupings/note_folder/move', ['item' => $note, 'grouping' => $work])->assertOk();
        $this->actingAs($a)->deleteJson("/workspace/groupings/note_folder/$work")->assertStatus(422);
        $this->assertTrue(DB::table('personal_groupings')->where('id', $work)->exists());
        // A removed note does not keep the folder. The folder is then deleted, and the note names no folder.
        $this->actingAs($a)->deleteJson("/workspace/api/notes/$note")->assertNoContent();
        $this->actingAs($a)->deleteJson("/workspace/groupings/note_folder/$work")->assertNoContent();
        $this->assertFalse(DB::table('personal_groupings')->where('id', $work)->exists());
        $this->assertNull(DB::table('personal_notes')->where('id', $note)->value('grouping_id'));
    }

    public function test_contact_books_hold_contacts_and_the_list_shows_one_book_or_all(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $family = $this->make($a, 'contact_book', 'Family');
        $trade = $this->make($a, 'contact_book', 'Trade');
        $theirs = $this->make($b, 'contact_book', 'Bo book');

        $c1 = $this->actingAs($a)->postJson('/workspace/api/contacts', ['name' => 'Pat'])->assertCreated()->json('data.id');
        $c2 = $this->actingAs($a)->postJson('/workspace/api/contacts', ['name' => 'Sam'])->assertCreated()->json('data.id');
        $bc = $this->actingAs($b)->postJson('/workspace/api/contacts', ['name' => 'Bo contact'])->assertCreated()->json('data.id');

        $this->actingAs($a)->postJson('/workspace/groupings/contact_book/move', ['item' => $c1, 'grouping' => $family])->assertOk();
        $this->assertSame([$c1], $this->ids($this->actingAs($a)->getJson("/workspace/api/contacts?grouping=$family")));
        $this->assertSame([$c2], $this->ids($this->actingAs($a)->getJson('/workspace/api/contacts?grouping=default')));
        $this->assertSame($this->sorted([$c1, $c2]), $this->ids($this->actingAs($a)->getJson('/workspace/api/contacts')));

        $this->actingAs($a)->postJson('/workspace/groupings/contact_book/move', ['item' => $c1, 'grouping' => $trade])->assertOk();
        $this->assertSame([], $this->ids($this->actingAs($a)->getJson("/workspace/api/contacts?grouping=$family")));
        $this->assertSame([$c1], $this->ids($this->actingAs($a)->getJson("/workspace/api/contacts?grouping=$trade")));

        // Another person's book and another person's contact are refused.
        $this->actingAs($a)->postJson('/workspace/groupings/contact_book/move', ['item' => $c2, 'grouping' => $theirs])->assertNotFound();
        $this->actingAs($a)->postJson('/workspace/groupings/contact_book/move', ['item' => $bc, 'grouping' => $trade])->assertNotFound();
        $this->actingAs($a)->getJson("/workspace/api/contacts?grouping=$theirs")->assertNotFound();
        $this->assertNull(DB::table('crm_contacts')->where('id', $bc)->value('grouping_id'));
        // A note folder is not a place for a contact.
        $folder = $this->make($a, 'note_folder', 'Work');
        $this->actingAs($a)->postJson('/workspace/groupings/contact_book/move', ['item' => $c2, 'grouping' => $folder])->assertNotFound();
    }

    public function test_media_libraries_hold_paths_and_the_folder_list_shows_one_library_or_all(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $films = $this->make($a, 'media_library', 'Films');
        $music = $this->make($a, 'media_library', 'Music');
        $theirs = $this->make($b, 'media_library', 'Bo library');
        $svc = app(Groupings::class);
        // One folder listing of the media page: two folders and one file.
        $root = [
            ['name' => 'Movies', 'dir' => true, 'path' => 'Movies'],
            ['name' => 'Songs', 'dir' => true, 'path' => 'Songs'],
            ['name' => 'clip.mp4', 'dir' => false, 'path' => 'clip.mp4'],
        ];
        $paths = fn (array $items) => array_column($items, 'path');

        // No value changes nothing. With nothing placed, every item is in the default library.
        $this->assertSame($root, $svc->mediaFilter($a->id, null, $root));
        $this->assertSame(['Movies', 'Songs', 'clip.mp4'], $paths($svc->mediaFilter($a->id, 'default', $root)));
        $this->assertSame([], $svc->mediaFilter($a->id, $films, $root));

        $this->actingAs($a)->postJson('/workspace/groupings/media_library/move', ['item' => 'Movies', 'grouping' => $films])->assertOk();
        $this->actingAs($a)->postJson('/workspace/groupings/media_library/move', ['item' => '/Songs/', 'grouping' => $films])->assertOk();
        $this->assertSame(['Movies', 'Songs'], $paths($svc->mediaFilter($a->id, $films, $root)));
        $this->assertSame(['clip.mp4'], $paths($svc->mediaFilter($a->id, 'default', $root)));
        $all = $svc->mediaFilter($a->id, 'all', $root);
        $this->assertSame(['Movies', 'Songs', 'clip.mp4'], $paths($all));
        $this->assertSame([$films, $films, null], array_column($all, 'library'));

        // The move from one library to the other changes the one row of that path.
        $this->actingAs($a)->postJson('/workspace/groupings/media_library/move', ['item' => 'Songs', 'grouping' => $music])->assertOk();
        $this->assertSame(1, DB::table('media_library_items')->where('user_id', $a->id)->where('path', 'Songs')->count());
        $this->assertSame(['Movies'], $paths($svc->mediaFilter($a->id, $films, $root)));
        $this->assertSame(['Songs'], $paths($svc->mediaFilter($a->id, $music, $root)));
        // A file inside a placed folder follows the folder.
        $inside = [['name' => 'one.mp3', 'dir' => false, 'path' => 'Songs/one.mp3']];
        $this->assertSame(['Songs/one.mp3'], $paths($svc->mediaFilter($a->id, $music, $inside)));
        $this->assertSame([], $svc->mediaFilter($a->id, 'default', $inside));
        // A folder stays in the list of a library when something inside it is in that library.
        $this->actingAs($a)->postJson('/workspace/groupings/media_library/move', ['item' => 'Movies/Short/a.mp4', 'grouping' => $music])->assertOk();
        $this->assertSame(['Movies', 'Songs'], $paths($svc->mediaFilter($a->id, $music, $root)));

        // A path that leaves the media folder is refused. Another person's library is refused.
        $this->actingAs($a)->postJson('/workspace/groupings/media_library/move', ['item' => '../etc', 'grouping' => $films])->assertStatus(422);
        $this->actingAs($a)->postJson('/workspace/groupings/media_library/move', ['item' => 'clip.mp4', 'grouping' => $theirs])->assertNotFound();
        try {
            $svc->mediaFilter($a->id, $theirs, $root);
            $this->fail('The library of another person was read.');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }
        // Bo placed nothing, so Ann's rows change nothing for Bo.
        $this->assertSame(['Movies', 'Songs', 'clip.mp4'], $paths($svc->mediaFilter($b->id, 'default', $root)));

        // A library with an item is kept. Back to no library, and it is deleted.
        $this->actingAs($a)->deleteJson("/workspace/groupings/media_library/$films")->assertStatus(422);
        $this->actingAs($a)->postJson('/workspace/groupings/media_library/move', ['item' => 'Movies', 'grouping' => null])->assertOk();
        $this->actingAs($a)->deleteJson("/workspace/groupings/media_library/$films")->assertNoContent();
        $this->assertSame([$music], $this->ids($this->actingAs($a)->getJson('/workspace/groupings/media_library')));
    }
}
