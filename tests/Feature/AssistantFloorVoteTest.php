<?php

namespace Tests\Feature;

use App\Models\ChamberVote;
use App\Models\User;
use App\Services\Assistant\Approvals;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Forms\FormTools;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\ChamberFixture;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Work row W-0904: the assistant files a floor vote (F-LEG-004) against the real handler, by typed
 * words and by voice.
 *
 * Runs on the sqlite fixture connection (Concerns/CivicFlowFixture). What runs for real: the form
 * engine with its role gate over the real seat rows, the floor vote handler, the chamber vote
 * service, the one permission check of the assistant, the approval card, the spoken read-back and
 * the page route POST /votes/{vote}/cast. The audit append is the sqlite twin of the fixture.
 */
class AssistantFloorVoteTest extends TestCase
{
    use ChamberFixture;
    use CivicFlowFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['legislature_sessions', 'session_attendance', 'bills', 'bill_versions', 'motions',
            'chamber_votes', 'chamber_vote_tallies', 'vote_casts', 'committee_meetings', 'committee_reports']);
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The fixture stands in the permission check of the assistant. This test runs the real one.
        $this->app->forgetInstance(AssistantAccess::class);
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    /** One tool call of the assistant, through the one permission check. */
    private function tool(string $uid, array $args): array
    {
        $m = new \ReflectionMethod(AssistantService::class, 'runTool');

        return $m->invoke(app(AssistantService::class), $uid, FormTools::FILE_TOOL, $args, 'model');
    }

    /** The cast of one member on the vote, without the columns that differ by person and by time. */
    private function castRow(string $vote, string $member): ?array
    {
        $row = DB::table('vote_casts')->where('vote_id', $vote)->where('member_id', $member)->first();
        if ($row === null) {
            return null;
        }
        $row = (array) $row;
        $published = $row['public_record_id'] !== null;
        unset($row['id'], $row['member_id'], $row['public_record_id'], $row['cast_at']);

        return $row + ['published' => $published];
    }

    /**
     * The record entries of the floor vote filings, oldest first: [actor, rejected, how it was confirmed].
     * The entry of the same form that marks the voter present is left out.
     */
    private function filings(): array
    {
        return DB::table('audit_log')->where('ref', 'F-LEG-004')->where(fn ($q) => $q->where('event', 'vote.cast')->orWhere('rejected', true))->orderBy('seq')->get()
            ->map(fn ($e) => [(string) $e->actor_user_id, (bool) $e->rejected, json_decode((string) $e->payload, true)['_confirmed_by'] ?? null])->all();
    }

    public function test_a_member_votes_by_typed_words_and_the_row_is_equal_to_the_row_of_the_page(): void
    {
        [$vote, $members] = $this->chamber(present: []);
        $ann = $this->userOf($members['ann']);
        $bo = $this->userOf($members['bo']);
        $values = ['vote_id' => (string) $vote->id, 'value' => 'no', 'explanation' => 'The cost is too high.'];

        // The assistant: a card first. Nothing is cast before the yes.
        $asked = $this->tool($ann->id, ['form_id' => 'F-LEG-004', 'values' => $values]);
        $this->assertSame('approval-pending', $asked['denied'], (string) $asked['text']);
        $this->assertSame('high', $asked['approval']['risk']);
        $this->assertStringContainsString('Form: Floor Vote (F-LEG-004)', (string) $asked['approval']['detail']);
        $this->assertStringContainsString('Your vote: no', (string) $asked['approval']['detail']);
        $this->assertSame(0, DB::table('vote_casts')->count());

        $id = (string) DB::table('assistant_approvals')->where('user_id', $ann->id)->where('status', 'pending')->value('id');
        $this->assertTrue(app(Approvals::class)->decide($ann->id, $id, true, 'screen'));
        $ran = (string) app(AssistantService::class)->runApproved($ann->id, $id);
        $this->assertStringContainsString('Filed: Floor Vote', $ran, $this->told(['said' => $ran]));
        $this->assertNull(app(AssistantService::class)->runApproved($ann->id, $id), 'An approved card files once.');

        // The page: the same vote by another member, through the route the session page posts to.
        $this->actingAs($bo)->post('/votes/'.$vote->id.'/cast', ['value' => 'no', 'explanation' => 'The cost is too high.'])->assertRedirect();

        $byAssistant = $this->castRow((string) $vote->id, (string) $members['ann']->id);
        $byPage = $this->castRow((string) $vote->id, (string) $members['bo']->id);
        $this->assertNotNull($byAssistant, $this->told([]));
        $this->assertNotNull($byPage, $this->told([]));
        $this->assertSame($byPage, $byAssistant, 'The row of the assistant is equal to the row of the page.');
        $this->assertSame(['no', 'F-LEG-004', true], [$byAssistant['value'], $byAssistant['cast_via_form'], $byAssistant['published']]);
        $this->assertSame(2, DB::table('vote_casts')->count());
        // Both were confirmed on a screen, and the record says so.
        $this->assertSame([[$ann->id, false, 'screen'], [$bo->id, false, 'screen']], $this->filings());
        $this->assertSame(ChamberVote::STATUS_OPEN, $vote->fresh()->status);
    }

    public function test_a_member_votes_by_voice_after_the_read_back_and_one_spoken_yes_files_it_once(): void
    {
        [$vote, $members] = $this->chamber(present: []);
        $cy = $this->userOf($members['cy']);
        $this->tool($cy->id, ['form_id' => 'F-LEG-004', 'values' => ['vote_id' => (string) $vote->id, 'value' => 'abstain']]);
        $approvals = app(Approvals::class);
        $id = (string) DB::table('assistant_approvals')->where('user_id', $cy->id)->value('id');

        // A yes before the read-back answers nothing.
        $this->assertNull($approvals->spoken($cy->id, 'yes', 'key-one'));
        // The box reads the vote back. It says the form and the vote. It says no id.
        $read = (string) $approvals->spoken($cy->id, 'approve', 'key-one');
        $this->assertStringContainsString('Form: Floor Vote.', $read);
        $this->assertStringContainsString('Your vote: abstain', $read);
        $this->assertStringEndsWith('Shall I do it?', $read);
        $this->assertStringNotContainsString((string) $vote->id, $read);
        $this->assertSame(0, DB::table('vote_casts')->count(), 'The read-back casts nothing.');
        // Words that are not a clear yes, and a yes through another voice key, cast nothing.
        foreach ([['okay', 'key-one'], ['yes', 'key-two']] as [$words, $key]) {
            $this->assertNull($approvals->spoken($cy->id, $words, $key));
        }
        $this->assertSame(0, DB::table('vote_casts')->count());

        // The spoken yes of the same key files the vote, once, with the mark of a voice confirmation.
        $this->assertSame('Approved.', $approvals->spoken($cy->id, 'Yes.', 'key-one'));
        $ran = (string) app(AssistantService::class)->runApproved($cy->id, $id);
        $this->assertStringContainsString('Filed: Floor Vote', $ran, $this->told(['said' => $ran]));
        $this->assertNull($approvals->spoken($cy->id, 'yes', 'key-one'));
        $this->assertNull(app(AssistantService::class)->runApproved($cy->id, $id));
        $row = $this->castRow((string) $vote->id, (string) $members['cy']->id);
        $this->assertSame(['abstain', 'F-LEG-004', true], [$row['value'], $row['cast_via_form'], $row['published']]);
        $this->assertSame(1, DB::table('vote_casts')->count());
        $this->assertSame([[$cy->id, false, 'voice']], $this->filings());
    }

    public function test_a_spoken_no_casts_nothing_and_a_person_who_is_not_a_member_is_refused(): void
    {
        [$vote, $members] = $this->chamber(present: []);
        $di = $this->userOf($members['di']);
        $values = ['vote_id' => (string) $vote->id, 'value' => 'yes'];
        $this->tool($di->id, ['form_id' => 'F-LEG-004', 'values' => $values]);
        $approvals = app(Approvals::class);
        $approvals->spoken($di->id, 'approve', 'key-one');
        $this->assertSame('Rejected.', $approvals->spoken($di->id, 'no', 'key-one'));
        $this->assertSame(0, DB::table('vote_casts')->count());
        $this->assertSame([], $this->filings());

        // A person with no seat: the card can be made, and the form engine refuses the filing. The refusal is in the record.
        $zed = $this->person('Zed');
        $this->assertInstanceOf(User::class, $zed);
        $this->tool($zed->id, ['form_id' => 'F-LEG-004', 'values' => $values]);
        $id = (string) DB::table('assistant_approvals')->where('user_id', $zed->id)->where('status', 'pending')->value('id');
        $this->assertTrue($approvals->decide($zed->id, $id, true, 'screen'));
        $ran = (string) app(AssistantService::class)->runApproved($zed->id, $id);
        $this->assertStringContainsString('Floor Vote was refused.', $ran, $this->told(['said' => $ran]));
        $this->assertStringContainsString('Nothing was filed.', $ran);
        $this->assertSame(0, DB::table('vote_casts')->count());
        $this->assertSame([[$zed->id, true, 'screen']], $this->filings());
    }
}
