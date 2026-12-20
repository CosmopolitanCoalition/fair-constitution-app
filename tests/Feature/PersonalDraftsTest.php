<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Drafts\DraftRules;
use App\Services\Drafts\Drafts;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0592 - drafts follow the person; ballot rankings and secrets never do.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class PersonalDraftsTest extends TestCase
{
    private const CONVERSATION = '0b9d4c1e-5a3f-4e7b-9c2d-1f6a8e0b7c55';

    /** Every kind that is never kept as a draft. */
    private const DENIED = ['ballot', 'ranking', 'vote', 'password', 'passkey', 'pin', 'key', 'token', 'secret', 'credential'];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('personal_drafts');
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
        (require base_path('database/migrations/2026_12_22_140000_create_personal_drafts.php'))->up();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function path(string $key): string
    {
        return '/drafts?key='.urlencode($key);
    }

    /** Ends the signed-in session, so the next request is a new session. */
    private function newSession(): void
    {
        $this->flushSession();
        app('auth')->forgetGuards();
    }

    public function test_a_draft_saved_in_one_session_is_read_in_another_session_of_the_same_person_only(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $key = 'message:'.self::CONVERSATION;

        $this->actingAs($ann)->putJson('/drafts', ['key' => $key, 'text' => 'See you at the market on Friday'])->assertOk()->assertJson(['saved' => true]);
        $this->actingAs($ann)->putJson('/drafts', ['key' => 'mail:new', 'text' => 'Dear all', 'fields' => ['to' => 'cy@example.test', 'subject' => 'Friday']])->assertOk();

        // A second session of the same person reads both drafts.
        $this->newSession();
        $draft = $this->actingAs($ann)->getJson($this->path($key))->assertOk()->json('draft');
        $this->assertSame('See you at the market on Friday', $draft['text']);
        $this->assertSame($key, $draft['key']);
        $mail = $this->actingAs($ann)->getJson($this->path('mail:new'))->assertOk()->json('draft');
        $this->assertSame(['to' => 'cy@example.test', 'subject' => 'Friday'], $mail['fields']);
        $this->assertEqualsCanonicalizing([$key, 'mail:new'], array_column($this->actingAs($ann)->getJson('/drafts/list')->assertOk()->json('data'), 'key'));

        // Another person reads nothing, lists nothing and removes nothing of Ann's.
        $this->newSession();
        $this->actingAs($bo)->getJson($this->path($key))->assertOk()->assertJsonPath('draft', null);
        $this->assertSame([], $this->actingAs($bo)->getJson('/drafts/list')->assertOk()->json('data'));
        $this->actingAs($bo)->deleteJson($this->path($key))->assertOk();
        $this->assertSame(2, DB::table('personal_drafts')->where('user_id', $ann->id)->count());

        // A person who is not signed in gets nothing.
        $this->newSession();
        $this->getJson($this->path($key))->assertUnauthorized();
        $this->putJson('/drafts', ['key' => $key, 'text' => 'x'])->assertUnauthorized();

        // The text is sealed on the node. A row sealed for Ann does not open for Bo.
        $row = DB::table('personal_drafts')->where('user_id', $ann->id)->where('draft_key', $key)->first();
        $this->assertStringNotContainsString('market', (string) $row->sealed);
        DB::table('personal_drafts')->where('id', $row->id)->update(['user_id' => $bo->id]);
        $this->assertNull(app(Drafts::class)->read($bo->id, $key));
    }

    public function test_a_send_or_a_discard_removes_the_draft_and_an_empty_text_keeps_nothing(): void
    {
        $ann = $this->person('ann@example.test');
        $drafts = app(Drafts::class);

        $this->actingAs($ann)->putJson('/drafts', ['key' => 'post:new', 'text' => 'A post about the garden', 'fields' => ['audience' => 'me:']])->assertOk();
        $this->assertNotNull($drafts->read($ann->id, 'post:new'));
        // The page calls this after the post is sent, and for "throw this draft away".
        $this->actingAs($ann)->deleteJson($this->path('post:new'))->assertOk()->assertJson(['removed' => true]);
        $this->actingAs($ann)->getJson($this->path('post:new'))->assertOk()->assertJsonPath('draft', null);
        $this->assertSame(0, DB::table('personal_drafts')->count());

        // A text that is emptied removes the draft. An empty text makes no row.
        $this->actingAs($ann)->putJson('/drafts', ['key' => 'post:new', 'text' => 'again'])->assertOk()->assertJson(['saved' => true]);
        $this->actingAs($ann)->putJson('/drafts', ['key' => 'post:new', 'text' => ''])->assertOk()->assertJson(['saved' => false]);
        $this->actingAs($ann)->putJson('/drafts', ['key' => 'mail:new', 'text' => '   ', 'fields' => ['to' => '', 'subject' => '']])->assertOk()->assertJson(['saved' => false]);
        $this->assertSame(0, DB::table('personal_drafts')->count());

        // Saving the same key again changes the one row. Deleting the account's drafts removes all of them.
        $drafts->save($ann->id, 'post:new', 'one');
        $drafts->save($ann->id, 'post:new', 'two');
        $drafts->save($ann->id, 'mail:new', 'three');
        $this->assertSame(2, DB::table('personal_drafts')->where('user_id', $ann->id)->count());
        $this->assertSame('two', $drafts->read($ann->id, 'post:new')['text']);
        $drafts->forgetPerson($ann->id);
        $this->assertSame(0, DB::table('personal_drafts')->count());
    }

    public function test_a_ballot_a_ranking_and_every_kind_of_secret_is_refused_and_never_stored(): void
    {
        $ann = $this->person('ann@example.test');
        $drafts = app(Drafts::class);

        foreach (self::DENIED as $kind) {
            // As the kind of the draft, over the web.
            $this->actingAs($ann)->putJson('/drafts', ['key' => "$kind:new", 'text' => '1, 2, 3'])
                ->assertStatus(422)->assertJson(['denied' => true, 'message' => DraftRules::DENIED_MESSAGE]);
            // As the target, as a field name, and in other spellings, at the one class every caller goes through.
            foreach (["message:$kind", "post:reply:$kind", 'mail:'.strtoupper($kind), "post:my_$kind"] as $key) {
                $result = $drafts->save($ann->id, $key, 'text');
                $this->assertFalse($result['saved'], $key);
                $this->assertTrue($result['denied'], $key);
                $this->assertNull($drafts->read($ann->id, $key), $key);
            }
            foreach ([$kind, "new_$kind", 'the'.ucfirst($kind)] as $field) {
                $result = $drafts->save($ann->id, 'post:new', 'text', [$field => 'value']);
                $this->assertFalse($result['saved'], $field);
                $this->assertTrue($result['denied'], $field);
            }
        }
        foreach (['apiKey', 'api_key', 'pass_word', 'access-token', 'ranked', 'votes', 'passcode'] as $name) {
            $this->assertTrue(DraftRules::nameDenied($name), $name);
        }
        // A refused field over the web gives the same clear answer.
        $this->actingAs($ann)->putJson('/drafts', ['key' => 'mail:new', 'text' => 'hello', 'fields' => ['to' => 'cy@example.test', 'password' => 'value']])
            ->assertStatus(422)->assertJson(['denied' => true]);
        $this->actingAs($ann)->getJson($this->path('ballot:new'))->assertOk()->assertJsonPath('draft', null);
        $this->assertSame(0, DB::table('personal_drafts')->count(), 'No refused draft reached the table.');

        // Plain names that only look close are kept. A kind that is not in the list is refused without the secret message.
        foreach (['opinion', 'keyboard', 'subject', 'audience'] as $name) {
            $this->assertFalse(DraftRules::nameDenied($name), $name);
        }
        $this->actingAs($ann)->putJson('/drafts', ['key' => 'recipe:new', 'text' => 'x'])->assertStatus(422)->assertJson(['denied' => false]);
        $this->assertSame(0, DB::table('personal_drafts')->count());
    }

    public function test_the_size_and_count_limits_hold_and_old_drafts_are_removed(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $drafts = app(Drafts::class);

        // Size: the text, the number of fields and the length of one field.
        $this->actingAs($ann)->putJson('/drafts', ['key' => 'post:new', 'text' => str_repeat('a', DraftRules::MAX_TEXT_BYTES + 1)])->assertStatus(422)->assertJson(['denied' => false]);
        $this->assertTrue($drafts->save($ann->id, 'post:new', str_repeat('a', DraftRules::MAX_TEXT_BYTES))['saved']);
        $many = [];
        for ($i = 0; $i <= DraftRules::MAX_FIELDS; $i++) {
            $many["part_$i"] = 'x';
        }
        $this->assertFalse($drafts->save($ann->id, 'mail:new', 'text', $many)['saved']);
        $this->assertFalse($drafts->save($ann->id, 'mail:new', 'text', ['subject' => str_repeat('s', DraftRules::MAX_FIELD_CHARS + 1)])['saved']);
        $this->assertFalse($drafts->save($ann->id, 'mail:new', 'text', ['subject' => ['a list']])['saved']);
        $this->assertFalse($drafts->save($ann->id, 'post:'.str_repeat('t', 65), 'text')['saved']);
        $this->assertNull($drafts->read($ann->id, 'mail:new'));
        $drafts->forget($ann->id, 'post:new');

        // Count: the oldest draft goes when a new one passes the limit. Another person's drafts stay.
        $drafts->save($bo->id, 'post:new', 'Bo keeps this');
        for ($i = 0; $i <= DraftRules::MAX_PER_PERSON; $i++) {
            $this->travel(1)->seconds();
            $this->assertTrue($drafts->save($ann->id, "message:c$i", "text $i")['saved']);
        }
        $this->assertSame(DraftRules::MAX_PER_PERSON, DB::table('personal_drafts')->where('user_id', $ann->id)->count());
        $this->assertNull($drafts->read($ann->id, 'message:c0'));
        $this->assertSame('text 1', $drafts->read($ann->id, 'message:c1')['text']);
        $this->assertSame('text '.DraftRules::MAX_PER_PERSON, $drafts->read($ann->id, 'message:c'.DraftRules::MAX_PER_PERSON)['text']);
        $this->assertCount(DraftRules::MAX_PER_PERSON, $drafts->keys($ann->id));
        $this->assertSame('Bo keeps this', $drafts->read($bo->id, 'post:new')['text']);

        // Age: after the keep time a draft is not given, and the daily pass removes the rows.
        $this->travel(DraftRules::KEEP_DAYS - 1)->days();
        $drafts->save($bo->id, 'mail:new', 'a newer mail');
        $this->travel(2)->days();
        $this->assertSame([], $drafts->keys($ann->id));
        $this->assertNull($drafts->read($bo->id, 'post:new'));
        $this->assertSame('a newer mail', $drafts->read($bo->id, 'mail:new')['text']);
        $this->assertSame(DraftRules::MAX_PER_PERSON, $drafts->removeOld());
        $this->assertSame(1, DB::table('personal_drafts')->count());
    }
}
