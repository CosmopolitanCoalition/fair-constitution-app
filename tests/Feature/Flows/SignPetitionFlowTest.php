<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\PetitionFlow;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Lane GF5-A: the guided flow `sign-petition` (a resident signs a petition).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide is in the catalogue;
 *   - practice, end to end on the sample petition: the threshold as the engine computes it (5
 *     percent of 100 residents, rounded up: 5), the person's signature through the real F-IND-010
 *     and its gates, a sample resident signing by script, the count meeting the threshold. Then
 *     nothing stays;
 *   - real mode: a person with no residency is told so before the act and refused by the role
 *     gate; a resident of another place is refused by the one gate of a signature (an active
 *     residency in the petition's place), with the reason. No signature is recorded.
 *
 * Runs on the sqlite fixture tables made from the baseline (Concerns/CivicFlowFixture, BaselineTables).
 */
class SignPetitionFlowTest extends TestCase
{
    use CivicFlowFixture;

    private const P = '?mode=practice';

    private const F = '/api/flows/sign-petition/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['petitions', 'petition_signatures', 'referendum_questions', 'election_races']);
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_the_flow_and_its_scenario_are_sound_and_every_line_key_has_its_words(): void
    {
        $catalogue = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_flow_leg.json')), true);
        $def = app(FlowRegistry::class)->get('sign-petition');
        $this->assertNotNull($def);
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $scenario = app(Scenarios::class)->get((string) $def['practice']);
        $this->assertNotNull($scenario);
        $this->assertSame([], app(Scenarios::class)->validate($scenario, $def, app(RehearsalScan::class)));
        foreach (PetitionFlow::KEYS as $key) {
            $this->assertIsString($catalogue[$key] ?? null, 'c_flow_leg.'.$key);
        }
    }

    public function test_practice_signs_a_sample_petition_to_its_threshold_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $what = $this->getJson(self::F.'steps/what'.self::P)->assertOk()->assertJsonPath('practice', true)->json();
        $this->assertTrue($what['may_act'], json_encode($what));
        $this->assertSame('Sample petition for a town library', $this->line($what, 'pt_name')['args']['title']);
        $this->assertSame(['need' => 5, 'count' => 5, 'pct' => '5', 'pop' => 100], $this->line($what, 'pt_rule')['args']);
        $this->assertSame(['have' => 3, 'need' => 5], $what['meter']);
        $this->assertContains('pt_you_may', $this->keys($what));

        $this->postJson(self::F.'next'.self::P, ['from' => 'what'])->assertOk()->assertJsonPath('at', 'public');
        $this->postJson(self::F.'next'.self::P, ['from' => 'public'])->assertOk()->assertJsonPath('at', 'sign');
        $act = $this->postJson(self::F.'acts/sign'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertTrue($act['practice']);
        $this->assertSame('F-IND-010', $act['form']);
        // Work row W-0870: the last sample resident signs, the sample board audits (F-ELB-005), the question goes on the ballot.
        $this->assertSame(['accepted', 'accepted', 'accepted'], array_column($act['others'], 'status'), $this->told($act['others']));
        $this->assertSame(['Sample resident D', 'Sample election board member', 'Sample election board member'], array_column($act['others'], 'by'));
        $this->assertSame('F-ELB-005', $act['others'][1]['form']);
        $this->assertSame(1, $act['others'][2]['attached'], $this->told($act['others']));

        $this->postJson(self::F.'next'.self::P, ['from' => 'sign'])->assertOk()->assertJsonPath('at', 'count');
        $count = $this->getJson(self::F.'steps/count'.self::P)->assertOk()->json();
        $this->assertSame(['have' => 5, 'need' => 5, 'count' => 5], $this->line($count, 'pt_count')['args']);
        // The board's audit and the ballot came right after the threshold (work row W-0870): signing is closed.
        $this->assertContains('pt_status_on_ballot', $this->keys($count));
        $this->assertContains('pt_n_closed', $this->keys($count));
        $this->assertContains('pt_you_signed', $this->keys($count));
        $this->assertContains('pt_public', $this->keys($count));

        // Work row W-0870: after the threshold the practice goes on: the board's audit and the referendum.
        $this->postJson(self::F.'next'.self::P, ['from' => 'count'])->assertOk()->assertJsonPath('at', 'board');
        $board = $this->getJson(self::F.'steps/board'.self::P)->assertOk()->json();
        $this->assertTrue($board['audited'], json_encode($board));
        $this->assertSame(['checked' => 5, 'valid' => 5, 'passed' => true], $board['audit']);
        $this->assertSame(['checked' => 5, 'count' => 5, 'valid' => 5, 'need' => 5], $this->line($board, 'pt_b_audit')['args']);
        $this->assertSame(['status' => 'scheduled', 'threshold' => 'majority', 'on_election' => true], $board['referendum']);
        $this->assertContains('pt_status_on_ballot', $this->keys($board));
        $this->assertContains('pt_b_ref_open', $this->keys($board));
        $this->postJson(self::F.'next'.self::P, ['from' => 'board'])->assertOk()->assertJsonPath('at', 'check');
        $this->putJson(self::F.'answer'.self::P, ['step' => 'check', 'answer' => ['values' => [
            'who' => 'resident', 'secret' => 'open', 'threshold' => 'share', 'back' => 'while-gathering']]])->assertOk()
            ->assertJsonPath('answers.check.right', 4)->assertJsonPath('answers.check.passed', true);
        $this->postJson(self::F.'next'.self::P, ['from' => 'check'])->assertOk()->assertJsonPath('finished', true);
        $this->postJson(self::F.'finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('petitions')->count());
        $this->assertSame(0, DB::table('residency_confirmations')->count());
        $this->assertSame(0, DB::table('referendum_questions')->count());
        $this->assertSame(0, DB::table('election_boards')->count());
    }

    /** Work row W-0870: the move that puts a petition on the ballot is a move of a practice world only. */
    public function test_the_ballot_move_is_refused_outside_a_practice_world(): void
    {
        [$petition] = $this->realPetition();
        $out = app(PetitionFlow::class)->run('petition.ballot', \App\Services\Flows\FlowHolder::person($this->person('Ann')), ['petition_id' => $petition]);
        $this->assertSame('refused', $out['status']);
        $this->assertSame('gathering', DB::table('petitions')->where('id', $petition)->value('status'));
        $this->assertSame(0, DB::table('referendum_questions')->count());
    }

    public function test_real_mode_refuses_a_person_who_does_not_live_in_the_place_with_the_reason(): void
    {
        [$petition, $place] = $this->realPetition();
        $q = '?subject=petition:'.$petition;

        // No residency at all: told before the act, refused by the role gate.
        $this->actingAs($zed = $this->person('Zed'));
        $what = $this->getJson(self::F.'steps/what'.$q)->assertOk()->json();
        $this->assertFalse($what['may_act']);
        $this->assertTrue($what['offer_practice']);
        $this->assertContains('pt_you_no_residency', $this->keys($what));
        $this->assertSame(['have' => 0, 'need' => 5], $what['meter']);
        foreach (['what', 'public'] as $from) {
            $this->postJson(self::F.'next'.$q, ['from' => $from])->assertOk();
        }
        $act = $this->postJson(self::F.'acts/sign'.$q)->assertOk()->json('act');
        $this->assertSame('refused', $act['status']);
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertContains('R-03', $act['who']);

        // A resident of another place holds the role, and the one gate of a signature refuses.
        $other = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $other, 'name' => 'Lakeside', 'slug' => 'lakeside']);
        $yan = $this->person('Yan');
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $yan->id, 'jurisdiction_id' => $other,
            'days_confirmed' => 30, 'confirmed_at' => now(), 'is_active' => true]);
        $this->actingAs($yan);
        foreach (['what', 'public'] as $from) {
            $this->postJson(self::F.'next'.$q, ['from' => $from])->assertOk();
        }
        $act = $this->postJson(self::F.'acts/sign'.$q)->assertOk()->json('act');
        $this->assertSame('refused', $act['status']);
        $this->assertStringContainsString('association', (string) $act['reason']);
        $this->assertSame(0, DB::table('petition_signatures')->count());

        // A resident of the place may start it for real.
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $zed->id, 'jurisdiction_id' => $place,
            'days_confirmed' => 30, 'confirmed_at' => now(), 'is_active' => true]);
        app(\App\Services\RoleService::class)->flush();
        $this->actingAs($zed);
        $this->assertTrue($this->getJson('/api/flows?surface=civic.petition.sign&subject=petition:'.$petition)->assertOk()->json('flows.0.may_act'));
    }

    /** Rulings flow-voice-only-acts and voice-real-civic-act (2026-12-19): a real signature by voice alone. */
    public function test_a_real_signature_is_read_back_and_filed_by_a_clear_spoken_yes_and_a_no_files_nothing(): void
    {
        [$petition, $place] = $this->realPetition();
        $zed = $this->person('Zed');
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $zed->id, 'jurisdiction_id' => $place,
            'days_confirmed' => 30, 'confirmed_at' => now(), 'is_active' => true]);
        app(\App\Services\RoleService::class)->flush();
        $q = '?subject=petition:'.$petition;
        $this->actingAs($zed);
        $this->postJson(self::F.'next'.$q, ['from' => 'what'])->assertOk()->assertJsonPath('at', 'public');
        $carry = null;
        $say = function (string $words) use ($zed, &$carry): array {
            $out = app(\App\Services\Flows\Spoken\SpokenFlows::class)->turn($zed, $words, $carry);
            $carry = $out['carry'];
            $this->assertSame([], $this->reported, $words.': '.json_encode($this->reported));

            return $out;
        };
        $this->assertSame('public', $say('continue the guide')['step']);
        $read = $say('next');
        $this->assertSame(['sign', 'yes', false], [$read['step'], $read['wants'], $read['needs_screen']]);
        $this->assertStringContainsString('This is a real act:', $read['speech']);
        $this->assertStringContainsString('Say yes to file it, or no to stop.', $read['speech']);

        // A no files nothing. The yes after it is a yes to nothing: the act is read back again.
        $no = $say('no');
        $this->assertStringContainsString('Nothing was filed.', $no['speech']);
        $again = $say('yes');
        $this->assertSame(['sign', 'yes'], [$again['step'], $again['wants']]);
        $this->assertStringContainsString('This is a real act:', $again['speech']);
        $this->assertSame(0, DB::table('petition_signatures')->count());
        $this->assertSame(0, DB::table('audit_log')->where('ref', 'F-IND-010')->count());

        $done = $say('yes');
        $this->assertSame('count', $done['step'], $done['speech']);
        $this->assertSame(1, DB::table('petition_signatures')->where('petition_id', $petition)->where('user_id', $zed->id)->count());
        $entry = DB::table('audit_log')->where('ref', 'F-IND-010')->sole();
        $this->assertSame((string) $zed->id, (string) $entry->actor_user_id);
        $this->assertSame('voice', json_decode((string) $entry->payload, true)['_confirmed_by'] ?? null);
        \App\Services\Flows\Spoken\SpokenLexicon::forget();
    }

    /**
     * Ruling voice-mark-public (2026-12-19, work row W-1010): each record keeps and shows how it was confirmed.
     * One signature is filed on a screen and one by a spoken yes. The public record page and the person's own
     * history read both values. A record made before the value was kept reads as unknown.
     */
    public function test_a_signature_on_a_screen_and_one_by_voice_each_show_how_they_were_confirmed(): void
    {
        [$petition, $place] = $this->realPetition();
        $q = '?subject=petition:'.$petition;
        [$zed, $yan] = [$this->person('Zed'), $this->person('Yan')];
        foreach ([$zed, $yan] as $who) {
            DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $who->id, 'jurisdiction_id' => $place,
                'days_confirmed' => 30, 'confirmed_at' => now(), 'is_active' => true]);
        }
        app(\App\Services\RoleService::class)->flush();

        // Yan signs on a screen: the button of the guide.
        $this->actingAs($yan);
        $this->postJson(self::F.'next'.$q, ['from' => 'what'])->assertOk();
        $this->postJson(self::F.'next'.$q, ['from' => 'public'])->assertOk();
        $act = $this->postJson(self::F.'acts/sign'.$q)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));

        // Zed signs by a spoken yes after the read-back.
        $this->actingAs($zed);
        $this->postJson(self::F.'next'.$q, ['from' => 'what'])->assertOk();
        $carry = null;
        foreach (['continue the guide', 'next', 'yes'] as $words) {
            $out = app(\App\Services\Flows\Spoken\SpokenFlows::class)->turn($zed, $words, $carry);
            $carry = $out['carry'];
        }
        \App\Services\Flows\Spoken\SpokenLexicon::forget();
        $this->assertSame(2, DB::table('petition_signatures')->where('petition_id', $petition)->count());

        // An old record: a person's act with no mark.
        $old = app(\App\Services\AuditService::class)->append('petitions', 'petition.signed', ['petition_id' => $petition], 'F-IND-010', (string) $zed->id);

        $seq = fn ($who) => (string) DB::table('audit_log')->where('ref', 'F-IND-010')->where('actor_user_id', $who->id)->orderBy('seq')->value('seq');
        // The public record of each act.
        $shown = fn (string $n) => $this->get('/system/audit-chain?seq='.$n, ['X-Inertia' => 'true'])->assertOk()->json('props.entries.data.0');
        $this->assertSame('screen', $shown($seq($yan))['confirmed_by']);
        $this->assertSame('voice', $shown($seq($zed))['confirmed_by']);
        $this->assertSame('unknown', $shown((string) $old->seq)['confirmed_by']);
        // The page holds no actor and no payload.
        $this->assertSame([], array_intersect(['actor_user_id', 'payload', 'by_person', 'confirmed_mark'], array_keys($shown($seq($zed)))));
        // A record of the system shows no value.
        $this->assertNull($shown((string) DB::table('audit_log')->where('event', 'genesis')->value('seq'))['confirmed_by']);

        // The person's own history.
        $own = fn ($who) => \App\Models\AuditEntry::query()->where('ref', 'F-IND-010')->where('actor_user_id', $who->id)->orderBy('seq')->get()
            ->map(fn ($e) => \App\Http\Controllers\Civic\MyRecordController::entryRow($e)['confirmed_by'])->all();
        $this->assertSame(['screen'], $own($yan));
        $this->assertSame(['voice', 'unknown'], $own($zed));
    }

    /**
     * Work row W-0867, its done-when in the words of the row: typed words to the assistant ("show me how to
     * sign a petition") open the practice flow on the person's screen; in a real run the assistant reads each
     * step and files the form of the step (F-IND-010) with the confirmation card. A typed yes files nothing.
     */
    public function test_typed_words_to_the_assistant_open_the_practice_and_a_real_signature_is_filed_with_the_card(): void
    {
        foreach (['2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_130000_assistant_approvals_carry_a_tool'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        try {
            [$petition, $place] = $this->realPetition();
            $zed = $this->person('Zed');
            DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $zed->id, 'jurisdiction_id' => $place,
                'days_confirmed' => 30, 'confirmed_at' => now(), 'is_active' => true]);
            app(\App\Services\RoleService::class)->flush();
            $this->actingAs($zed);
            $typed = app(\App\Services\Flows\Spoken\TypedGuides::class);
            $say = function (string $words, ?string $guide = null) use ($typed, $zed): array {
                $out = $typed->turn($zed, $words, $guide);
                $this->assertIsArray($out, $words);
                $this->assertSame([], $this->reported, $words.': '.json_encode($this->reported));

                return $out;
            };

            // The practice opens on the person's screen, and the chat reads the first step.
            $show = $say('Show me how to sign a petition.');
            $this->assertSame(['flw_guide', 'sign-petition', '/flows/sign-petition?mode=practice'], [$show['tool'], $show['flow'], $show['open']]);
            $this->assertSame('what', $show['step']);
            $this->assertNotSame('', trim($show['text']));
            $this->assertNull($say('stop', $show['guide'])['guide']);

            // The real run, on the petition the person opened: each step is read, then the act is read back with its card.
            $q = '?subject=petition:'.$petition;
            $this->postJson(self::F.'next'.$q, ['from' => 'what'])->assertOk()->assertJsonPath('at', 'public');
            $public = $say('continue the guide');
            $this->assertSame('public', $public['step']);
            $this->assertNotSame('', trim($public['text']));
            $read = $say('next', $public['guide']);
            $this->assertSame('sign', $read['step']);
            $this->assertStringContainsString('This is a real act:', $read['text']);
            $this->assertSame('approval-pending', $read['denied']);
            $card = $read['approval'];
            $this->assertSame('pending', DB::table('assistant_approvals')->where('id', $card['id'])->value('status'));
            // A typed yes is not the card: nothing is filed.
            $yes = $say('yes', $read['guide']);
            $this->assertSame($card['id'], $yes['approval']['id']);
            $this->assertSame(0, DB::table('petition_signatures')->count());
            $this->assertSame(0, DB::table('audit_log')->where('ref', 'F-IND-010')->count());

            // The person approves the card on the screen. The next typed turn files the form once.
            $this->assertTrue(app(\App\Services\Assistant\Approvals::class)->decide((string) $zed->id, $card['id'], true, 'screen'));
            $after = $say('next', $yes['guide']);
            $this->assertSame(1, DB::table('petition_signatures')->where('petition_id', $petition)->where('user_id', $zed->id)->count());
            $entry = DB::table('audit_log')->where('ref', 'F-IND-010')->sole();
            $this->assertSame((string) $zed->id, (string) $entry->actor_user_id);
            $this->assertSame('screen', json_decode((string) $entry->payload, true)['_confirmed_by'] ?? null);
            $say('next', $after['guide']);
            $this->assertSame(1, DB::table('petition_signatures')->count(), 'the form is filed once');
        } finally {
            \App\Services\Flows\Spoken\SpokenLexicon::forget();
            \Illuminate\Support\Facades\Schema::dropIfExists('assistant_approvals');
        }
    }

    /** @return array{string, string} a real petition gathering signatures, and its place */
    private function realPetition(): array
    {
        $place = (string) Str::uuid();
        $petition = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton', 'slug' => 'riverton']);
        $creator = $this->person('Cora');
        DB::table('petitions')->insert(['id' => $petition, 'creator_user_id' => $creator->id, 'jurisdiction_id' => $place,
            'title' => 'A library for Riverton', 'law_text' => 'Riverton keeps a library.', 'act_type' => 'ordinary',
            'scale' => json_encode([$place]), 'population_basis' => 100, 'threshold_pct' => 5, 'threshold_count' => 5, 'status' => 'gathering']);

        return [$petition, $place];
    }
}
