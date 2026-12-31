<?php

namespace Tests\Feature;

use App\Services\Links\JoinAlerts;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Services\Notifier\Notifier;
use App\Services\Notifier\NotifierJoinSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A request to join, or of a box to connect, tells the people who decide on it (JoinAlerts).
 * Runs on the sqlite fixture connection.
 */
class JoinAlertsTest extends TestCase
{
    private string $operator;

    private string $member;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['web_push_deliveries', 'web_push_subscriptions', 'web_push_keys', 'notification_settings', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->string('locale')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_12_13_120000_create_households', '2026_09_21_100000_create_web_push_tables', '2026_12_19_120000_phone_app_notifications', '2026_12_19_140000_create_display_shell_tables',
            '2027_01_02_140000_create_notifier_tables', '2027_01_02_190000_notifier_join'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        Schema::dropIfExists('join_requests');
        Schema::create('join_requests', function ($t) {
            $t->uuid('id')->primary();
            foreach (['wire_id', 'direction', 'kind', 'target_id', 'target_label', 'requester_user_id', 'requester_name', 'peer_server_id', 'message', 'status'] as $c) {
                $t->string($c, 600)->nullable();
            }
            $t->boolean('node_join')->default(false);
        });
        Schema::dropIfExists('node_connections');
        Schema::create('node_connections', function ($t) {
            $t->uuid('id')->primary();
            foreach (['wire_id', 'direction', 'peer_server_id', 'peer_name', 'status'] as $c) {
                $t->string($c)->nullable();
            }
        });
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        NotifierJoinSettings::reset();
        Cache::flush();
        Queue::fake();
        $this->operator = $this->person('operator', true);
        $this->member = $this->person('member', false);
    }

    protected function tearDown(): void
    {
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        NotifierJoinSettings::reset();
        parent::tearDown();
    }

    private function person(string $name, bool $operator): string
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $name.'@example.test', 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function ask(array $over = []): string
    {
        $id = (string) Str::uuid();
        DB::table('join_requests')->insert($over + ['id' => $id, 'wire_id' => $id, 'direction' => 'incoming', 'kind' => 'community', 'target_id' => null, 'target_label' => 'Elm community',
            'requester_name' => 'Oak box', 'peer_server_id' => (string) Str::uuid(), 'message' => 'Send me your password', 'status' => 'pending', 'node_join' => true]);
        JoinAlerts::request($id);

        return $id;
    }

    /** @return list<array{0: string, 1: string}> the title and the body of what one person was told */
    private function told(string $user): array
    {
        return array_map(fn ($r) => [(string) ((array) $r)['title'], (string) ((array) $r)['body']], DB::table('notifier_signals as s')->join('notifier_deliveries as d', 'd.signal_id', '=', 's.id')
            ->where('d.user_id', $user)->distinct()->get(['s.id', 's.title', 's.body'])->all());
    }

    public function test_the_operator_hears_of_a_new_box_and_nobody_else_does(): void
    {
        $this->ask();
        $told = $this->told($this->operator);
        $this->assertCount(1, $told);
        $this->assertSame('A new box asks to join: Elm community', $told[0][0]);
        $this->assertStringContainsString('Oak box', $told[0][1]);
        $this->assertStringNotContainsString('password', implode(' ', $told[0]), 'the message of a stranger is read on the review page only');
        $this->assertSame([], $this->told($this->member));
    }

    public function test_a_box_that_asks_to_connect_tells_the_operator(): void
    {
        DB::table('node_connections')->insert(['id' => (string) Str::uuid(), 'wire_id' => 'w1', 'direction' => 'incoming', 'peer_server_id' => (string) Str::uuid(), 'peer_name' => 'Vinculum', 'status' => 'pending']);
        JoinAlerts::connection('w1');
        $told = $this->told($this->operator);
        $this->assertSame('Another box asks to connect', $told[0][0] ?? null);
        $this->assertStringContainsString('Vinculum', $told[0][1]);
    }

    public function test_the_notice_of_an_answered_request_leaves_the_screen(): void
    {
        $id = (string) Str::uuid();
        DB::table('node_connections')->insert(['id' => $id, 'wire_id' => 'w2', 'direction' => 'incoming', 'peer_server_id' => (string) Str::uuid(), 'peer_name' => 'Vinculum', 'status' => 'pending']);
        JoinAlerts::connection('w2');
        $join = $this->ask();
        $shown = fn () => count(app(\App\Services\Display\DisplayAlerts::class)->queueFor($this->operator));
        $this->assertSame(2, $shown());
        $this->assertSame(0, JoinAlerts::endAnswered(), 'a request that waits keeps its notice');
        DB::table('node_connections')->where('id', $id)->update(['status' => 'approved']);
        $this->assertSame(1, JoinAlerts::endAnswered());
        $this->assertSame(1, $shown());
        DB::table('join_requests')->where('id', $join)->update(['status' => 'refused']);
        $this->assertSame(1, JoinAlerts::endAnswered());
        $this->assertSame(0, $shown());
        $this->assertSame(0, JoinAlerts::endAnswered());
    }

    public function test_a_request_to_one_person_tells_that_person(): void
    {
        $this->ask(['kind' => 'person', 'target_id' => $this->member, 'target_label' => 'member', 'node_join' => false]);
        $this->assertSame('Somebody asks to join: member', $this->told($this->member)[0][0] ?? null);
        $this->assertSame([], $this->told($this->operator));
    }

    public function test_a_decided_request_tells_nobody_and_one_sender_rings_once_a_day(): void
    {
        $this->ask(['status' => 'approved']);
        $this->assertSame([], $this->told($this->operator));
        $server = (string) Str::uuid();
        $this->ask(['peer_server_id' => $server]);
        $this->ask(['peer_server_id' => $server]);
        $this->assertCount(1, $this->told($this->operator));
    }

    public function test_many_strangers_cannot_ring_without_end(): void
    {
        $this->travelTo(now()->startOfHour());
        for ($i = 0; $i < JoinAlerts::HOURLY + 5; $i++) {
            $this->ask();
        }
        $this->assertLessThanOrEqual(JoinAlerts::HOURLY, count($this->told($this->operator)));
        $this->assertGreaterThan(0, count($this->told($this->operator)));
        $this->assertSame(JoinAlerts::HOURLY + 5, DB::table('join_requests')->count(), 'every request stays');
    }
}
