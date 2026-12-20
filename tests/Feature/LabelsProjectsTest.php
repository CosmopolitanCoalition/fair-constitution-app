<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Labels, tags and projects (W-0604): one label on notes, contacts, tasks, mail and media, the
 * filter of each list, the project page, and the wall between two people.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class LabelsProjectsTest extends TestCase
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
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_13_120000_create_households', '2026_12_22_120000_create_person_change_feed',
            '2026_12_24_110000_create_labels', '2026_12_24_120000_create_personal_groupings',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Makes a label as the given person and returns its id. */
    private function label(User $u, string $name, string $kind = 'label', array $more = []): string
    {
        return $this->actingAs($u)->postJson('/labels', ['kind' => $kind, 'name' => $name] + $more)->assertCreated()->json('data.id');
    }

    /** One mail message of a person, written the way the mailbox sync writes it. Returns its id. */
    private function mail(User $u, string $subject): string
    {
        $id = (string) Str::uuid();
        DB::table('mail_messages')->insert([
            'id' => $id, 'user_id' => $u->id, 'account' => 'home', 'external_id' => 'x-'.$id, 'subject' => $subject,
            'received_at' => now(), 'is_read' => false, 'is_flagged' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** Two items of each of the four row kinds for one person. Returns the ids by kind. */
    private function things(User $u, string $first, string $second): array
    {
        $this->actingAs($u);

        return [
            'note' => [
                $this->postJson('/workspace/api/notes', ['title' => $first, 'body' => "$first note"])->assertCreated()->json('data.id'),
                $this->postJson('/workspace/api/notes', ['title' => $second, 'body' => "$second note"])->assertCreated()->json('data.id'),
            ],
            'task' => [
                $this->postJson('/workspace/api/tasks', ['title' => "$first task"])->assertCreated()->json('data.id'),
                $this->postJson('/workspace/api/tasks', ['title' => "$second task"])->assertCreated()->json('data.id'),
            ],
            'contact' => [
                $this->postJson('/workspace/api/contacts', ['name' => "$first contact"])->assertCreated()->json('data.id'),
                $this->postJson('/workspace/api/contacts', ['name' => "$second contact"])->assertCreated()->json('data.id'),
            ],
            'mail' => [$this->mail($u, "$first mail"), $this->mail($u, "$second mail")],
        ];
    }

    public function test_one_label_goes_on_five_kinds_and_each_list_narrows_to_it_on_the_server(): void
    {
        $a = $this->person('ann@example.test');
        $ids = $this->things($a, 'Trip', 'Other');
        $label = $this->label($a, 'Trip', 'project', ['description' => 'The summer trip', 'starts_on' => '2027-06-01', 'ends_on' => '2027-06-14']);

        foreach (['note', 'task', 'contact', 'mail'] as $kind) {
            $this->postJson("/labels/$label/items", ['kind' => $kind, 'key' => $ids[$kind][0]])->assertOk();
        }
        $this->postJson("/labels/$label/items", ['kind' => 'media', 'key' => 'Films/Trip.mp4'])->assertOk();
        // The same label twice on one item stays one row.
        $this->postJson("/labels/$label/items", ['kind' => 'note', 'key' => $ids['note'][0]])->assertOk();
        $this->assertSame(5, DB::table('label_items')->where('label_id', $label)->count());

        // Without the filter each list shows both items. With it, the server sends the labelled one only.
        $lists = ['note' => '/workspace/api/notes', 'task' => '/workspace/api/tasks', 'contact' => '/workspace/api/contacts', 'mail' => '/workspace/api/mail/messages'];
        foreach ($lists as $kind => $path) {
            $this->assertCount(2, $this->getJson($path)->assertOk()->json('data'), "$kind list without the filter");
            $this->assertSame([$ids[$kind][0]], array_column($this->getJson("$path?label_id=$label")->assertOk()->json('data'), 'id'), "$kind list with the filter");
        }
        $media = $this->getJson("/workspace/media/browse?label_id=$label")->assertOk()->json();
        $this->assertSame(['Films/Trip.mp4'], array_column($media['items'], 'path'));
        $this->assertSame('video', $media['items'][0]['kind']);
        $this->assertFalse($media['items'][0]['dir']);

        // The rows of a list ask for their labels in one call.
        $found = $this->postJson('/labels/lookup', ['kind' => 'note', 'keys' => $ids['note']])->assertOk()->json('data');
        $this->assertSame([$ids['note'][0] => [$label]], $found);
        $this->assertSame(['Films/Trip.mp4' => [$label]], $this->postJson('/labels/lookup', ['kind' => 'media', 'keys' => ['Films/Trip.mp4', 'Films/Other.mp4']])->assertOk()->json('data'));

        // The project page shows the five kinds together.
        $page = $this->getJson("/labels/projects/$label/items")->assertOk()->json();
        $this->assertSame('project', $page['label']['kind']);
        $this->assertSame('2027-06-01', $page['label']['starts_on']);
        $this->assertSame('2027-06-14', $page['label']['ends_on']);
        $this->assertSame([$ids['note'][0]], array_column($page['items']['notes'], 'id'));
        $this->assertSame([$ids['task'][0]], array_column($page['items']['tasks'], 'id'));
        $this->assertSame([$ids['contact'][0]], array_column($page['items']['contacts'], 'id'));
        $this->assertSame([$ids['mail'][0]], array_column($page['items']['mail'], 'id'));
        $this->assertSame(['Films/Trip.mp4'], array_column($page['items']['media'], 'path'));

        // Taking the label off one item takes that item out of the filtered list. The item stays.
        $this->postJson("/labels/$label/items/remove", ['kind' => 'note', 'key' => $ids['note'][0]])->assertOk();
        $this->assertSame([], $this->getJson("/workspace/api/notes?label_id=$label")->assertOk()->json('data'));
        $this->assertCount(2, $this->getJson('/workspace/api/notes')->assertOk()->json('data'));
        $this->postJson("/labels/$label/items/remove", ['kind' => 'note', 'key' => $ids['note'][0]])->assertNotFound();
    }

    public function test_a_label_a_tag_and_a_project_are_one_model(): void
    {
        $a = $this->person('ann@example.test');
        $tag = $this->label($a, 'Urgent', 'tag', ['description' => 'Not kept', 'starts_on' => '2027-01-01']);
        $plain = $this->label($a, 'Urgent', 'label');
        $project = $this->label($a, 'House move', 'project', ['description' => 'Boxes and vans']);
        // The same name twice in one kind is refused. The same name in another kind is fine.
        $this->postJson('/labels', ['kind' => 'tag', 'name' => 'Urgent'])->assertStatus(422);
        $this->postJson('/labels', ['kind' => 'folder', 'name' => 'X'])->assertStatus(422);

        $list = collect($this->getJson('/labels/list')->assertOk()->json('data'))->keyBy('id');
        $this->assertCount(3, $list);
        $this->assertSame(1, DB::table('labels')->where('kind', 'tag')->count());
        // Only a project holds a description and dates.
        $this->assertNull($list[$tag]['description']);
        $this->assertNull($list[$tag]['starts_on']);
        $this->assertSame('Boxes and vans', $list[$project]['description']);
        $this->assertTrue($list[$plain]['can_edit']);
        $this->assertCount(1, $this->getJson('/labels/list?kind=project')->assertOk()->json('data'));

        // A label that is put away takes no new item. Bringing it back opens it again.
        $note = $this->postJson('/workspace/api/notes', ['body' => 'Call the van firm'])->assertCreated()->json('data.id');
        $this->patchJson("/labels/$project", ['status' => 'archived', 'name' => 'Move'])->assertOk()->assertJsonPath('data.name', 'Move');
        $this->postJson("/labels/$project/items", ['kind' => 'note', 'key' => $note])->assertStatus(422);
        $this->patchJson("/labels/$project", ['status' => 'active'])->assertOk();
        $this->postJson("/labels/$project/items", ['kind' => 'note', 'key' => $note])->assertOk();
        // A date is year-month-day only, and the end date is never before the start date.
        $this->postJson('/labels', ['kind' => 'project', 'name' => 'Loose date', 'starts_on' => 'next week'])->assertStatus(422);
        $this->patchJson("/labels/$project", ['starts_on' => '2027-03-02', 'ends_on' => '2027-03-01'])->assertStatus(422);
        $this->patchJson("/labels/$project", ['starts_on' => '2027-03-02'])->assertOk();
        $this->patchJson("/labels/$project", ['ends_on' => '2027-03-01'])->assertStatus(422);
        // A rename to a name that is taken is refused.
        $this->label($a, 'Garden', 'project');
        $this->patchJson("/labels/$project", ['name' => 'Garden'])->assertStatus(422);
        // A media path that climbs out of the folder is refused. An unknown item is not found.
        $this->postJson("/labels/$project/items", ['kind' => 'media', 'key' => '../secrets.mp4'])->assertStatus(422);
        $this->postJson("/labels/$project/items", ['kind' => 'task', 'key' => (string) Str::uuid()])->assertNotFound();

        // Removing a label takes it off every item. The items stay.
        $this->deleteJson("/labels/$project")->assertNoContent();
        $this->assertSame(0, DB::table('label_items')->where('label_id', $project)->count());
        $this->assertCount(1, $this->getJson('/workspace/api/notes')->assertOk()->json('data'));
        $this->getJson("/labels/projects/$project/items")->assertNotFound();
    }

    public function test_another_person_never_sees_or_uses_my_labels(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $annIds = $this->things($a, 'Ann', 'Ann two');
        $label = $this->label($a, 'Private plan', 'project');
        $this->postJson("/labels/$label/items", ['kind' => 'note', 'key' => $annIds['note'][0]])->assertOk();
        $this->postJson("/labels/$label/items", ['kind' => 'media', 'key' => 'Films/Shared name.mp4'])->assertOk();

        $boIds = $this->things($b, 'Bo', 'Bo two');
        $boLabel = $this->label($b, 'Bo label');

        // Bo does not see Ann's label in his list, and cannot open, change or remove it.
        $this->assertSame([$boLabel], array_column($this->getJson('/labels/list')->assertOk()->json('data'), 'id'));
        $this->getJson("/labels/projects/$label/items")->assertNotFound();
        $this->getJson("/labels/projects/$label")->assertNotFound();
        $this->patchJson("/labels/$label", ['name' => 'Taken'])->assertNotFound();
        $this->deleteJson("/labels/$label")->assertNotFound();
        // Bo cannot put Ann's label on his own note, or his own label on Ann's note or mail.
        $this->postJson("/labels/$label/items", ['kind' => 'note', 'key' => $boIds['note'][0]])->assertNotFound();
        $this->postJson("/labels/$boLabel/items", ['kind' => 'note', 'key' => $annIds['note'][0]])->assertNotFound();
        $this->postJson("/labels/$boLabel/items", ['kind' => 'mail', 'key' => $annIds['mail'][0]])->assertNotFound();
        $this->postJson("/labels/$label/items/remove", ['kind' => 'note', 'key' => $annIds['note'][0]])->assertNotFound();
        // A filter with Ann's label gives Bo an empty list in every kind, never Ann's items and never his own full list.
        foreach (['/workspace/api/notes', '/workspace/api/tasks', '/workspace/api/contacts', '/workspace/api/mail/messages'] as $path) {
            $this->assertSame([], $this->getJson("$path?label_id=$label")->assertOk()->json('data'), $path);
            $this->assertSame([], $this->getJson("$path?label_id=not-an-id")->assertOk()->json('data'), $path);
        }
        $this->assertSame([], $this->getJson("/workspace/media/browse?label_id=$label")->assertOk()->json('items'));
        // The lookup tells Bo nothing about Ann's note, or about a media file with the same path as hers.
        $this->assertSame([], $this->postJson('/labels/lookup', ['kind' => 'note', 'keys' => [$annIds['note'][0]]])->assertOk()->json('data'));
        $this->assertSame([], $this->postJson('/labels/lookup', ['kind' => 'media', 'keys' => ['Films/Shared name.mp4']])->assertOk()->json('data'));

        // Nothing of Ann's changed.
        $this->assertSame('Private plan', DB::table('labels')->where('id', $label)->value('name'));
        $this->assertSame(2, DB::table('label_items')->where('label_id', $label)->count());
        $this->assertSame(0, DB::table('label_items')->where('label_id', $boLabel)->count());
    }

    public function test_an_organization_owns_labels_its_members_read_and_a_label_opens_no_item(): void
    {
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('user_id');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $agent = $this->person('ann@example.test');
        $member = $this->person('bo@example.test');
        $stranger = $this->person('cy@example.test');
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Example Works', 'agent_user_id' => $agent->id, 'status' => 'active']);
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $member->id, 'status' => 'active']);

        // Only the agent makes a label for the organization.
        $this->actingAs($member)->postJson('/labels', ['kind' => 'project', 'name' => 'Launch', 'owner_type' => 'organization', 'owner_id' => $org])->assertStatus(422);
        $label = $this->label($agent, 'Launch', 'project', ['owner_type' => 'organization', 'owner_id' => $org]);
        $this->assertSame('organization', DB::table('labels')->where('id', $label)->value('owner_type'));
        $agentNote = $this->postJson('/workspace/api/notes', ['body' => 'Agent note'])->assertCreated()->json('data.id');
        $this->postJson("/labels/$label/items", ['kind' => 'note', 'key' => $agentNote])->assertOk();

        // A member reads the label and puts it on their own note. A member cannot change or remove it.
        $this->actingAs($member);
        $seen = $this->getJson('/labels/list')->assertOk()->json('data');
        $this->assertSame([$label], array_column($seen, 'id'));
        $this->assertSame('Example Works', $seen[0]['owner_label']);
        $this->assertFalse($seen[0]['can_edit']);
        $memberNote = $this->postJson('/workspace/api/notes', ['body' => 'Member note'])->assertCreated()->json('data.id');
        $this->postJson("/labels/$label/items", ['kind' => 'note', 'key' => $memberNote])->assertOk();
        $this->patchJson("/labels/$label", ['name' => 'Mine now'])->assertStatus(422);
        $this->deleteJson("/labels/$label")->assertStatus(422);
        // The shared label opens no item: each person sees their own note under it, and not the other's.
        $this->assertSame([$memberNote], array_column($this->getJson("/workspace/api/notes?label_id=$label")->assertOk()->json('data'), 'id'));
        $this->assertSame([$memberNote], array_column($this->getJson("/labels/projects/$label/items")->assertOk()->json('items.notes'), 'id'));
        // A member takes off what they put on, and not what another person put on.
        $this->postJson("/labels/$label/items/remove", ['kind' => 'note', 'key' => $agentNote])->assertNotFound();

        $this->actingAs($agent);
        $this->assertSame([$agentNote], array_column($this->getJson("/workspace/api/notes?label_id=$label")->assertOk()->json('data'), 'id'));

        // A person outside the organization sees nothing of it.
        $this->actingAs($stranger);
        $this->assertSame([], $this->getJson('/labels/list')->assertOk()->json('data'));
        $this->getJson("/labels/projects/$label/items")->assertNotFound();
    }

    public function test_labels_need_a_signed_in_session(): void
    {
        $this->getJson('/labels/list')->assertStatus(401);
        $this->postJson('/labels', ['kind' => 'tag', 'name' => 'X'])->assertStatus(401);
        $this->postJson('/labels/lookup', ['kind' => 'note', 'keys' => []])->assertStatus(401);
    }

    /** Wave V: on the media page the label view is narrowed by the library the list shows. */
    public function test_the_media_label_view_is_narrowed_by_library(): void
    {
        $a = $this->person('ann@example.test');
        $label = $this->label($a, 'Trip');
        foreach (['Films/Trip.mp4', 'Clips/Beach.mp4', 'Loose.mp4'] as $path) {
            $this->postJson("/labels/$label/items", ['kind' => 'media', 'key' => $path])->assertOk();
        }
        $films = $this->postJson('/workspace/groupings/media_library', ['name' => 'Films'])->assertCreated()->json('data.id');
        $clips = $this->postJson('/workspace/groupings/media_library', ['name' => 'Clips'])->assertCreated()->json('data.id');
        $this->postJson('/workspace/groupings/media_library/move', ['item' => 'Films', 'grouping' => $films])->assertOk();
        $this->postJson('/workspace/groupings/media_library/move', ['item' => 'Clips/Beach.mp4', 'grouping' => $clips])->assertOk();

        $paths = function (string $query) use ($label): array {
            $found = array_column($this->getJson("/workspace/media/browse?label_id=$label$query")->assertOk()->json('items'), 'path');
            sort($found);

            return $found;
        };
        // No library and "all" show every labelled film. One library shows its labelled films only.
        $this->assertSame(['Clips/Beach.mp4', 'Films/Trip.mp4', 'Loose.mp4'], $paths(''));
        $this->assertSame(['Clips/Beach.mp4', 'Films/Trip.mp4', 'Loose.mp4'], $paths('&library=all'));
        $this->assertSame(['Films/Trip.mp4'], $paths("&library=$films"));
        $this->assertSame(['Clips/Beach.mp4'], $paths("&library=$clips"));
        $this->assertSame(['Loose.mp4'], $paths('&library=default'));
        // With "all" each film says which library holds it.
        $all = collect($this->getJson("/workspace/media/browse?label_id=$label&library=all")->assertOk()->json('items'))->pluck('library', 'path')->all();
        $this->assertSame($films, $all['Films/Trip.mp4']);
        $this->assertNull($all['Loose.mp4']);
        // The library of another person is refused.
        $b = $this->person('bo@example.test');
        $theirs = $this->actingAs($b)->postJson('/workspace/groupings/media_library', ['name' => 'Bo'])->assertCreated()->json('data.id');
        $this->actingAs($a)->getJson("/workspace/media/browse?label_id=$label&library=$theirs")->assertNotFound();
    }
}
