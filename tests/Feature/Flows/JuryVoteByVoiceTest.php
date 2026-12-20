<?php

namespace Tests\Feature\Flows;

use App\Models\User;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Spoken\SpokenFlows;
use App\Services\Flows\Spoken\SpokenLexicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\CourtRoomFixture;
use Tests\TestCase;

/**
 * Work row W-0971: a seated juror with no screen records the vote on the verdict by voice, in the
 * jury-service guide.
 *
 *   - the juror starts the guide by voice; the run takes the case of the jury the juror sits on
 *     (the offer rule `jury-vote`, OfferFacts), as no link names it;
 *   - the vote is heard as a sealed turn and said back in a private turn; the act is read back in a
 *     private turn; a clear spoken yes records it once;
 *   - the card on the juror's screen names the act and not the vote; the chain keeps that the juror
 *     voted and not how;
 *   - a spoken no records nothing; a changed vote replaces the juror's one vote.
 *
 * Runs on the sqlite fixture connection (Concerns/CourtRoomFixture). What runs for real: the spoken
 * runner, the flow runs, the owner of acts, the court room guide and the one owner of jury votes
 * (JuryVotes), the approval card. The audit append is the sqlite twin of the fixture.
 */
class JuryVoteByVoiceTest extends TestCase
{
    use CourtRoomFixture;

    private ?string $carry = null;

    private User $bea;

    private string $case;

    private string $jury;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('assistant_approvals');
        $this->bootCourtRoom();
        (require base_path('database/migrations/2026_12_09_120000_create_assistant_approvals_table.php'))->up();
        (require base_path('database/migrations/2026_12_13_130000_assistant_approvals_carry_a_tool.php'))->up();
        (require base_path('database/migrations/2026_12_23_160000_assistant_approvals_carry_a_seal.php'))->up();
        // No training is published on this box: the gate asks nothing of a juror.
        DB::table('education_modules')->delete();
        DB::table('education_tracks')->delete();

        [$this->case, $place] = $this->realCourt('deliberation', 'criminal');
        $this->jury = (string) Str::uuid();
        DB::table('juries')->insert(['id' => $this->jury, 'case_id' => $this->case, 'pool_size' => 3, 'eligible_jurisdiction_id' => $place, 'seats' => 2,
            'alternates' => 0, 'draw_seed' => 'seed', 'status' => 'empaneled']);
        DB::table('cases')->where('id', $this->case)->update(['jury_id' => $this->jury, 'jury_entitled' => true, 'jury_waived' => false]);
        foreach (['Bea', 'Cal'] as $i => $name) {
            $u = $this->person($name);
            $this->resident($u, $place);
            DB::table('jury_members')->insert(['id' => (string) Str::uuid(), 'jury_id' => $this->jury, 'user_id' => $u->id, 'seat_kind' => 'juror',
                'seat_no' => $i + 1, 'screening_status' => 'empaneled']);
            if ($name === 'Bea') {
                $this->bea = $u;
            }
        }
        $this->carry = null;
    }

    protected function tearDown(): void
    {
        SpokenLexicon::forget();
        Schema::dropIfExists('assistant_approvals');
        $this->dropCivic();
        parent::tearDown();
    }

    /** One spoken turn of Bea, with the token of the turn before, as the voice loop sends it. */
    private function hear(string $words): array
    {
        $out = app(SpokenFlows::class)->turn($this->bea, $words, $this->carry);
        $this->carry = $out['carry'];
        $this->assertSame([], $this->reported, $words.': '.json_encode($this->reported));
        $this->assertSame('flow', $out['mode'], $words);

        return $out;
    }

    /** Walks by voice to the vote step: "next" on a step that tells, "no" to each screening question, "yes" to the screening act. */
    private function toTheVote(): array
    {
        $out = $this->hear('Start the jury service guide.');
        for ($i = 0; $i < 40 && $out['step'] !== 'vote'; $i++) {
            $out = $this->hear(match ($out['wants']) {
                'option' => 'no',
                'yes' => 'yes',
                default => 'next',
            });
        }
        $this->assertSame('vote', $out['step'], $out['speech']);

        return $out;
    }

    /** The cards of the vote act, oldest first. The screening act of the walk has its own card. */
    private function castCards(): \Illuminate\Support\Collection
    {
        return DB::table('assistant_approvals')->where('user_id', $this->bea->id)->where('title', 'like', '%Record my vote%')->orderBy('created_at')->orderBy('id')->get();
    }

    private function votes(): array
    {
        return DB::table('jury_votes')->where('jury_id', $this->jury)->get(['user_id', 'outcome'])->map(fn ($v) => [(string) $v->user_id, (string) $v->outcome])->all();
    }

    public function test_the_flow_is_sound_and_the_run_takes_the_case_of_the_juror(): void
    {
        $def = app(FlowRegistry::class)->get('jury-service');
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $this->assertTrue(collect($def['steps'])->firstWhere('id', 'vote')['private']);
        $this->assertTrue(collect($def['steps'])->firstWhere('id', 'cast')['private']);

        $this->hear('Start the jury service guide.');
        $run = DB::table('flow_runs')->where('flow_id', 'jury-service')->where('mode', 'real')->sole();
        $this->assertSame('case:'.$this->case, (string) $run->subject_ref);
    }

    public function test_a_seated_juror_records_the_vote_by_voice_once_and_the_record_keeps_that_she_voted_and_not_how(): void
    {
        $ask = $this->toTheVote();
        // The question of the vote takes the answer as a sealed turn: the loop writes down no words.
        $this->assertTrue($ask['sealed'], $ask['speech']);
        $chose = $this->hear('Guilty');
        // The vote is said back in a private turn, and the act is read back in the same private turn.
        $this->assertSame(['cast', 'yes', true], [$chose['step'], $chose['wants'], $chose['private']], $chose['speech']);
        $this->assertStringContainsString('Guilty', $chose['speech']);
        $this->assertStringContainsString('Record my vote', $chose['speech']);
        $this->assertSame([], $this->votes(), 'the read-back records nothing');

        // The card on the screen names the act and not the vote.
        $this->assertCount(1, $this->castCards());
        $card = $this->castCards()->first();
        $this->assertSame(['flow', 'high', 'pending'], [$card->kind, $card->risk, $card->status]);
        $this->assertStringNotContainsStringIgnoringCase('guilty', (string) $card->title.' '.$card->detail);

        // "Okay" is not a yes. A repeat is a private turn too.
        $this->assertSame('cast', $this->hear('okay')['step']);
        $this->assertSame([], $this->votes());
        $this->assertTrue($this->hear('repeat')['private']);

        // A clear yes records the vote once.
        $done = $this->hear('Yes.');
        $this->assertNotSame('cast', $done['step'], $done['speech']);
        $this->assertSame([[(string) $this->bea->id, 'guilty']], $this->votes());
        $this->assertCount(1, $this->castCards(), 'a repeat makes no second card');
        $this->assertSame(['approved', 'voice'], [$this->castCards()->first()->status, $this->castCards()->first()->decided_via]);
        $this->hear('yes');
        $this->assertCount(1, $this->votes(), 'the vote is recorded once');

        // The chain keeps that a juror voted and how many have voted. It never keeps the vote.
        $kept = DB::table('audit_log')->where('event', 'jury.vote_recorded')->get();
        $this->assertCount(1, $kept);
        $this->assertSame(['case_id', 'jury_id', 'seated', 'votes_cast'], collect(json_decode((string) $kept[0]->payload, true))->keys()->sort()->values()->all());
        $this->assertSame([1, 2], [json_decode((string) $kept[0]->payload, true)['votes_cast'], json_decode((string) $kept[0]->payload, true)['seated']]);
        foreach (DB::table('audit_log')->get() as $e) {
            $this->assertStringNotContainsStringIgnoringCase('guilty', (string) $e->payload, (string) $e->event);
        }
        foreach (DB::table('assistant_approvals')->get() as $a) {
            $this->assertStringNotContainsStringIgnoringCase('guilty', (string) $a->title.' '.$a->detail.' '.$a->result);
        }
        $this->assertSame(0, DB::table('verdicts')->count(), 'one of two jurors voted: no verdict');
    }

    public function test_a_spoken_no_records_nothing_and_a_changed_vote_replaces_the_one_vote(): void
    {
        $this->toTheVote();
        $this->hear('Guilty');
        $no = $this->hear('no');
        $this->assertSame('cast', $no['step'], $no['speech']);
        $this->assertSame([], $this->votes());
        $this->assertSame(['rejected', 'voice'], [$this->castCards()->first()->status, $this->castCards()->first()->decided_via]);

        // The read-back again, and a yes.
        $again = $this->hear('repeat');
        $this->assertTrue($again['private']);
        $this->hear('yes');
        $this->assertSame([[(string) $this->bea->id, 'guilty']], $this->votes());

        // The juror changes the vote: the guide starts again and the new vote replaces the old one.
        $out = $this->hear('start again');
        for ($i = 0; $i < 40 && $out['step'] !== 'vote'; $i++) {
            $out = $this->hear(match ($out['wants']) {
                'option' => 'no',
                'yes' => 'yes',
                default => 'next',
            });
        }
        $this->assertSame('vote', $out['step'], $out['speech']);
        $read = $this->hear('Not guilty');
        $this->assertSame(['cast', true], [$read['step'], $read['private']]);
        $this->assertStringContainsString('Not guilty', $read['speech']);
        $this->hear('yes');
        $this->assertSame([[(string) $this->bea->id, 'not_guilty']], $this->votes());
        $this->assertSame(2, DB::table('audit_log')->where('event', 'jury.vote_recorded')->count());

        // The other juror votes the same on the page path (the one owner): the jury agrees and the app records the verdict.
        $cal = User::query()->where('name', 'Cal')->sole();
        $member = \App\Models\JuryMember::query()->where('user_id', $cal->id)->sole();
        $out = app(\App\Services\Judiciary\JuryVotes::class)->cast($member, $cal, 'not_guilty');
        $this->assertSame([true, 'not_guilty'], [$out['decided'], $out['outcome']]);
    }
}
