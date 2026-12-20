<?php

namespace Tests\Feature;

use App\Domain\Engine\ConfirmedBy;
use App\Domain\Engine\ConstitutionalEngine;
use App\Http\Controllers\Civic\MyRecordController;
use App\Models\AuditEntry;
use App\Models\LegislatureMember;
use App\Services\Assistant\Approvals;
use App\Services\Display\SpeakerGate;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\ChamberFixture;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Work row W-1080: a caller sets the confirmation levels voice print and other biometric.
 *
 * A spoken yes whose voice matched the stored voice print of the person is recorded as
 * voice_print. A spoken yes with no match, or after a newer voice of another person, stays
 * voice. A request approved with a passkey whose device checked the person is recorded as
 * biometric. Each act is a real filing through the engine; the level is read the way the record
 * page reads it (MyRecordController::entryRow).
 *
 * Runs on the sqlite fixture connection, like VotesAndBodiesRulingsTest. The match of the voice
 * itself (VoicePrints::closest) is pinned in PeopleAtScreenTest; here the room loop's proposal is
 * handed to SpeakerGate::heard as the speaker route does.
 */
class ConfirmationLevelsTest extends TestCase
{
    use ChamberFixture;
    use CivicFlowFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['legislature_sessions', 'session_attendance', 'bills', 'bill_versions', 'motions',
            'chamber_votes', 'chamber_vote_tallies', 'vote_casts', 'committee_meetings', 'committee_reports',
            'chamber_vote_proposals', 'clock_timers']);
        Schema::dropIfExists('committee_attendance');
        Schema::create('committee_attendance', function (\Illuminate\Database\Schema\Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('committee_id');
            $t->uuid('member_id');
            $t->date('present_on');
            $t->timestampTz('created_at')->nullable();
            $t->unique(['committee_id', 'member_id', 'present_on']);
        });
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('committee_attendance');
        $this->dropCivic();
        parent::tearDown();
    }

    /** The level of the newest record of a person, as the record page shows it. */
    private function levelOnTheRecordPage(LegislatureMember $member): ?string
    {
        $entry = AuditEntry::query()->where('actor_user_id', (string) $member->user_id)->where('ref', 'F-LEG-002')->orderByDesc('seq')->firstOrFail();

        return MyRecordController::entryRow($entry)['confirmed_by'];
    }

    public function test_a_spoken_yes_with_a_matched_voice_print_and_a_passkey_with_a_device_check_are_recorded_at_their_levels(): void
    {
        [$floor, $members] = $this->chamber(present: []);
        [$committee] = $this->committee($floor, $members, ['ann', 'bo', 'cy', 'di', 'eve']);
        $engine = app(ConstitutionalEngine::class);
        $gate = app(SpeakerGate::class);
        $household = (string) Str::uuid();
        $mark = fn (string $name) => fn () => $engine->file('F-LEG-002', $this->userOf($members[$name]), ['committee_id' => $committee]);

        // Ann's voice is matched strongly at the display. Her spoken yes files at the level voice_print.
        $ann = (string) $members['ann']->user_id;
        $gate->heard($household, ['user_id' => $ann, 'name' => 'Ann', 'strength' => 'strong'], 'private');
        $this->assertTrue($gate->matched($ann));
        ConfirmedBy::spoken($gate->matched($ann), $mark('ann'));
        $this->assertSame(ConfirmedBy::VOICE_PRINT, $this->levelOnTheRecordPage($members['ann']));

        // Bo's voice is matched weakly: his spoken yes stays voice.
        $bo = (string) $members['bo']->user_id;
        $gate->heard($household, ['user_id' => $bo, 'name' => 'Bo', 'strength' => 'weak'], 'private');
        $this->assertFalse($gate->matched($bo));
        ConfirmedBy::spoken($gate->matched($bo), $mark('bo'));
        $this->assertSame(ConfirmedBy::VOICE, $this->levelOnTheRecordPage($members['bo']));

        // A newer voice of another person was heard after Ann's match: a yes now is not Ann's voice print.
        $this->assertFalse($gate->matched($ann));

        // Cy approves a request with a passkey whose device checked him: the approval records bio, the act is biometric.
        $this->assertSame(ConfirmedBy::BIOMETRIC, ConfirmedBy::forApproval(Approvals::VIA_BIOMETRIC));
        ConfirmedBy::by(ConfirmedBy::forApproval(Approvals::VIA_BIOMETRIC), $mark('cy'));
        $this->assertSame(ConfirmedBy::BIOMETRIC, $this->levelOnTheRecordPage($members['cy']));

        // A request approved by voice with no match stays voice; on a screen it is screen.
        $this->assertSame(ConfirmedBy::VOICE, ConfirmedBy::forApproval('voice', false));
        $this->assertSame(ConfirmedBy::VOICE_PRINT, ConfirmedBy::forApproval('voice', true));
        $this->assertSame(ConfirmedBy::SCREEN, ConfirmedBy::forApproval('screen', true));
        $this->assertNull(ConfirmedBy::forApproval(null));

        // The three records hold their marks; nothing else in the chain names a level.
        $this->assertSame(3, DB::table('audit_log')->where('ref', 'F-LEG-002')->where('payload', 'like', '%_confirmed_by%')->count());
    }
}
