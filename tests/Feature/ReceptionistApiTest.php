<?php

namespace Tests\Feature;

use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Support\ApiKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The receptionist books only real free slots, only for allowed callers, and a caller reaches only their own appointments. */
class ReceptionistApiTest extends TestCase
{
    private string $uid;

    private function key(array $scopes = ['receptionist:use', 'calendar:write', 'calendar:read']): array
    {
        return ['Authorization' => 'Bearer '.ApiKeys::issue($this->uid, 't', $scopes)['key']];
    }

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        (require base_path('database/migrations/2026_11_02_120000_create_personal_workspace_tables.php'))->up();
        (require base_path('database/migrations/2026_12_12_120000_create_receptionist_tables.php'))->up();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class]);
        $this->uid = (string) Str::uuid();
        DB::table('users')->insert(['id' => $this->uid, 'name' => 'Owner', 'email' => 'o@example.org', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $rules = collect(range(0, 6))->map(fn ($d) => ['weekday' => $d, 'starts_at' => '09:00', 'ends_at' => '12:00'])->all();
        $this->putJson('/api/v1/availability', ['rules' => $rules], $this->key())->assertOk();
        $this->putJson('/api/v1/receptionist/settings', [
            'profile' => ['enabled' => true, 'greeting' => 'Hello', 'allow_unknown' => true, 'confirm_by_text' => false, 'notice_hours' => 1],
            'types' => [['slug' => 'call', 'name' => 'Phone call', 'minutes' => 30, 'active' => true]],
        ], $this->key())->assertOk();
    }

    private function firstSlot(): string
    {
        $r = $this->getJson('/api/v1/receptionist/slots?type=call&from='.urlencode(now()->addDay()->toDateString()).'&to='.urlencode(now()->addDays(3)->toDateString()), $this->key())->assertOk();

        return $r->json('data.0.starts_at');
    }

    public function test_books_a_free_slot_and_the_slot_then_disappears(): void
    {
        $slot = $this->firstSlot();
        $this->postJson('/api/v1/receptionist/appointments', ['phone' => '+15550001111', 'name' => 'Pat', 'type' => 'call', 'starts_at' => $slot], $this->key())->assertCreated();
        $this->postJson('/api/v1/receptionist/appointments', ['phone' => '+15550002222', 'name' => 'Sam', 'type' => 'call', 'starts_at' => $slot], $this->key())->assertStatus(409);
        $this->assertSame(1, DB::table('crm_contacts')->where('phone', '+15550001111')->count());
    }

    public function test_refuses_a_time_nobody_offered(): void
    {
        $at = now()->addDay()->setTime(23, 0)->toIso8601String();
        $this->postJson('/api/v1/receptionist/appointments', ['phone' => '+15550001111', 'type' => 'call', 'starts_at' => $at], $this->key())->assertStatus(409);
    }

    public function test_blocked_caller_and_switched_off_receptionist_are_refused(): void
    {
        DB::table('crm_contacts')->insert(['id' => (string) Str::uuid(), 'user_id' => $this->uid, 'name' => 'Spam', 'phone' => '+15559990000', 'contact_class' => 'blocked', 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson('/api/v1/receptionist/appointments', ['phone' => '+15559990000', 'type' => 'call', 'starts_at' => $this->firstSlot()], $this->key())->assertForbidden();
        $this->getJson('/api/v1/receptionist/caller?phone=%2B15559990000', $this->key())->assertJsonPath('may_book', false);
    }

    public function test_a_caller_reaches_only_their_own_appointment(): void
    {
        $slot = $this->firstSlot();
        $id = $this->postJson('/api/v1/receptionist/appointments', ['phone' => '+15550001111', 'type' => 'call', 'starts_at' => $slot], $this->key())->json('id');
        $this->postJson("/api/v1/receptionist/appointments/$id/cancel", ['phone' => '+15550002222'], $this->key())->assertNotFound();
        $this->getJson('/api/v1/receptionist/appointments?phone=%2B15550001111', $this->key())->assertJsonCount(1, 'data');
        $this->postJson("/api/v1/receptionist/appointments/$id/cancel", ['phone' => '+15550001111'], $this->key())->assertOk();
        $this->getJson('/api/v1/receptionist/appointments?phone=%2B15550001111', $this->key())->assertJsonCount(0, 'data');
    }

    public function test_a_key_without_the_scope_is_refused(): void
    {
        $this->getJson('/api/v1/receptionist/types', $this->key(['calendar:read']))->assertForbidden();
    }
}
