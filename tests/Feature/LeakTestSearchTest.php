<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Leak tests (W-0609): lists, searches, drafts, posts and the change feed.
 *
 * A private note, task, contact, event, draft and post of one person never show to another
 * person, to a member of the same household, or to somebody who is not signed in: not in a list,
 * not in a search for the exact word, not by the id of the item, and not in the change feed.
 */
class LeakTestSearchTest extends LeakTestWorld
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUsersTable();
        $this->loadMigrations([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials',
            '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_13_120000_create_households',
            '2026_12_18_140000_create_feed_posts', '2026_12_22_120000_create_person_change_feed', '2026_12_22_140000_create_personal_drafts',
        ]);
        $this->quietMiddleware();
        Cache::flush();
    }

    public function test_another_person_finds_no_private_item_in_a_list_or_a_search(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        // Bo lives with Ann. Cy is a stranger. Neither reads what Ann kept for herself.
        $this->sameHousehold($ann, $bo);
        $items = $this->plant($ann);
        // Every base kind is planted here. A kind added to PLANTS later does not break this line.
        $this->assertSame([], array_diff(['note', 'task', 'contact', 'event', 'draft', 'post'], array_keys($items)));
        [$note, $task, $contact, $event] = [$items['note'], $items['task'], $items['contact'], $items['event']];

        // The owner finds each item, so the searches below do search.
        $this->assertShown($note, $this->actingAs($ann)->getJson('/workspace/api/notes?q='.$note['word'])->assertOk(), 'her note search');
        $this->assertShown($note, $this->actingAs($ann)->getJson('/workspace/api/notes?q='.strtoupper($note['title']))->assertOk(), 'her note search in capital letters');
        $this->assertShown($contact, $this->actingAs($ann)->getJson('/workspace/api/contacts?q='.$contact['word'])->assertOk(), 'her contact search');
        $this->assertShown($task, $this->actingAs($ann)->getJson('/workspace/api/tasks')->assertOk(), 'her task list');
        $this->assertShown($event, $this->actingAs($ann)->getJson('/workspace/api/events')->assertOk(), 'her calendar');

        $reads = [
            '/workspace/api/notes', '/workspace/api/notes?q='.$note['word'], '/workspace/api/notes?q='.$note['title'], '/workspace/api/notes?section=note&status=active',
            '/workspace/api/tasks', '/workspace/api/tasks?status=open', '/workspace/api/projects',
            '/workspace/api/contacts', '/workspace/api/contacts?q='.$contact['word'], '/workspace/api/contacts?q='.$contact['title'], '/workspace/api/followups',
            '/workspace/api/contacts/identify?email='.$contact['word'].'@example.test',
            '/workspace/api/events', '/workspace/api/calendars', '/workspace/api/mail/messages', '/workspace/api/mail/drafts',
        ];
        foreach ([$bo, $cy] as $other) {
            foreach ($reads as $path) {
                $this->assertNoLeak($items, $this->actingAs($other)->getJson($path)->assertOk(), "$path read by {$other->name}");
            }
            // The id of a private item opens nothing and changes nothing.
            $byId = [
                $this->actingAs($other)->getJson('/workspace/api/contacts/'.$contact['id']),
                $this->actingAs($other)->patchJson('/workspace/api/notes/'.$note['id'], ['body' => 'changed']),
                $this->actingAs($other)->patchJson('/workspace/api/tasks/'.$task['id'], ['title' => 'changed']),
                $this->actingAs($other)->patchJson('/workspace/api/contacts/'.$contact['id'], ['name' => 'changed']),
                $this->actingAs($other)->patchJson('/workspace/api/events/'.$event['id'], ['title' => 'changed']),
            ];
            foreach ($byId as $answer) {
                $answer->assertStatus(404);
                $this->assertNoLeak($items, $answer, "an answer by id to {$other->name}");
            }
        }
        $this->assertSame($note['title'], DB::table('personal_notes')->where('id', $note['id'])->value('title'));
        $this->assertSame($task['title'], DB::table('personal_tasks')->where('id', $task['id'])->value('title'));
        $this->assertSame($contact['title'], DB::table('crm_contacts')->where('id', $contact['id'])->value('name'));
        $this->assertSame($event['title'], DB::table('personal_events')->where('id', $event['id'])->value('title'));

        // Somebody who is not signed in reads nothing.
        $this->signOut();
        foreach ($reads as $path) {
            $answer = $this->getJson($path);
            $answer->assertStatus(401);
            $this->assertNoLeak($items, $answer, "$path read with no sign-in");
        }
    }

    public function test_a_draft_and_a_post_for_me_only_stay_with_their_owner(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $this->sameHousehold($ann, $bo);
        $items = $this->plant($ann, ['draft', 'post']);
        [$draft, $post] = [$items['draft'], $items['post']];
        $draftPath = '/drafts?key='.urlencode($draft['id']);

        // The owner reads both.
        $this->assertShown($draft, $this->actingAs($ann)->getJson($draftPath)->assertOk(), 'her draft');
        $this->assertShown($post, $this->actingAs($ann)->getJson('/posts/feed')->assertOk(), 'her feed');
        $this->assertShown($post, $this->actingAs($ann)->getJson('/posts/'.$post['id'])->assertOk(), 'her post');

        // Bo asks for the same draft key, the list of drafts, the feed and the post by its id.
        $this->actingAs($bo)->getJson($draftPath)->assertOk()->assertExactJson(['draft' => null]);
        $this->actingAs($bo)->getJson('/drafts/list')->assertOk()->assertExactJson(['data' => []]);
        $this->assertNoLeak($items, $this->actingAs($bo)->getJson('/posts/feed')->assertOk(), 'the feed of Bo');
        $this->assertNoLeak($items, $this->actingAs($bo)->getJson('/posts/audiences')->assertOk(), 'the audiences of Bo');
        $shown = $this->actingAs($bo)->getJson('/posts/'.$post['id']);
        $shown->assertStatus(404);
        $this->assertNoLeak($items, $shown, 'the post asked by its id');
        // A reply or a reaction to a post Bo cannot read is refused and tells nothing.
        $this->assertNoLeak($items, $this->actingAs($bo)->postJson('/posts/'.$post['id'].'/replies', ['body' => 'Hello']), 'a reply to the post');
        $this->assertNoLeak($items, $this->actingAs($bo)->postJson('/posts/'.$post['id'].'/react', ['kind' => 'like']), 'a reaction to the post');
        $this->assertNoLeak($items, $this->actingAs($bo)->postJson('/posts/'.$post['id'].'/report', ['reason' => 'I want to read it']), 'a report of the post');
        $this->assertSame(1, DB::table('feed_posts')->count(), 'No reply was stored.');
        $this->assertSame(0, DB::table('feed_reactions')->count());
        $this->assertSame(0, DB::table('feed_reports')->count());

        // The stored draft is sealed. A read of the table, such as a backup, holds no word of it.
        $this->assertNoLeak([$draft], DB::table('personal_drafts')->get()->all(), 'the stored rows of the drafts');

        // Somebody who is not signed in reads nothing.
        $this->signOut();
        foreach ([$draftPath, '/drafts/list', '/posts/feed', '/posts/'.$post['id']] as $path) {
            $answer = $this->getJson($path);
            $answer->assertStatus(401);
            $this->assertNoLeak($items, $answer, "$path read with no sign-in");
        }
    }

    public function test_the_change_feed_holds_ids_only_and_reaches_the_owner_only(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $this->sameHousehold($ann, $bo);
        // Ann saves a private note, task and contact on one of her screens.
        $marks = ['note' => $this->marks('note'), 'task' => $this->marks('task'), 'contact' => $this->marks('contact')];
        $ids = [
            $this->actingAs($ann)->postJson('/workspace/api/notes', ['title' => $marks['note']['title'], 'body' => 'Private: '.$marks['note']['word']])->assertCreated()->json('data.id'),
            $this->actingAs($ann)->postJson('/workspace/api/tasks', ['title' => $marks['task']['title'], 'notes' => 'Private: '.$marks['task']['word']])->assertCreated()->json('data.id'),
            $this->actingAs($ann)->postJson('/workspace/api/contacts', ['name' => $marks['contact']['title'], 'organization' => $marks['contact']['word']])->assertCreated()->json('data.id'),
        ];

        // Her other screens get three rows. A row holds a number, a kind, an id and an act.
        $own = $this->actingAs($ann)->getJson('/workspace/changes?since=0')->assertOk();
        $this->assertEqualsCanonicalizing($ids, array_column($own->json('rows'), 'id'));
        foreach ($own->json('rows') as $row) {
            $this->assertSame(['act', 'id', 'kind', 'seq'], collect(array_keys($row))->sort()->values()->all());
        }
        $this->assertNoLeak($marks, $own, 'the change feed of the owner');
        $this->assertNoLeak($marks, DB::table('person_change_feed')->get()->all(), 'the stored rows of the change feed');

        // Bo gets no row, by any kind.
        foreach (['/workspace/changes?since=0', '/workspace/changes?since=0&kinds=note,task,contact,event', '/workspace/changes'] as $path) {
            $other = $this->actingAs($bo)->getJson($path)->assertOk();
            $this->assertSame([], $other->json('rows'));
            $this->assertSame(0, $other->json('latest'));
            $this->assertNoLeak($marks, $other, "$path read by Bo");
        }

        $this->signOut();
        $this->getJson('/workspace/changes?since=0')->assertStatus(401);
    }
}
