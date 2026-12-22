<?php

namespace Tests\Feature\Flows;

use App\Models\User;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowRuns;
use App\Services\Residency\ResidentVerification;
use App\Services\RoleService;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LivePgConnection;
use Tests\TestCase;

/**
 * Work row W-0869: the confirmed end of the guided flow become-resident, on PostgreSQL.
 *
 * On the live box inside a rolled-back transaction: the instant rule confirms a home through
 * PostGIS (ResidencyService::declareHome, then the confirmation of the place and its ancestors).
 *
 *   - the instant rule: a verified person with no residency walks the flow in real mode. The act
 *     files F-IND-003 and the home is confirmed at once. The last screen says the home is
 *     confirmed and lists every place the person is now a resident of, and R-03 is derived;
 *   - the check-in rule: a person with no verification walks the same flow. The home waits, and the
 *     last screen says how many check-in days remain.
 */
class BecomeResidentLiveTest extends TestCase
{
    use LivePgConnection;

    private const LIVE_CONNECTION = 'pgsql_become_resident_live';

    private const FLOW = '/api/flows/become-resident/';

    public function test_the_instant_rule_ends_with_the_home_confirmed_r03_and_the_list_of_places(): void
    {
        $this->onLivePg(function (): void {
            [$place, $name] = $this->place();
            $proofs = ResidentVerification::acceptedProofs();
            $this->assertNotSame([], $proofs, 'the box accepts a proof');
            $user = User::factory()->create();
            DB::table('users')->where('id', $user->id)->update(['identity_verified_at' => now(), 'identity_verified_via' => $proofs[0]]);
            $user->refresh();
            app(RoleService::class)->flush();
            $this->assertNotContains('R-03', app(RoleService::class)->rolesFor($user), 'no residency before the flow');
            $this->actingAs($user);

            $rule = $this->getJson(self::FLOW.'steps/rule')->assertOk()->json();
            $this->assertTrue($rule['instant']);
            $this->assertContains('res_rule_instant', array_column($rule['lines'], 'key'));

            $acts = $this->walk(['place' => ['jurisdiction_id' => $place, 'name' => $name], 'consent' => ['value' => 'yes']]);
            $this->assertSame('accepted', $acts['declare']['status'] ?? null, json_encode($acts));
            $this->assertTrue($acts['declare']['confirmed']);

            $home = $this->getJson(self::FLOW.'steps/home')->assertOk()->json();
            $this->assertSame('confirmed', $home['state'], json_encode($home));
            $keys = array_column($home['lines'], 'key');
            $this->assertContains('res_home_confirmed', $keys);
            $this->assertContains('res_home_rights', $keys);
            $chain = collect($home['lines'])->firstWhere('key', 'res_home_chain');
            $this->assertNotNull($chain, 'the list of places is shown');
            $this->assertStringContainsString($name, (string) $chain['args']['places']);
            $active = DB::table('residency_confirmations')->where('user_id', $user->id)->where('is_active', true)->count();
            $this->assertSame(min(12, $active), count(explode(', ', (string) $chain['args']['places'])), 'every place of the confirmation, up to the screen limit');

            app(RoleService::class)->flush();
            $this->assertContains('R-03', app(RoleService::class)->rolesFor($user->fresh()), 'R-03 is derived from the confirmed home');
        });
    }

    public function test_the_check_in_rule_says_how_many_days_remain(): void
    {
        // The wait rule: a box that verifies residents (the default confirms a declared home at once).
        config(['cga.residency_verification' => 'owner']);
        $this->onLivePg(function (): void {
            [$place, $name] = $this->place();
            $user = User::factory()->create();
            DB::table('users')->where('id', $user->id)->update(['identity_verified_at' => null, 'identity_verified_via' => null]);
            $user->refresh();
            $this->actingAs($user);

            $rule = $this->getJson(self::FLOW.'steps/rule')->assertOk()->json();
            $this->assertFalse($rule['instant']);

            $acts = $this->walk(['place' => ['jurisdiction_id' => $place, 'name' => $name], 'consent' => ['value' => 'yes']]);
            $this->assertSame('accepted', $acts['declare']['status'] ?? null, json_encode($acts));
            $this->assertFalse($acts['declare']['confirmed']);

            $home = $this->getJson(self::FLOW.'steps/home')->assertOk()->json();
            $this->assertSame('waiting', $home['state']);
            $waiting = collect($home['lines'])->firstWhere('key', 'res_home_waiting')['args'];
            $left = collect($home['lines'])->firstWhere('key', 'res_home_days_left');
            $this->assertNotNull($left, 'the screen says how many days remain');
            $this->assertSame(max(0, $waiting['window'] - $waiting['days']), $left['args']['n']);
            $this->assertNotContains('R-03', app(RoleService::class)->rolesFor($user->fresh()));
        });
    }

    /**
     * A place of the box with a parent, read with a bounded query (the ETL paradigm: no planet-wide
     * scan; the first match ends the read).
     *
     * @return array{0: string, 1: string}
     */
    private function place(): array
    {
        $row = DB::table('jurisdictions')->whereNull('deleted_at')->whereNotNull('parent_id')->where('adm_level', 2)->limit(1)->first(['id', 'name']);
        if ($row === null) {
            $this->markTestSkipped('The live box holds no place with a parent.');
        }

        return [(string) $row->id, (string) $row->name];
    }

    /** Walks the flow in real mode from its first step to its end. Answers the act records by step. */
    private function walk(array $answers): array
    {
        $def = app(FlowRegistry::class)->get('become-resident');
        $kinds = array_column($def['steps'], 'kind', 'id');
        $at = (string) $def['steps'][0]['id'];
        $acts = [];
        for ($i = 0; $i < 30; $i++) {
            if (array_key_exists($at, $answers)) {
                $this->putJson(self::FLOW.'answer', ['step' => $at, 'answer' => $answers[$at]])->assertOk();
            }
            if ($kinds[$at] === 'act') {
                $acts[$at] = $this->postJson(self::FLOW.'acts/'.$at)->assertOk()->json('act');
            }
            if ($kinds[$at] === 'check' || $at === 'home' || $at === 'not-declared') {
                return $acts;
            }
            $next = $this->postJson(self::FLOW.'next', ['from' => $at])->assertOk()->json();
            if (($next['finished'] ?? false) === true) {
                return $acts;
            }
            $at = (string) $next['at'];
        }

        return $acts;
    }

    private function onLivePg(callable $body): void
    {
        $this->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, \App\Http\Middleware\RedirectIfSetupIncomplete::class]);
        $conn = $this->livePg(self::LIVE_CONNECTION);
        $original = DB::getDefaultConnection();
        DB::setDefaultConnection(self::LIVE_CONNECTION);
        FlowRuns::forget();
        if (! FlowRuns::available()) {
            DB::setDefaultConnection($original);
            FlowRuns::forget();
            $this->markTestSkipped('The live box has not run its database update: it holds no table flow_runs.');
        }
        app(RoleService::class)->flush();
        $conn->beginTransaction();

        try {
            $body();
        } finally {
            while ($conn->transactionLevel() > 0) {
                $conn->rollBack();
            }
            DB::setDefaultConnection($original);
            FlowRuns::forget();
            app(RoleService::class)->flush();
        }
    }
}
