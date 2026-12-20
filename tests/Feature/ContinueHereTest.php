<?php

namespace Tests\Feature;

use App\Http\Controllers\Dev\ImpersonationController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Continuity\ContinueHere;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Continue here (W-0589): where a person was on one device is offered on another of their devices.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class ContinueHereTest extends TestCase
{
    private const PHONE = 'phone-device-0001';

    private const DESK = 'desk-device-0002';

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
        Schema::dropIfExists('continue_records');
        (require base_path('database/migrations/2026_12_22_110000_create_continue_records.php'))->up();
        Schema::dropIfExists('personal_drafts');
        (require base_path('database/migrations/2026_12_22_140000_create_personal_drafts.php'))->up();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function user(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** One write from a device of this person. Returns the "saved" answer. */
    private function visit(User $u, string $device, string $address, ?array $item = null, string $kind = 'desktop'): bool
    {
        return (bool) $this->actingAs($u)->putJson('/api/continue-here', ['device' => $device, 'device_kind' => $kind, 'address' => $address, 'item' => $item])
            ->assertOk()->json('saved');
    }

    /** What this device of this person is offered, or null. */
    private function offered(User $u, string $device): ?array
    {
        return $this->actingAs($u)->getJson('/api/continue-here?device='.$device)->assertOk()->json('continue');
    }

    public function test_a_record_written_on_one_device_is_offered_on_another_and_not_on_itself(): void
    {
        $ann = $this->user('ann@example.test');
        $this->assertTrue($this->visit($ann, self::PHONE, '/workspace/notes', ['kind' => 'note', 'id' => 12, 'title' => 'Shopping list'], 'phone'));

        $offer = $this->offered($ann, self::DESK);
        $this->assertSame('/workspace/notes', $offer['path']);
        $this->assertSame('/workspace/notes', $offer['href']);
        $this->assertSame(['kind' => 'note', 'id' => '12', 'title' => 'Shopping list'], $offer['item']);
        $this->assertSame('phone', $offer['device_kind']);
        $this->assertSame(self::PHONE, $offer['device']);
        $this->assertNull($this->offered($ann, self::PHONE), 'A device is never offered its own record.');

        // A second visit on the same device replaces its row. The other device then sees the new page.
        $this->travel(1)->minutes();
        $this->assertTrue($this->visit($ann, self::PHONE, '/workspace/tasks', null, 'phone'));
        $this->assertSame(1, DB::table('continue_records')->where('user_id', $ann->id)->count());
        $this->assertSame('/workspace/tasks', $this->offered($ann, self::DESK)['path']);
        $this->assertNull($this->offered($ann, self::DESK)['item']);

        // The desk writes too. Each device is offered the record of the other.
        $this->travel(1)->minutes();
        $this->assertTrue($this->visit($ann, self::DESK, '/workspace/calendar'));
        $this->assertSame('/workspace/calendar', $this->offered($ann, self::PHONE)['path']);
        $this->assertSame('/workspace/tasks', $this->offered($ann, self::DESK)['path']);
    }

    public function test_an_excluded_page_is_never_recorded(): void
    {
        $ann = $this->user('ann@example.test');
        $svc = app(ContinueHere::class);
        $never = [
            '/login', '/login/verify', '/register', '/pair', '/kiosk/enter',
            '/operator', '/operator/login', '/operator/operations', '/node', '/node/health', '/setup/operator',
            '/assistant-keys', '/connections', '/connections/security', '/settings/domains', '/settings/interfaces',
            '/elections/open-ballot', '/elections/ranked-ballot', '/elections/'.Str::uuid().'/ranked-ballot',
            '/display', '/api/continue-here', '/no-such-page', '/%6Cogin', '/elections/ranked-b%61llot', '/workspace/%6Eotes', 'https://example.test/workspace/notes', '//example.test/workspace/notes', 'workspace/notes',
        ];
        foreach ($never as $address) {
            $this->assertFalse($svc->record($ann->id, self::PHONE, 'phone', $address), $address);
        }
        $this->assertFalse($this->visit($ann, self::PHONE, '/login'));
        $this->assertFalse($this->visit($ann, self::PHONE, '/elections/ranked-ballot', ['kind' => 'ballot', 'id' => '1', 'title' => 'First choice: Bo']));
        $this->assertSame(0, DB::table('continue_records')->count());
        $this->assertNull($this->offered($ann, self::DESK));
    }

    public function test_a_secret_never_enters_the_record(): void
    {
        $ann = $this->user('ann@example.test');
        // A query value that looks secret is dropped. A plain one stays.
        $this->assertTrue($this->visit($ann, self::PHONE, '/civic/record?tab=settings&token=tok-4f9a1c77e2&code=123456&next=AbCdEfGhIjKlMnOpQrStUvWxYz012345'));
        $row = DB::table('continue_records')->where('user_id', $ann->id)->first();
        $this->assertSame('/civic/record', $row->path);
        $this->assertSame('tab=settings', $row->query);
        $this->assertSame('/civic/record?tab=settings', $this->offered($ann, self::DESK)['href']);

        // A ballot ranking, a password, a key or an item marked secret is never the item in front.
        $secret = [
            ['kind' => 'ballot', 'id' => '1', 'title' => 'First choice: Bo'],
            ['kind' => 'ranking', 'id' => '1', 'title' => 'Bo, Cy, Di'],
            ['kind' => 'password', 'id' => '1', 'title' => 'hunter2-example'],
            ['kind' => 'api_key', 'id' => '1', 'title' => 'sk-example-000'],
            ['kind' => 'note', 'id' => '1', 'title' => 'PIN 0000', 'secret' => true],
        ];
        $svc = app(ContinueHere::class);
        foreach ($secret as $item) {
            $this->assertNull(ContinueHere::safeItem($item), $item['kind']);
            $this->assertTrue($svc->record($ann->id, self::PHONE, 'phone', '/workspace/notes', $item));
            $row = DB::table('continue_records')->where('user_id', $ann->id)->where('device_id', self::PHONE)->first();
            $this->assertNull($row->item_kind);
            $this->assertNull($row->item_id);
            $this->assertNull($row->item_title);
        }
        $all = json_encode(DB::table('continue_records')->get(['path', 'query', 'item_kind', 'item_id', 'item_title']));
        foreach (['tok-4f9a1c77e2', '123456', 'AbCdEfGh', 'First choice', 'hunter2', 'sk-example', 'PIN 0000'] as $text) {
            $this->assertStringNotContainsString($text, $all);
        }

        // The table is in no copy store, so no other node receives it.
        $this->assertStringNotContainsString('continue_records', (string) file_get_contents(app_path('Services/Replication/ReplicationStores.php')));
    }

    public function test_a_visitor_who_is_not_signed_in_reads_and_writes_nothing(): void
    {
        $this->getJson('/api/continue-here?device='.self::DESK)->assertUnauthorized();
        $this->putJson('/api/continue-here', ['device' => self::DESK, 'address' => '/workspace/notes'])->assertUnauthorized();
        $this->postJson('/api/continue-here/dismiss', ['id' => (string) Str::uuid()])->assertUnauthorized();
        $this->assertSame(0, DB::table('continue_records')->count());
    }

    public function test_another_person_gets_nothing(): void
    {
        $ann = $this->user('ann@example.test');
        $bo = $this->user('bo@example.test');
        $this->assertTrue($this->visit($ann, self::PHONE, '/workspace/notes', ['kind' => 'note', 'id' => '7', 'title' => 'Private note']));

        $this->assertNull($this->offered($bo, self::DESK));
        $this->assertNull($this->offered($bo, self::PHONE), 'The same device name under another person reads nothing.');
        $id = DB::table('continue_records')->where('user_id', $ann->id)->value('id');
        $this->assertFalse($this->actingAs($bo)->postJson('/api/continue-here/dismiss', ['id' => $id])->assertOk()->json('dismissed'));
        $this->assertSame($id, $this->offered($ann, self::DESK)['id'], 'Another person cannot dismiss the offer.');

        // An operator who views the app as Ann reads and writes nothing in Ann's record.
        $this->actingAs($ann)->withSession([ImpersonationController::SESSION_KEY => $bo->id])
            ->getJson('/api/continue-here?device='.self::DESK)->assertOk()->assertJsonPath('continue', null);
        $this->actingAs($ann)->withSession([ImpersonationController::SESSION_KEY => $bo->id])
            ->putJson('/api/continue-here', ['device' => self::DESK, 'address' => '/workspace/tasks'])->assertOk()->assertJsonPath('saved', false);
        $this->assertSame(1, DB::table('continue_records')->count());

        // The removal of an account removes its records.
        $this->assertSame(1, app(ContinueHere::class)->forget($ann->id));
        $this->assertSame(0, DB::table('continue_records')->count());
    }

    public function test_dismiss_hides_the_offer_until_the_person_goes_somewhere_else(): void
    {
        $ann = $this->user('ann@example.test');
        $this->visit($ann, self::PHONE, '/workspace/notes');
        $offer = $this->offered($ann, self::DESK);
        $this->assertNotNull($offer);

        $this->assertTrue($this->actingAs($ann)->postJson('/api/continue-here/dismiss', ['id' => $offer['id']])->assertOk()->json('dismissed'));
        $this->assertNull($this->offered($ann, self::DESK));

        // The phone stays on the same page: the offer stays hidden.
        $this->travel(1)->minutes();
        $this->visit($ann, self::PHONE, '/workspace/notes');
        $this->assertNull($this->offered($ann, self::DESK));

        // The phone opens another page: that is a new offer.
        $this->travel(1)->minutes();
        $this->visit($ann, self::PHONE, '/workspace/tasks');
        $this->assertSame('/workspace/tasks', $this->offered($ann, self::DESK)['path']);
    }

    public function test_a_record_older_than_twelve_hours_is_not_offered_and_is_removed_at_the_next_write(): void
    {
        $ann = $this->user('ann@example.test');
        $this->visit($ann, self::PHONE, '/workspace/notes');
        $this->travel(11)->hours();
        $this->assertNotNull($this->offered($ann, self::DESK));
        $this->travel(2)->hours();
        $this->assertNull($this->offered($ann, self::DESK));

        $this->visit($ann, self::DESK, '/workspace/tasks');
        $this->assertSame([self::DESK], DB::table('continue_records')->where('user_id', $ann->id)->pluck('device_id')->all());
    }

    /**
     * W-0589 done-when: a note opened and edited on one device is offered on a second device with
     * the same page, the same item and the open draft. The draft text stays in the draft store; the
     * continue record names the draft by its key and time only.
     */
    public function test_a_note_in_edit_is_offered_on_another_device_with_its_page_item_and_draft(): void
    {
        $ann = $this->user('ann@example.test');
        $note = (string) Str::uuid();
        // Device one: the Notes page with the note open for edit, and the unsaved edit saved as a draft.
        $this->assertTrue($this->visit($ann, self::PHONE, '/workspace/notes', ['kind' => 'note', 'id' => $note, 'title' => 'Garden plan'], 'phone'));
        $this->actingAs($ann)->putJson('/drafts', ['key' => 'note:'.$note, 'text' => 'Plant beans in May', 'fields' => ['title' => 'Garden plan v2']])
            ->assertOk()->assertJsonPath('saved', true);

        // Device two: the Continue card gets the page, the item and the draft.
        $offer = $this->offered($ann, self::DESK);
        $this->assertSame('/workspace/notes', $offer['href']);
        $this->assertSame(['kind' => 'note', 'id' => $note, 'title' => 'Garden plan'], $offer['item']);
        $this->assertSame('note:'.$note, $offer['draft']['key']);
        $this->assertNotEmpty($offer['draft']['at']);
        $this->assertStringNotContainsString('Plant beans', json_encode($offer), 'The draft text is never in the continue record.');
        $this->assertStringNotContainsString('Plant beans', json_encode(DB::table('continue_records')->get()));

        // Open on device two reads the draft text from the draft store.
        $this->actingAs($ann)->getJson('/drafts?key='.urlencode('note:'.$note))->assertOk()
            ->assertJsonPath('draft.text', 'Plant beans in May')->assertJsonPath('draft.fields.title', 'Garden plan v2');

        // The edit is saved and the draft removed: the offer keeps the item and names no draft.
        $this->actingAs($ann)->deleteJson('/drafts?key='.urlencode('note:'.$note))->assertOk();
        $this->assertNull($this->offered($ann, self::DESK)['draft']);
        // Another person never sees Ann's draft through the record or the store.
        $bo = $this->user('bo@example.test');
        $this->assertNull($this->offered($bo, self::DESK));
        $this->actingAs($bo)->getJson('/drafts?key='.urlencode('note:'.$note))->assertOk()->assertJsonPath('draft', null);
    }
}
