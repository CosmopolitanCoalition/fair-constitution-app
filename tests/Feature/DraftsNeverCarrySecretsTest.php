<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Personal\ChangeFeed;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0592 done-when: a draft message started on one device is found on a second device. A ballot
 * ranking and a key value typed on one device are on no second device, in no change feed row and
 * in no continue record. The three stores of "what follows the person" are checked together.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class DraftsNeverCarrySecretsTest extends TestCase
{
    private const PHONE = 'phone-device-0001';

    private const DESK = 'desk-device-0002';

    /** The ranking a person starts on a ballot. It must never be stored anywhere. */
    private const RANKING = 'First choice Rivera, second choice Okafor';

    /** A key value a person types in a key field. A plain test value, not a real key. */
    private const KEY_VALUE = 'test-value-not-a-real-key-7731';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['personal_drafts', 'continue_records', 'person_change_feed', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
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
        foreach (['2026_12_22_110000_create_continue_records', '2026_12_22_120000_create_person_change_feed', '2026_12_22_140000_create_personal_drafts'] as $m) {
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

    /** Every row of the three stores that follow a person, as one text. */
    private function everythingThatFollows(): string
    {
        return json_encode([
            DB::table('personal_drafts')->get(),
            DB::table('continue_records')->get(),
            DB::table('person_change_feed')->get(),
        ], JSON_UNESCAPED_UNICODE);
    }

    public function test_a_draft_follows_the_person_and_a_ballot_ranking_and_a_key_value_never_do(): void
    {
        $ann = $this->person('ann@example.test');
        $conversation = (string) Str::uuid();
        $ballot = (string) Str::uuid();

        // Device one: a draft message. Device two finds it.
        $this->actingAs($ann)->putJson('/drafts', ['key' => 'message:'.$conversation, 'text' => 'See you at six'])->assertOk()->assertJsonPath('saved', true);
        $this->actingAs($ann)->getJson('/drafts?key='.urlencode('message:'.$conversation))->assertOk()->assertJsonPath('draft.text', 'See you at six');

        // Device one: a ballot ranking, in every shape a page could try to keep it.
        $this->actingAs($ann)->putJson('/drafts', ['key' => 'ballot:'.$ballot, 'text' => self::RANKING])->assertStatus(422)->assertJsonPath('denied', true);
        $this->actingAs($ann)->putJson('/drafts', ['key' => 'message:'.$conversation, 'text' => 'x', 'fields' => ['ranking' => self::RANKING]])->assertStatus(422)->assertJsonPath('denied', true);
        $this->actingAs($ann)->putJson('/api/continue-here', ['device' => self::PHONE, 'address' => '/elections/'.$ballot.'/ranked-ballot',
            'item' => ['kind' => 'ballot', 'id' => $ballot, 'title' => self::RANKING]])->assertOk()->assertJsonPath('saved', false);
        $this->actingAs($ann)->putJson('/api/continue-here', ['device' => self::PHONE, 'address' => '/workspace/notes',
            'item' => ['kind' => 'ranking', 'id' => '1', 'title' => self::RANKING]])->assertOk()->assertJsonPath('saved', true);

        // Device one: a key value, typed into a draft field, a page address and a page item.
        $this->actingAs($ann)->putJson('/drafts', ['key' => 'mail:new', 'text' => 'hello', 'fields' => ['api_key' => self::KEY_VALUE]])->assertStatus(422)->assertJsonPath('denied', true);
        $this->actingAs($ann)->putJson('/drafts', ['key' => 'mail:new', 'text' => 'hello', 'fields' => ['token' => self::KEY_VALUE]])->assertStatus(422);
        $this->actingAs($ann)->putJson('/api/continue-here', ['device' => self::PHONE, 'address' => '/assistant-keys'])->assertOk()->assertJsonPath('saved', false);
        $this->travel(1)->minutes();
        $this->actingAs($ann)->putJson('/api/continue-here', ['device' => self::PHONE, 'address' => '/workspace/notes?view=list&key='.self::KEY_VALUE,
            'item' => ['kind' => 'note', 'id' => '5', 'title' => self::KEY_VALUE, 'secret' => true]])->assertOk()->assertJsonPath('saved', true);

        // The change feed refuses a ballot or a key kind outright.
        $feed = app(ChangeFeed::class);
        $this->assertFalse($feed->record($ann->id, 'ballot', $ballot, 'added'));
        $this->assertFalse($feed->record($ann->id, 'key', null, 'added'));

        // Device two: the draft message is there; nothing of the ranking or the key value is.
        $this->assertSame(['message:'.$conversation], array_column($this->actingAs($ann)->getJson('/drafts/list')->assertOk()->json('data'), 'key'));
        $this->actingAs($ann)->getJson('/drafts?key='.urlencode('ballot:'.$ballot))->assertOk()->assertJsonPath('draft', null);
        $this->actingAs($ann)->getJson('/drafts?key=mail:new')->assertOk()->assertJsonPath('draft', null);
        $offer = $this->actingAs($ann)->getJson('/api/continue-here?device='.self::DESK)->assertOk()->json('continue');
        $this->assertSame('/workspace/notes?view=list', $offer['href']);
        $this->assertNull($offer['item'], 'An item marked secret is never the item in front.');
        $changes = $this->actingAs($ann)->getJson('/workspace/changes?since=0')->assertOk()->json();
        $this->assertSame([], $changes['rows']);

        // And no store that follows the person holds either value, in any column.
        $all = $this->everythingThatFollows();
        $this->assertStringNotContainsString('Rivera', $all);
        $this->assertStringNotContainsString(self::KEY_VALUE, $all);
        $this->assertSame(0, DB::table('continue_records')->where('item_kind', 'like', '%rank%')->count());
        $this->assertSame(0, DB::table('person_change_feed')->count());
    }
}
