<?php

namespace App\Services\Flows;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Engine\TrainingRequired;
use App\Domain\Forms\FormRegistry;
use App\Services\Assistant\SpokenTasks;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use App\Support\Words;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF1: the act steps of a guided flow.
 *
 * A form act files a REAL form through ConstitutionalEngine::file with every gate intact (role,
 * training, closed layer, handover, validator). The engine's answer comes back in plain words:
 * accepted, or refused with the reason, the citation and the roles that may file it. A refused
 * filing writes the same rejected chain row the page would (the engine does that itself).
 *
 * A service act calls one method on the allow-list below, never an arbitrary class.
 *
 * Once and only once: the act of a step is claimed under a row lock before it runs. An accepted act
 * of the current pass answers its kept record to a reload or a second press and never files again.
 * A refused act may be tried again (the person changed an answer). A claim older than
 * CLAIM_SECONDS is stale (the process died) and may be taken again: the escape hatch.
 *
 * Practice mode (lane GF2): a run in practice mode performs the SAME act through the SAME gates
 * inside a Rehearsal (Practice/Rehearsal.php: one transaction that always rolls back, every
 * out-of-transaction effect held) and keeps the same answer, marked practice, in the practice run
 * only. Each practice request first builds the flow's scenario (Practice/Scenarios.php) and replays
 * the run's earlier accepted practice acts, so the made-up world carries from screen to screen
 * without ever being saved. A form whose code has an effect a rehearsal cannot hold
 * (Practice/RehearsalScan.php) is never rehearsed: the step answers that practice is not available.
 *
 * Kept practice reads (lane GF2b). Building the sample world is the cost of a practice request. A
 * read of a service that sees only the sample world (`sample_only`) gives the same answer for the
 * same world, so its answer is kept for READ_SECONDS under a key of everything the world is made
 * from: the run, its pass, the flow and scenario files, the acts replayed before the step with
 * their payloads, the answers the scripted moves read, and the answers the service reads
 * (`reads_answers`). One rehearsal answers every read of the same world at once: a read that
 * misses also answers the other read steps of its world, and an accepted act answers the reads of
 * the screens after it, in the act's own rehearsal. An ACT is never answered from a kept value:
 * every act runs the engine and its gates again. A kept value is an answer the person's own run
 * was already given; it holds no row and it ends with its time or with any change of the key.
 */
class FlowActs
{
    /**
     * The service allow-list: id => writes (an act) or reads (an info step), and the payload keys
     * it takes.
     *
     * @var array<string, array{writes: bool, fields: list<string>}>
     */
    public const SERVICES = [
        'tasks.add' => ['writes' => true, 'fields' => ['title', 'day']],
        'tasks.read' => ['writes' => false, 'fields' => []],
        // Lane GF3-A (Civic/ChamberVoteGuide, Civic/CourtHearingGuide). The reads take the run's subject.
        // `sample_only`: in practice the read sees only the sample world, so its answer may be kept
        // (lane GF2b); `reads_answers` names the steps whose answers the read uses. tasks.read also
        // reads the person's real list, so it is never kept.
        'chamber.floor' => ['writes' => false, 'fields' => [], 'sample_only' => true, 'reads_answers' => ['branch']],
        'chamber.quorum' => ['writes' => false, 'fields' => [], 'sample_only' => true, 'reads_answers' => ['branch']],
        'chamber.threshold' => ['writes' => false, 'fields' => [], 'sample_only' => true, 'reads_answers' => ['branch']],
        'chamber.result' => ['writes' => false, 'fields' => [], 'sample_only' => true, 'reads_answers' => ['branch']],
        // Lane B1 (ruling floor-vote-closing): a practice move only. The closing time of the sample vote
        // passes and the sample Speaker closes the vote (F-SPK-012). Refused outside a rehearsal.
        'chamber.closing' => ['writes' => true, 'fields' => ['vote_id'], 'class' => Civic\ChamberClosing::class, 'forms' => ['F-SPK-012']],
        'court.docket' => ['writes' => false, 'fields' => [], 'sample_only' => true, 'reads_answers' => []],
        // Lane GF3-B: the civic services of the ranked-ballot and board-chair-vote flows. `class`
        // runs them; `forms` names the engine forms a service files, so practice scans them too.
        'ballot.race' => ['writes' => false, 'fields' => [], 'class' => Civic\BallotFlow::class, 'sample_only' => true, 'reads_answers' => ['which']],
        'ballot.races' => ['writes' => false, 'fields' => [], 'class' => Civic\BallotFlow::class, 'sample_only' => true, 'reads_answers' => []],
        'ballot.tally' => ['writes' => true, 'fields' => ['race_id'], 'class' => Civic\BallotFlow::class],
        'board.seats' => ['writes' => false, 'fields' => [], 'class' => Civic\BoardFlow::class, 'sample_only' => true, 'reads_answers' => []],
        'board.open' => ['writes' => true, 'fields' => ['organization_id'], 'class' => Civic\BoardFlow::class, 'forms' => ['F-ORG-010']],
        'board.cast' => ['writes' => true, 'fields' => ['organization_id', 'rankings'], 'class' => Civic\BoardFlow::class, 'forms' => ['F-ORG-010']],
        'board.result' => ['writes' => false, 'fields' => [], 'class' => Civic\BoardFlow::class, 'sample_only' => true, 'reads_answers' => []],
        // Lane GF5-B: the citizen path (Civic/ResidencyGuide, Civic/CandidacyGuide, Civic/AdvocateGuide).
        'resident.rule' => ['writes' => false, 'fields' => [], 'class' => Civic\ResidencyGuide::class],
        'resident.places' => ['writes' => false, 'fields' => [], 'class' => Civic\ResidencyGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'resident.declare' => ['writes' => true, 'fields' => ['place', 'place_name', 'consent'], 'class' => Civic\ResidencyGuide::class, 'forms' => ['F-IND-003', 'F-IND-006']],
        'resident.home' => ['writes' => false, 'fields' => [], 'class' => Civic\ResidencyGuide::class],
        'candidacy.open' => ['writes' => false, 'fields' => [], 'class' => Civic\CandidacyGuide::class],
        'candidacy.declare' => ['writes' => true, 'fields' => ['office', 'office_name', 'attest', 'platform_statement'], 'class' => Civic\CandidacyGuide::class, 'forms' => ['F-IND-011']],
        'candidacy.mine' => ['writes' => false, 'fields' => [], 'class' => Civic\CandidacyGuide::class],
        'candidacy.board' => ['writes' => true, 'fields' => [], 'class' => Civic\CandidacyGuide::class, 'forms' => ['F-ELB-002']],
        'advocate.gate' => ['writes' => false, 'fields' => [], 'class' => Civic\AdvocateGuide::class],
        'advocate.case' => ['writes' => false, 'fields' => [], 'class' => Civic\AdvocateGuide::class, 'sample_only' => true, 'reads_answers' => []],
        // Work row W-0885: registration (F-IND-015), a case for a client (F-ADV-001), motion, evidence and brief on the case of the run; the sample court's own acts (a practice move).
        'advocate.register' => ['writes' => true, 'fields' => ['judiciary_id', 'note'], 'class' => Civic\AdvocateGuide::class, 'forms' => ['F-IND-015']],
        'advocate.file' => ['writes' => true, 'fields' => ['judiciary_id', 'client', 'title', 'statement'], 'class' => Civic\AdvocateGuide::class, 'forms' => ['F-ADV-001']],
        'advocate.motion' => ['writes' => true, 'fields' => ['case_id', 'title', 'body'], 'class' => Civic\AdvocateGuide::class, 'forms' => ['F-ADV-002']],
        'advocate.evidence' => ['writes' => true, 'fields' => ['case_id', 'title', 'body'], 'class' => Civic\AdvocateGuide::class, 'forms' => ['F-ADV-003']],
        'advocate.brief' => ['writes' => true, 'fields' => ['case_id', 'title', 'body'], 'class' => Civic\AdvocateGuide::class, 'forms' => ['F-ADV-004']],
        'advocate.court' => ['writes' => true, 'fields' => ['case_id', 'do', 'filing_kind', 'ruling', 'title', 'ruling_reason'], 'class' => Civic\AdvocateGuide::class, 'forms' => ['F-JDG-001', 'F-JDG-014']],
        // Lane GF5-A: the speaker-session, committee-meeting and sign-petition flows (Civic/SpeakerSessionFlow, CommitteeMeetingFlow, PetitionFlow).
        'speaker.chamber' => ['writes' => false, 'fields' => [], 'class' => Civic\SpeakerSessionFlow::class, 'sample_only' => true, 'reads_answers' => []],
        'speaker.open' => ['writes' => true, 'fields' => ['legislature_id'], 'class' => Civic\SpeakerSessionFlow::class, 'forms' => ['F-SPK-001']],
        'session.present' => ['writes' => true, 'fields' => ['legislature_id'], 'class' => Civic\SpeakerSessionFlow::class, 'forms' => ['F-LEG-002']],
        'speaker.count' => ['writes' => true, 'fields' => ['legislature_id'], 'class' => Civic\SpeakerSessionFlow::class, 'forms' => ['F-SPK-003']],
        'speaker.quorum' => ['writes' => false, 'fields' => [], 'class' => Civic\SpeakerSessionFlow::class, 'sample_only' => true, 'reads_answers' => []],
        // Ruling speaker-puts-question (2026-12-19): a member moves a question that waits; the Speaker puts it to the vote.
        'session.move' => ['writes' => true, 'fields' => ['legislature_id', 'text'], 'class' => Civic\SpeakerSessionFlow::class, 'forms' => ['F-LEG-007']],
        'speaker.waiting' => ['writes' => false, 'fields' => [], 'class' => Civic\SpeakerSessionFlow::class, 'sample_only' => true, 'reads_answers' => []],
        'speaker.put' => ['writes' => true, 'fields' => ['legislature_id'], 'class' => Civic\SpeakerSessionFlow::class, 'forms' => ['F-SPK-011']],
        'session.vote' => ['writes' => true, 'fields' => ['legislature_id', 'value'], 'class' => Civic\SpeakerSessionFlow::class, 'forms' => ['F-LEG-004']],
        'speaker.result' => ['writes' => false, 'fields' => [], 'class' => Civic\SpeakerSessionFlow::class, 'sample_only' => true, 'reads_answers' => []],
        'speaker.tiebreak' => ['writes' => true, 'fields' => ['legislature_id', 'value'], 'class' => Civic\SpeakerSessionFlow::class, 'forms' => ['F-SPK-004']],
        'speaker.adjourn' => ['writes' => true, 'fields' => ['legislature_id', 'minutes'], 'class' => Civic\SpeakerSessionFlow::class, 'forms' => ['F-SPK-009']],
        'speaker.closed' => ['writes' => false, 'fields' => [], 'class' => Civic\SpeakerSessionFlow::class, 'sample_only' => true, 'reads_answers' => []],
        'committee.room' => ['writes' => false, 'fields' => [], 'class' => Civic\CommitteeMeetingFlow::class, 'sample_only' => true, 'reads_answers' => []],
        'committee.call' => ['writes' => true, 'fields' => ['committee_id', 'agenda'], 'class' => Civic\CommitteeMeetingFlow::class, 'forms' => ['F-CHR-001']],
        'committee.open' => ['writes' => true, 'fields' => ['committee_id'], 'class' => Civic\CommitteeMeetingFlow::class, 'forms' => ['F-CHR-005']],
        'committee.bill' => ['writes' => false, 'fields' => [], 'class' => Civic\CommitteeMeetingFlow::class, 'sample_only' => true, 'reads_answers' => []],
        'committee.vote' => ['writes' => true, 'fields' => ['committee_id', 'value'], 'class' => Civic\CommitteeMeetingFlow::class, 'forms' => ['F-LEG-005']],
        'committee.report' => ['writes' => true, 'fields' => ['committee_id', 'title', 'body'], 'class' => Civic\CommitteeMeetingFlow::class, 'forms' => ['F-CHR-004']],
        'committee.refer' => ['writes' => true, 'fields' => ['committee_id'], 'class' => Civic\CommitteeMeetingFlow::class, 'forms' => ['F-CHR-003']],
        'committee.adjourn' => ['writes' => true, 'fields' => ['committee_id', 'minutes'], 'class' => Civic\CommitteeMeetingFlow::class, 'forms' => ['F-CHR-006']],
        'committee.closed' => ['writes' => false, 'fields' => [], 'class' => Civic\CommitteeMeetingFlow::class, 'sample_only' => true, 'reads_answers' => []],
        'petition.read' => ['writes' => false, 'fields' => [], 'class' => Civic\PetitionFlow::class, 'sample_only' => true, 'reads_answers' => []],
        'petition.count' => ['writes' => false, 'fields' => [], 'class' => Civic\PetitionFlow::class, 'sample_only' => true, 'reads_answers' => []],
        // Work row W-0870: the board's audit and the referendum; the move that puts a sample petition on the sample ballot.
        'petition.board' => ['writes' => false, 'fields' => [], 'class' => Civic\PetitionFlow::class, 'sample_only' => true, 'reads_answers' => []],
        'petition.ballot' => ['writes' => true, 'fields' => ['petition_id'], 'class' => Civic\PetitionFlow::class],
        // Lane GF5-C (Flows/Home): the home and personal flows. Their reads see the person's own rows, so none is kept.
        'routines.save' => ['writes' => true, 'fields' => ['name', 'steps', 'line', 'start', 'phrase', 'time'], 'class' => Home\RoutineGuide::class],
        'routines.run' => ['writes' => true, 'fields' => ['name'], 'class' => Home\RoutineGuide::class],
        'routines.last' => ['writes' => false, 'fields' => [], 'class' => Home\RoutineGuide::class],
        'screens.where' => ['writes' => false, 'fields' => [], 'class' => Home\ScreenPairGuide::class],
        'screens.pair' => ['writes' => true, 'fields' => ['code', 'allowed', 'room'], 'class' => Home\ScreenPairGuide::class],
        'screens.read' => ['writes' => false, 'fields' => [], 'class' => Home\ScreenPairGuide::class],
        // Lane display (W-0741, W-0730): the Bluetooth devices of the display the guide runs on. Practice shows sample devices.
        'bluetooth.look' => ['writes' => false, 'fields' => [], 'class' => Home\BluetoothGuide::class],
        'bluetooth.pair' => ['writes' => true, 'fields' => ['address'], 'class' => Home\BluetoothGuide::class],
        'household.invite' => ['writes' => true, 'fields' => ['name', 'email', 'role'], 'class' => Home\HouseholdInviteGuide::class],
        'household.link' => ['writes' => false, 'fields' => [], 'class' => Home\HouseholdInviteGuide::class],
        'calendar.add' => ['writes' => true, 'fields' => ['title', 'day', 'time', 'minutes'], 'class' => Home\CalendarGuide::class],
        // W-1109: the guide that makes a task list (resources/flows/work-list.json).
        'worklists.make' => ['writes' => true, 'fields' => ['name', 'numbers', 'title'], 'class' => Home\WorkListGuide::class],
        'worklists.read' => ['writes' => false, 'fields' => [], 'class' => Home\WorkListGuide::class],
        // W-1116: the guide of the map choice (resources/flows/map-presence.json).
        'mapchoice.save' => ['writes' => true, 'fields' => ['level', 'who', 'sure', 'name'], 'class' => Home\MapPresenceGuide::class],
        'mapchoice.read' => ['writes' => false, 'fields' => [], 'class' => Home\MapPresenceGuide::class],
        'calendar.day' => ['writes' => false, 'fields' => [], 'class' => Home\CalendarGuide::class],
        // W-1113: the guide that makes a named assistant (resources/flows/make-assistant.json).
        'assistants.make' => ['writes' => true, 'fields' => ['start', 'name', 'keep'], 'class' => Home\AssistantGuide::class],
        'assistants.read' => ['writes' => false, 'fields' => [], 'class' => Home\AssistantGuide::class],
        // Work row W-0967: the caption language of a person, for the meeting-transcript guide.
        'transcript.captions' => ['writes' => true, 'fields' => ['choice'], 'class' => Home\TranscriptGuide::class],
        // Lane GF11 (Flows/Box): the guides for the owner of a box. Each calls the service of its page.
        'people.box' => ['writes' => false, 'fields' => [], 'class' => Box\PeopleGuide::class],
        'people.invite' => ['writes' => true, 'fields' => ['name', 'email'], 'class' => Box\PeopleGuide::class],
        'people.page' => ['writes' => false, 'fields' => [], 'class' => Box\PeopleGuide::class],
        'backup.state' => ['writes' => false, 'fields' => [], 'class' => Box\BackupGuide::class],
        'backup.make' => ['writes' => true, 'fields' => [], 'class' => Box\BackupGuide::class],
        'backup.plan' => ['writes' => true, 'fields' => ['every'], 'class' => Box\BackupGuide::class],
        'backup.check' => ['writes' => true, 'fields' => [], 'class' => Box\BackupGuide::class],
        // Operator order 2026-12-23 (rows W-0498, W-0673, W-0527): own-domain, reach-box, set-up-bundle.
        'domain.owners' => ['writes' => false, 'fields' => [], 'class' => Box\DomainGuide::class],
        'domain.add' => ['writes' => true, 'fields' => ['owner_type', 'owner_id', 'name'], 'class' => Box\DomainGuide::class],
        'domain.records' => ['writes' => false, 'fields' => [], 'class' => Box\DomainGuide::class],
        'domain.check' => ['writes' => true, 'fields' => ['owner_type', 'name'], 'class' => Box\DomainGuide::class],
        'domain.certificate' => ['writes' => true, 'fields' => ['owner_type', 'name'], 'class' => Box\DomainGuide::class],
        'domain.next' => ['writes' => false, 'fields' => [], 'class' => Box\DomainGuide::class],
        'reach.state' => ['writes' => false, 'fields' => [], 'class' => Box\ReachGuide::class],
        'reach.console' => ['writes' => false, 'fields' => [], 'class' => Box\ReachGuide::class],
        'reach.tunnel' => ['writes' => true, 'fields' => ['host', 'token'], 'class' => Box\ReachGuide::class],
        'reach.make' => ['writes' => true, 'fields' => ['host'], 'class' => Box\ReachGuide::class],
        'reach.address' => ['writes' => true, 'fields' => ['host'], 'class' => Box\ReachGuide::class],
        'reach.check' => ['writes' => true, 'fields' => [], 'class' => Box\ReachGuide::class],
        'reach.router' => ['writes' => false, 'fields' => [], 'class' => Box\ReachGuide::class],
        'reach.direct' => ['writes' => true, 'fields' => [], 'class' => Box\ReachGuide::class],
        'reach.home' => ['writes' => true, 'fields' => [], 'class' => Box\ReachGuide::class],
        // Wave Q (rows W-0498, W-0824): manage-domain (host on another box, short name, remove) and box-certificates.
        'domain.mine' => ['writes' => false, 'fields' => [], 'class' => Box\DomainGuide::class],
        'domain.boxes' => ['writes' => false, 'fields' => [], 'class' => Box\DomainGuide::class],
        'domain.host' => ['writes' => true, 'fields' => ['domain_id', 'box'], 'class' => Box\DomainGuide::class],
        'domain.unhost' => ['writes' => true, 'fields' => ['domain_id', 'box'], 'class' => Box\DomainGuide::class],
        'domain.alias' => ['writes' => true, 'fields' => ['owner_type', 'owner_id', 'alias'], 'class' => Box\DomainGuide::class],
        'domain.remove' => ['writes' => true, 'fields' => ['domain_id'], 'class' => Box\DomainGuide::class],
        'domain.after' => ['writes' => false, 'fields' => [], 'class' => Box\DomainGuide::class],
        'cert.state' => ['writes' => false, 'fields' => [], 'class' => Box\CertificateGuide::class],
        'cert.service' => ['writes' => true, 'fields' => ['authority', 'email', 'zone'], 'class' => Box\CertificateGuide::class],
        'cert.console' => ['writes' => false, 'fields' => [], 'class' => Box\CertificateGuide::class],
        'cert.key' => ['writes' => true, 'fields' => ['domain', 'token'], 'class' => Box\CertificateGuide::class],
        'cert.boxes' => ['writes' => false, 'fields' => [], 'class' => Box\CertificateGuide::class],
        'cert.grant' => ['writes' => true, 'fields' => ['domain', 'label', 'box'], 'class' => Box\CertificateGuide::class],
        'cert.request' => ['writes' => true, 'fields' => ['domain', 'label', 'target'], 'class' => Box\CertificateGuide::class],
        'cert.renew' => ['writes' => true, 'fields' => [], 'class' => Box\CertificateGuide::class],
        // Rows W-0501, W-0673, W-0824: own-mail (the mail of this box) and home-names (the names at home on a pfSense firewall).
        'mail.state' => ['writes' => false, 'fields' => [], 'class' => Box\MailGuide::class],
        'mail.on' => ['writes' => true, 'fields' => [], 'class' => Box\MailGuide::class],
        'mail.test' => ['writes' => true, 'fields' => [], 'class' => Box\MailGuide::class],
        'mail.boxes' => ['writes' => false, 'fields' => [], 'class' => Box\MailGuide::class],
        'mail.ask' => ['writes' => true, 'fields' => ['box', 'way', 'host'], 'class' => Box\MailGuide::class],
        'mail.offer' => ['writes' => true, 'fields' => ['box'], 'class' => Box\MailGuide::class],
        'mail.service' => ['writes' => true, 'fields' => ['mx', 'spf'], 'class' => Box\MailGuide::class],
        'mail.records' => ['writes' => false, 'fields' => [], 'class' => Box\MailGuide::class],
        // W-1118: chat-bridges (the programs that bring outside chats into this box).
        'bridge.state' => ['writes' => false, 'fields' => [], 'class' => Box\BridgesGuide::class],
        'bridge.list' => ['writes' => false, 'fields' => [], 'class' => Box\BridgesGuide::class],
        'bridge.notice' => ['writes' => false, 'fields' => [], 'class' => Box\BridgesGuide::class],
        'bridge.console' => ['writes' => false, 'fields' => [], 'class' => Box\BridgesGuide::class],
        'bridge.telegram' => ['writes' => true, 'fields' => ['number', 'token'], 'class' => Box\BridgesGuide::class],
        'bridge.start' => ['writes' => true, 'fields' => ['service'], 'class' => Box\BridgesGuide::class],
        // W-1118: link-outside-chat (a person links an own account).
        'chatlink.list' => ['writes' => false, 'fields' => [], 'class' => Box\ChatLinkGuide::class],
        'chatlink.notice' => ['writes' => false, 'fields' => [], 'class' => Box\ChatLinkGuide::class],
        'chatlink.page' => ['writes' => false, 'fields' => [], 'class' => Box\ChatLinkGuide::class],
        'chatlink.state' => ['writes' => false, 'fields' => [], 'class' => Box\ChatLinkGuide::class],
        'mail.publish' => ['writes' => true, 'fields' => [], 'class' => Box\MailGuide::class],
        'names.state' => ['writes' => false, 'fields' => [], 'class' => Box\HomeNamesGuide::class],
        'names.entries' => ['writes' => false, 'fields' => [], 'class' => Box\HomeNamesGuide::class],
        'names.check' => ['writes' => true, 'fields' => [], 'class' => Box\HomeNamesGuide::class],
        // Row W-1112: close-box (the open ports of this box and its firewall).
        'ports.state' => ['writes' => false, 'fields' => [], 'class' => Box\CloseBoxGuide::class],
        'ports.list' => ['writes' => false, 'fields' => [], 'class' => Box\CloseBoxGuide::class],
        'ports.blocked' => ['writes' => false, 'fields' => [], 'class' => Box\CloseBoxGuide::class],
        'ports.close' => ['writes' => true, 'fields' => [], 'class' => Box\CloseBoxGuide::class],
        'ports.keep' => ['writes' => true, 'fields' => [], 'class' => Box\CloseBoxGuide::class],
        // Row W-1112: private-network (the meeting point and the boxes that join it).
        'net.state' => ['writes' => false, 'fields' => [], 'class' => Box\PrivateNetworkGuide::class],
        'net.ports' => ['writes' => false, 'fields' => [], 'class' => Box\PrivateNetworkGuide::class],
        'net.serve' => ['writes' => true, 'fields' => [], 'class' => Box\PrivateNetworkGuide::class],
        'net.join' => ['writes' => true, 'fields' => [], 'class' => Box\PrivateNetworkGuide::class],
        'net.doors' => ['writes' => false, 'fields' => [], 'class' => Box\PrivateNetworkGuide::class],
        'net.enter' => ['writes' => true, 'fields' => [], 'class' => Box\PrivateNetworkGuide::class],
        // Row W-1112: own-device (a phone or computer of the household on the private network).
        'dev.state' => ['writes' => false, 'fields' => [], 'class' => Box\OwnDeviceGuide::class],
        // Row W-1115: signing-program (DocuSeal on this box).
        'signing.state' => ['writes' => false, 'fields' => [], 'class' => Box\SigningGuide::class],
        'signing.on' => ['writes' => true, 'fields' => [], 'class' => Box\SigningGuide::class],
        'signing.name' => ['writes' => true, 'fields' => ['address'], 'class' => Box\SigningGuide::class],
        'signing.tunnel' => ['writes' => true, 'fields' => [], 'class' => Box\SigningGuide::class],
        'signing.records' => ['writes' => false, 'fields' => [], 'class' => Box\SigningGuide::class],
        'signing.reach' => ['writes' => true, 'fields' => [], 'class' => Box\SigningGuide::class],
        'signing.door' => ['writes' => false, 'fields' => [], 'class' => Box\SigningGuide::class],
        'signing.connect' => ['writes' => false, 'fields' => [], 'class' => Box\SigningGuide::class],
        'signing.paper' => ['writes' => false, 'fields' => [], 'class' => Box\SigningGuide::class],
        'signing.sheet' => ['writes' => true, 'fields' => [], 'class' => Box\SigningGuide::class],
        'signing.test' => ['writes' => true, 'fields' => [], 'class' => Box\SigningGuide::class],
        'bundle.list' => ['writes' => false, 'fields' => [], 'class' => Box\BundleGuide::class],
        'bundle.add' => ['writes' => true, 'fields' => ['bundle'], 'class' => Box\BundleGuide::class],
        'bundle.first' => ['writes' => false, 'fields' => [], 'class' => Box\BundleGuide::class],
        'bundle.second' => ['writes' => false, 'fields' => [], 'class' => Box\BundleGuide::class],
        'bundle.check' => ['writes' => true, 'fields' => ['bundle'], 'class' => Box\BundleGuide::class],
        // Rows W-0779, W-0793: the map data and the communities of Earth.
        // W-1116: the guide of the linked boxes (resources/flows/mesh-status.json).
        'meshstatus.read' => ['writes' => false, 'fields' => [], 'class' => Box\MeshStatusGuide::class],
        'meshstatus.check' => ['writes' => true, 'fields' => [], 'class' => Box\MeshStatusGuide::class],
        'mapdata.state' => ['writes' => false, 'fields' => [], 'class' => Box\MapDataGuide::class],
        'mapdata.get' => ['writes' => true, 'fields' => [], 'class' => Box\MapDataGuide::class],
        'mapdata.share' => ['writes' => true, 'fields' => [], 'class' => Box\MapDataGuide::class],
        // Rows W-1106, W-1107, W-0750, W-0543, W-0606: the guides whose one missing part is a key or a sign-in of the person.
        // W-1114: the guides of the social media manager (bring-posts, promote-post, open-profile, discord-rooms).
        'social.export' => ['writes' => false, 'fields' => [], 'class' => Social\SocialGuide::class],
        'social.upload' => ['writes' => false, 'fields' => [], 'class' => Social\SocialGuide::class],
        'social.adaccount' => ['writes' => false, 'fields' => [], 'class' => Social\SocialGuide::class],
        'social.adplan' => ['writes' => false, 'fields' => [], 'class' => Social\SocialGuide::class],
        'social.openread' => ['writes' => false, 'fields' => [], 'class' => Social\SocialGuide::class],
        'social.orgs' => ['writes' => false, 'fields' => [], 'class' => Social\SocialGuide::class],
        'social.bot' => ['writes' => false, 'fields' => [], 'class' => Social\SocialGuide::class],
        'social.server' => ['writes' => false, 'fields' => [], 'class' => Social\SocialGuide::class],
        'social.made' => ['writes' => false, 'fields' => [], 'class' => Social\SocialGuide::class],
        'social.archivetest' => ['writes' => true, 'fields' => [], 'class' => Social\SocialGuide::class],
        'social.adtest' => ['writes' => true, 'fields' => [], 'class' => Social\SocialGuide::class],
        'social.openstart' => ['writes' => true, 'fields' => ['handle', 'approve'], 'class' => Social\SocialGuide::class],
        'social.discordtest' => ['writes' => true, 'fields' => ['organization_id'], 'class' => Social\SocialGuide::class],
        // W-1120: the guide to the open accounts of an organization.
        'books.orgs' => ['writes' => false, 'fields' => [], 'class' => Box\BooksGuide::class],
        'books.costs' => ['writes' => false, 'fields' => [], 'class' => Box\BooksGuide::class],
        'books.button' => ['writes' => false, 'fields' => [], 'class' => Box\BooksGuide::class],
        'books.open' => ['writes' => false, 'fields' => [], 'class' => Box\BooksGuide::class],
        'books.test' => ['writes' => true, 'fields' => ['organization_id'], 'class' => Box\BooksGuide::class],
        'keys.orgs' => ['writes' => false, 'fields' => [], 'class' => Box\KeysGuide::class],
        'keys.bot' => ['writes' => false, 'fields' => [], 'class' => Box\KeysGuide::class],
        'keys.roles' => ['writes' => false, 'fields' => [], 'class' => Box\KeysGuide::class],
        'keys.sites' => ['writes' => false, 'fields' => [], 'class' => Box\KeysGuide::class],
        'keys.mark' => ['writes' => false, 'fields' => [], 'class' => Box\KeysGuide::class],
        'keys.figures' => ['writes' => false, 'fields' => [], 'class' => Box\KeysGuide::class],
        'keys.pick' => ['writes' => false, 'fields' => [], 'class' => Box\KeysGuide::class],
        'keys.owners' => ['writes' => false, 'fields' => [], 'class' => Box\KeysGuide::class],
        'keys.provider' => ['writes' => false, 'fields' => [], 'class' => Box\KeysGuide::class],
        'keys.offer' => ['writes' => false, 'fields' => [], 'class' => Box\KeysGuide::class],
        'keys.stream' => ['writes' => false, 'fields' => [], 'class' => Box\KeysGuide::class],
        'keys.room' => ['writes' => false, 'fields' => [], 'class' => Box\KeysGuide::class],
        'keys.second' => ['writes' => false, 'fields' => [], 'class' => Box\KeysGuide::class],
        'keys.roletest' => ['writes' => true, 'fields' => ['organization_id'], 'class' => Box\KeysGuide::class],
        'keys.figuretest' => ['writes' => true, 'fields' => ['site_id'], 'class' => Box\KeysGuide::class],
        'keys.printer' => ['writes' => false, 'fields' => [], 'class' => Box\KeysGuide::class],
        'keys.printing' => ['writes' => false, 'fields' => [], 'class' => Box\KeysGuide::class],
        'keys.printtest' => ['writes' => true, 'fields' => ['site_id'], 'class' => Box\KeysGuide::class],
        'keys.paytest' => ['writes' => true, 'fields' => ['owner_type', 'owner_id', 'use'], 'class' => Box\KeysGuide::class],
        'keys.streamtest' => ['writes' => true, 'fields' => ['provider'], 'class' => Box\KeysGuide::class],
        'keys.secondtest' => ['writes' => true, 'fields' => ['provider'], 'class' => Box\KeysGuide::class],
        // W-1037: a site moves to another box.
        'move.pack' => ['writes' => true, 'fields' => ['site_id'], 'class' => Box\MoveGuide::class],
        'move.file' => ['writes' => false, 'fields' => [], 'class' => Box\MoveGuide::class],
        'move.arrive' => ['writes' => false, 'fields' => [], 'class' => Box\MoveGuide::class],
        'move.keys' => ['writes' => false, 'fields' => [], 'class' => Box\MoveGuide::class],
        'move.names' => ['writes' => false, 'fields' => [], 'class' => Box\MoveGuide::class],
        'move.live' => ['writes' => false, 'fields' => [], 'class' => Box\MoveGuide::class],
        'mesh.state' => ['writes' => false, 'fields' => [], 'class' => Box\MeshGuide::class],
        'mesh.allow' => ['writes' => true, 'fields' => [], 'class' => Box\MeshGuide::class],
        'mesh.ask' => ['writes' => true, 'fields' => ['address'], 'class' => Box\MeshGuide::class],
        'mesh.digits' => ['writes' => false, 'fields' => [], 'class' => Box\MeshGuide::class],
        'mesh.confirm' => ['writes' => true, 'fields' => ['id'], 'class' => Box\MeshGuide::class],
        'mesh.refuse' => ['writes' => true, 'fields' => ['id'], 'class' => Box\MeshGuide::class],
        // The leave-mesh guide (operator ruling 2026-12-19): the owner ends a link with another box.
        'leave.state' => ['writes' => false, 'fields' => [], 'class' => Box\LeaveMeshGuide::class],
        'leave.end' => ['writes' => true, 'fields' => ['box'], 'class' => Box\LeaveMeshGuide::class],
        'outside.state' => ['writes' => false, 'fields' => [], 'class' => Box\AccountGuide::class],
        'outside.check' => ['writes' => true, 'fields' => ['provider'], 'class' => Box\AccountGuide::class],
        // The phone-assistant guide (W-0622): the telephone number of the person, and the switch of its phone assistant.
        'phone.number' => ['writes' => false, 'fields' => [], 'class' => Box\PhoneGuide::class],
        'phone.on' => ['writes' => true, 'fields' => ['allow', 'keep'], 'class' => Box\PhoneGuide::class],
        'voice.voices' => ['writes' => false, 'fields' => [], 'class' => Box\VoiceGuide::class],
        'voice.save' => ['writes' => true, 'fields' => ['how', 'length', 'voice'], 'class' => Box\VoiceGuide::class],
        'voice.wake' => ['writes' => false, 'fields' => [], 'class' => Box\VoiceGuide::class],
        // Lane GF6-B: the executive, election board, organization and bill flows (Civic/ExecutiveOrderGuide, CertifyElectionGuide, OrganizationFoundingGuide, BillProposalGuide).
        'exo.office' => ['writes' => false, 'fields' => [], 'class' => Civic\ExecutiveOrderGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'exo.bases' => ['writes' => false, 'fields' => [], 'class' => Civic\ExecutiveOrderGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'exo.check' => ['writes' => false, 'fields' => [], 'class' => Civic\ExecutiveOrderGuide::class, 'sample_only' => true, 'reads_answers' => ['domain', 'draft', 'basis']],
        'exo.issue' => ['writes' => true, 'fields' => ['executive_id', 'target_domain', 'title', 'body', 'enabling_type', 'enabling_id'], 'class' => Civic\ExecutiveOrderGuide::class, 'forms' => ['F-EXE-005']],
        'exo.published' => ['writes' => false, 'fields' => [], 'class' => Civic\ExecutiveOrderGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'cert.board' => ['writes' => false, 'fields' => [], 'class' => Civic\CertifyElectionGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'cert.candidate' => ['writes' => false, 'fields' => [], 'class' => Civic\CertifyElectionGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'cert.validate' => ['writes' => true, 'fields' => ['board_id', 'decision'], 'class' => Civic\CertifyElectionGuide::class, 'forms' => ['F-ELB-002']],
        'cert.closed' => ['writes' => false, 'fields' => [], 'class' => Civic\CertifyElectionGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'cert.count' => ['writes' => false, 'fields' => [], 'class' => Civic\CertifyElectionGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'cert.certify' => ['writes' => true, 'fields' => ['board_id'], 'class' => Civic\CertifyElectionGuide::class, 'forms' => ['F-ELB-004']],
        'cert.seated' => ['writes' => false, 'fields' => [], 'class' => Civic\CertifyElectionGuide::class, 'sample_only' => true, 'reads_answers' => []],
        // Work row W-0876: the board orders an audit re-run (F-ELB-006) and reads the count again.
        'cert.audit' => ['writes' => true, 'fields' => ['board_id', 'cause'], 'class' => Civic\CertifyElectionGuide::class, 'forms' => ['F-ELB-006']],
        'cert.recount' => ['writes' => false, 'fields' => [], 'class' => Civic\CertifyElectionGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'org.place' => ['writes' => false, 'fields' => [], 'class' => Civic\OrganizationFoundingGuide::class],
        'org.found' => ['writes' => true, 'fields' => ['subject', 'name', 'type', 'structure', 'purpose'], 'class' => Civic\OrganizationFoundingGuide::class, 'forms' => ['F-IND-012']],
        'org.made' => ['writes' => false, 'fields' => [], 'class' => Civic\OrganizationFoundingGuide::class],
        'org.board' => ['writes' => true, 'fields' => ['owner_seats'], 'class' => Civic\OrganizationFoundingGuide::class, 'forms' => ['F-ORG-003']],
        'org.codet' => ['writes' => false, 'fields' => [], 'class' => Civic\OrganizationFoundingGuide::class],
        // Work row W-0894: the founder names one helper for one kind of task (F-ORG-011).
        'org.people' => ['writes' => false, 'fields' => [], 'class' => Civic\OrganizationFoundingGuide::class],
        'org.delegate' => ['writes' => true, 'fields' => ['grantee', 'grantee_name', 'bucket'], 'class' => Civic\OrganizationFoundingGuide::class, 'forms' => ['F-ORG-011']],
        'org.staff' => ['writes' => false, 'fields' => [], 'class' => Civic\OrganizationFoundingGuide::class],
        'bill.chamber' => ['writes' => false, 'fields' => [], 'class' => Civic\BillProposalGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'bill.introduce' => ['writes' => true, 'fields' => ['legislature_id', 'title', 'law_text', 'act_type'], 'class' => Civic\BillProposalGuide::class, 'forms' => ['F-LEG-003']],
        'bill.mine' => ['writes' => false, 'fields' => [], 'class' => Civic\BillProposalGuide::class, 'sample_only' => true, 'reads_answers' => []],
        // Work row W-0878: the member amends the bill (F-LEG-007, kind amendment); the practice carries it to a law.
        'bill.amend' => ['writes' => true, 'fields' => ['legislature_id', 'amendment_text'], 'class' => Civic\BillProposalGuide::class, 'forms' => ['F-LEG-007']],
        'bill.carry' => ['writes' => true, 'fields' => ['legislature_id'], 'class' => Civic\BillProposalGuide::class, 'forms' => ['F-LEG-007', 'F-LEG-004']],
        'bill.law' => ['writes' => false, 'fields' => [], 'class' => Civic\BillProposalGuide::class, 'sample_only' => true, 'reads_answers' => []],
        // Lane GF6-A: the court room guides (Civic/CourtRoomGuide): juror, witness, judge's verdict, appeal.
        'jury.summons' => ['writes' => false, 'fields' => [], 'class' => Civic\CourtRoomGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'jury.screening' => ['writes' => true, 'fields' => ['case_id', 'q1', 'q2', 'q3', 'q4', 'q5'], 'class' => Civic\CourtRoomGuide::class],
        'jury.vote' => ['writes' => true, 'fields' => ['case_id', 'outcome'], 'class' => Civic\CourtRoomGuide::class],
        // Work row W-0891: `live`, so the witness screen changes when a judge calls the stand (FlowLive).
        'witness.room' => ['writes' => false, 'fields' => [], 'class' => Civic\CourtRoomGuide::class, 'sample_only' => true, 'reads_answers' => [], 'live' => true],
        // Work row W-0891: the judge's view of the court room, and the act that puts the first person who waits on the stand.
        'court.floor' => ['writes' => false, 'fields' => [], 'class' => Civic\CourtRoomGuide::class, 'sample_only' => true, 'reads_answers' => [], 'live' => true],
        'court.call' => ['writes' => true, 'fields' => ['case_id'], 'class' => Civic\CourtRoomGuide::class],
        'witness.hand' => ['writes' => true, 'fields' => ['case_id'], 'class' => Civic\CourtRoomGuide::class],
        'witness.stand' => ['writes' => true, 'fields' => ['case_id', 'handle'], 'class' => Civic\CourtRoomGuide::class],
        'verdict.case' => ['writes' => false, 'fields' => [], 'class' => Civic\CourtRoomGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'appeal.case' => ['writes' => false, 'fields' => [], 'class' => Civic\CourtRoomGuide::class, 'sample_only' => true, 'reads_answers' => []],
        // Lane GF9: referendum, petition start, committee preferences, emergency powers, department governors.
        'rf.question' => ['writes' => false, 'fields' => [], 'class' => Civic\ReferendumGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'rf.ballot' => ['writes' => false, 'fields' => [], 'class' => Civic\ReferendumGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'rf.result' => ['writes' => false, 'fields' => [], 'class' => Civic\ReferendumGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'ps.place' => ['writes' => false, 'fields' => [], 'class' => Civic\PetitionStartGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'ps.file' => ['writes' => true, 'fields' => ['jurisdiction_id', 'title', 'law_text', 'act_type'], 'class' => Civic\PetitionStartGuide::class, 'forms' => ['F-IND-009']],
        'ps.mine' => ['writes' => false, 'fields' => [], 'class' => Civic\PetitionStartGuide::class, 'sample_only' => true, 'reads_answers' => []],
        // Work row W-0875: speak in the public hall and file the statement as testimony (F-SOC-001 then F-SOC-002).
        'hall.open' => ['writes' => false, 'fields' => [], 'class' => Civic\HallGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'hall.speak' => ['writes' => true, 'fields' => ['jurisdiction_id', 'title', 'body'], 'class' => Civic\HallGuide::class, 'forms' => ['F-SOC-001', 'F-SOC-002']],
        'hall.shown' => ['writes' => false, 'fields' => [], 'class' => Civic\HallGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'cp.chamber' => ['writes' => false, 'fields' => [], 'class' => Civic\CommitteePreferenceGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'cp.committees' => ['writes' => false, 'fields' => [], 'class' => Civic\CommitteePreferenceGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'cp.file' => ['writes' => true, 'fields' => ['legislature_id', 'rankings'], 'class' => Civic\CommitteePreferenceGuide::class, 'forms' => ['F-LEG-010']],
        'cp.assigned' => ['writes' => false, 'fields' => [], 'class' => Civic\CommitteePreferenceGuide::class, 'sample_only' => true, 'reads_answers' => []],
        // Work row W-0877: the first day of a new member: the oath and seating, and the legislature training.
        'cp.oath' => ['writes' => true, 'fields' => ['legislature_id'], 'class' => Civic\CommitteePreferenceGuide::class, 'forms' => ['F-LEG-001']],
        'cp.training' => ['writes' => false, 'fields' => [], 'class' => Civic\CommitteePreferenceGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'em.chamber' => ['writes' => false, 'fields' => [], 'class' => Civic\EmergencyPowersGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'em.declare' => ['writes' => true, 'fields' => ['legislature_id', 'cause', 'label', 'methods', 'duration_days'], 'class' => Civic\EmergencyPowersGuide::class, 'forms' => ['F-LEG-024']],
        'em.vote' => ['writes' => true, 'fields' => ['legislature_id', 'kind', 'value'], 'class' => Civic\EmergencyPowersGuide::class, 'forms' => ['F-LEG-004']],
        'em.power' => ['writes' => false, 'fields' => [], 'class' => Civic\EmergencyPowersGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'em.renew' => ['writes' => true, 'fields' => ['legislature_id', 'extension_days'], 'class' => Civic\EmergencyPowersGuide::class, 'forms' => ['F-LEG-025']],
        // Work row W-0882: a practice move only. The end date of the sample power comes and the clock job CLK-03 ends it. Refused outside a rehearsal.
        'em.lapse' => ['writes' => true, 'fields' => ['legislature_id'], 'class' => Civic\EmergencyPowersGuide::class],
        'gv.board' => ['writes' => false, 'fields' => [], 'class' => Civic\GovernorGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'gv.people' => ['writes' => false, 'fields' => [], 'class' => Civic\GovernorGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'gv.nominate' => ['writes' => true, 'fields' => ['department_id', 'nominee'], 'class' => Civic\GovernorGuide::class, 'forms' => ['F-EXE-001']],
        'gv.consent' => ['writes' => true, 'fields' => ['department_id', 'value'], 'class' => Civic\GovernorGuide::class, 'forms' => ['F-LEG-004']],
        'gv.seated' => ['writes' => false, 'fields' => [], 'class' => Civic\GovernorGuide::class, 'sample_only' => true, 'reads_answers' => []],
        // Lane GF12: joining an organization, a board election, worker seats, an agreement, an endorsement.
        'join.orgs' => ['writes' => false, 'fields' => [], 'class' => Civic\MembershipGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'join.apply' => ['writes' => true, 'fields' => ['organization_id', 'door'], 'class' => Civic\MembershipGuide::class, 'forms' => ['F-IND-013', 'F-IND-014']],
        'join.decide' => ['writes' => true, 'fields' => [], 'class' => Civic\MembershipGuide::class, 'forms' => ['F-ORG-001']],
        'join.status' => ['writes' => false, 'fields' => [], 'class' => Civic\MembershipGuide::class, 'sample_only' => true, 'reads_answers' => ['org']],
        'boardvote.races' => ['writes' => false, 'fields' => [], 'class' => Civic\BoardElectionGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'boardvote.seats' => ['writes' => false, 'fields' => [], 'class' => Civic\BoardElectionGuide::class, 'sample_only' => true, 'reads_answers' => ['race']],
        'boardvote.ballot' => ['writes' => false, 'fields' => [], 'class' => Civic\BoardElectionGuide::class, 'sample_only' => true, 'reads_answers' => ['race']],
        'boardvote.tally' => ['writes' => true, 'fields' => ['race_id'], 'class' => Civic\BoardElectionGuide::class],
        'workers.employers' => ['writes' => false, 'fields' => [], 'class' => Civic\WorkerSeatGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'workers.seats' => ['writes' => false, 'fields' => [], 'class' => Civic\WorkerSeatGuide::class, 'sample_only' => true, 'reads_answers' => ['employer']],
        'workers.election' => ['writes' => false, 'fields' => [], 'class' => Civic\WorkerSeatGuide::class, 'sample_only' => true, 'reads_answers' => ['employer']],
        'workers.ballot' => ['writes' => false, 'fields' => [], 'class' => Civic\WorkerSeatGuide::class, 'sample_only' => true, 'reads_answers' => ['employer']],
        // Work row W-0895, practice only: a small sample employer hires one worker and the box counts again
        // (CoDeterminationService::recompute, which opens the worker-side election through F-ORG-004 by itself).
        'workers.small' => ['writes' => false, 'fields' => [], 'class' => Civic\WorkerSeatGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'workers.grow' => ['writes' => true, 'fields' => ['employer'], 'class' => Civic\WorkerSeatGuide::class, 'forms' => ['F-ORG-004']],
        // Work row W-0897 (Civic/ShareGuide): issue shares (F-ORG-008), offer them and buy an offer (F-IND-021).
        'shares.companies' => ['writes' => false, 'fields' => [], 'class' => Civic\ShareGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'shares.table' => ['writes' => false, 'fields' => [], 'class' => Civic\ShareGuide::class, 'sample_only' => true, 'reads_answers' => ['company']],
        'shares.issue' => ['writes' => true, 'fields' => ['organization', 'units'], 'class' => Civic\ShareGuide::class, 'forms' => ['F-ORG-008']],
        'shares.offer' => ['writes' => true, 'fields' => ['organization', 'units', 'price'], 'class' => Civic\ShareGuide::class, 'forms' => ['F-IND-021']],
        'shares.take' => ['writes' => true, 'fields' => ['organization'], 'class' => Civic\ShareGuide::class, 'forms' => ['F-IND-021']],
        'shares.elect' => ['writes' => true, 'fields' => ['organization'], 'class' => Civic\ShareGuide::class, 'forms' => ['F-ORG-003', 'F-IND-007']],
        'shares.after' => ['writes' => false, 'fields' => [], 'class' => Civic\ShareGuide::class, 'sample_only' => true, 'reads_answers' => ['company']],
        // Row W-1115 (Civic/SignDocumentGuide): sign a document on the phone, or send one.
        'paper.waiting' => ['writes' => false, 'fields' => [], 'class' => Civic\SignDocumentGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'paper.one' => ['writes' => false, 'fields' => [], 'class' => Civic\SignDocumentGuide::class, 'sample_only' => true, 'reads_answers' => ['pick']],
        'paper.look' => ['writes' => true, 'fields' => ['document'], 'class' => Civic\SignDocumentGuide::class],
        'paper.confirm' => ['writes' => true, 'fields' => ['document'], 'class' => Civic\SignDocumentGuide::class],
        'paper.sendable' => ['writes' => false, 'fields' => [], 'class' => Civic\SignDocumentGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'paper.send' => ['writes' => true, 'fields' => ['document', 'type'], 'class' => Civic\SignDocumentGuide::class],
        'paper.kept' => ['writes' => false, 'fields' => [], 'class' => Civic\SignDocumentGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'agree.people' => ['writes' => false, 'fields' => [], 'class' => Civic\AgreementGuide::class, 'sample_only' => true, 'reads_answers' => ['find']],
        'agree.create' => ['writes' => true, 'fields' => ['title', 'terms', 'party'], 'class' => Civic\AgreementGuide::class, 'forms' => ['F-IND-020']],
        'agree.counter' => ['writes' => true, 'fields' => [], 'class' => Civic\AgreementGuide::class, 'forms' => ['F-IND-020']],
        'agree.changes' => ['writes' => false, 'fields' => [], 'class' => Civic\AgreementGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'agree.resolve' => ['writes' => true, 'fields' => ['redline_id', 'value'], 'class' => Civic\AgreementGuide::class, 'forms' => ['F-IND-020']],
        'agree.sign' => ['writes' => true, 'fields' => [], 'class' => Civic\AgreementGuide::class, 'forms' => ['F-IND-020']],
        'agree.kept' => ['writes' => false, 'fields' => [], 'class' => Civic\AgreementGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'endorse.candidacies' => ['writes' => false, 'fields' => [], 'class' => Civic\EndorsementGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'endorse.mine' => ['writes' => true, 'fields' => ['candidacy_id', 'seen'], 'class' => Civic\EndorsementGuide::class, 'forms' => ['F-IND-025']],
        'endorse.requests' => ['writes' => false, 'fields' => [], 'class' => Civic\EndorsementGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'endorse.record' => ['writes' => false, 'fields' => [], 'class' => Civic\EndorsementGuide::class, 'sample_only' => true, 'reads_answers' => ['candidacy', 'request']],
        // Lane GF14: the role flows file-case, budget-act, nominate-judge, department-report and schedule-election.
        'fc.court' => ['writes' => false, 'fields' => [], 'class' => Civic\CaseFilingGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'fc.file' => ['writes' => true, 'fields' => ['judiciary_id', 'kind', 'severity', 'title', 'statement'], 'class' => Civic\CaseFilingGuide::class, 'forms' => ['F-IND-017']],
        'fc.docket' => ['writes' => false, 'fields' => [], 'class' => Civic\CaseFilingGuide::class, 'sample_only' => true, 'reads_answers' => []],
        // Work row W-0874: the constitutional challenge path of file-case (F-IND-016), and the sample court and chamber after it.
        'ch.laws' => ['writes' => false, 'fields' => [], 'class' => Civic\ChallengeGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'ch.file' => ['writes' => true, 'fields' => ['judiciary_id', 'law_id', 'statement'], 'class' => Civic\ChallengeGuide::class, 'forms' => ['F-IND-016']],
        'ch.court' => ['writes' => false, 'fields' => [], 'class' => Civic\ChallengeGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'ch.finding' => ['writes' => false, 'fields' => [], 'class' => Civic\ChallengeGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'ch.remedy' => ['writes' => false, 'fields' => [], 'class' => Civic\ChallengeGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'ch.override' => ['writes' => false, 'fields' => [], 'class' => Civic\ChallengeGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'ch.bench' => ['writes' => true, 'fields' => [], 'class' => Civic\ChallengeGuide::class, 'forms' => ['F-JDG-001', 'F-JDG-004', 'F-JDG-005']],
        'ch.overrule' => ['writes' => true, 'fields' => [], 'class' => Civic\ChallengeGuide::class, 'forms' => ['F-LEG-035', 'F-LEG-004']],
        // Work row W-0886: the judge's side of a challenge (Civic/JudgeChallengeGuide): hearing, finding, remedy, the windows, the judicial remedy.
        'jc.docket' => ['writes' => false, 'fields' => [], 'class' => Civic\JudgeChallengeGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'jc.hear' => ['writes' => true, 'fields' => ['challenge_id'], 'class' => Civic\JudgeChallengeGuide::class, 'forms' => ['F-JDG-001']],
        'jc.finding' => ['writes' => true, 'fields' => ['challenge_id', 'contradiction', 'citation', 'opinion'], 'class' => Civic\JudgeChallengeGuide::class, 'forms' => ['F-JDG-004']],
        'jc.remedy' => ['writes' => true, 'fields' => ['challenge_id', 'text', 'rationale', 'remedy_days', 'veto_days'], 'class' => Civic\JudgeChallengeGuide::class, 'forms' => ['F-JDG-005']],
        'jc.window' => ['writes' => false, 'fields' => [], 'class' => Civic\JudgeChallengeGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'jc.chamber' => ['writes' => true, 'fields' => ['challenge_id'], 'class' => Civic\JudgeChallengeGuide::class, 'forms' => ['F-LEG-035', 'F-LEG-004']],
        'jc.apply' => ['writes' => true, 'fields' => ['challenge_id'], 'class' => Civic\JudgeChallengeGuide::class, 'forms' => ['F-JDG-006']],
        'jc.law' => ['writes' => false, 'fields' => [], 'class' => Civic\JudgeChallengeGuide::class, 'sample_only' => true, 'reads_answers' => []],
        // Work row W-0888: a chamber votes to join a union, and the chambers of the union answer (Civic/UnionVoteGuide).
        'un.chamber' => ['writes' => false, 'fields' => [], 'class' => Civic\UnionVoteGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'un.propose' => ['writes' => true, 'fields' => ['union_id', 'legislature_id'], 'class' => Civic\UnionVoteGuide::class, 'forms' => ['F-LEG-029']],
        'un.cast' => ['writes' => true, 'fields' => ['union_id', 'legislature_id', 'value'], 'class' => Civic\UnionVoteGuide::class, 'forms' => ['F-LEG-004']],
        'un.consent' => ['writes' => true, 'fields' => ['union_id', 'legislature_id'], 'class' => Civic\UnionVoteGuide::class, 'forms' => ['F-LEG-004']],
        'un.process' => ['writes' => false, 'fields' => [], 'class' => Civic\UnionVoteGuide::class, 'sample_only' => true, 'reads_answers' => []],
        // Work rows W-0889 and W-0890: one real sitting, seen by the Speaker, a member and a clerk (Civic/SittingGuide).
        // `live`: the page's poll reads the step again, so the screen follows the sitting (FlowLive).
        'sit.floor' => ['writes' => false, 'fields' => [], 'class' => Civic\SittingGuide::class, 'sample_only' => true, 'reads_answers' => [], 'live' => true],
        'sit.chair' => ['writes' => false, 'fields' => [], 'class' => Civic\SittingGuide::class, 'sample_only' => true, 'reads_answers' => [], 'live' => true],
        'sit.desk' => ['writes' => false, 'fields' => [], 'class' => Civic\SittingGuide::class, 'sample_only' => true, 'reads_answers' => [], 'live' => true],
        'sit.minutes' => ['writes' => false, 'fields' => [], 'class' => Civic\SittingGuide::class, 'sample_only' => true, 'reads_answers' => [], 'live' => true],
        'sit.hand' => ['writes' => true, 'fields' => ['legislature_id'], 'class' => Civic\SittingGuide::class],
        'sit.lower' => ['writes' => true, 'fields' => ['legislature_id'], 'class' => Civic\SittingGuide::class],
        'sit.yield' => ['writes' => true, 'fields' => ['legislature_id'], 'class' => Civic\SittingGuide::class],
        'sit.recognize' => ['writes' => true, 'fields' => ['legislature_id'], 'class' => Civic\SittingGuide::class],
        // Work row W-0892: one real meeting of a board, seen by the chair and by each member (Civic/BoardMeetingGuide).
        'bm.chair' => ['writes' => false, 'fields' => [], 'class' => Civic\BoardMeetingGuide::class, 'sample_only' => true, 'reads_answers' => [], 'live' => true],
        'bm.floor' => ['writes' => false, 'fields' => [], 'class' => Civic\BoardMeetingGuide::class, 'sample_only' => true, 'reads_answers' => [], 'live' => true],
        'bm.result' => ['writes' => false, 'fields' => [], 'class' => Civic\BoardMeetingGuide::class, 'sample_only' => true, 'reads_answers' => [], 'live' => true],
        'bm.minutes' => ['writes' => false, 'fields' => [], 'class' => Civic\BoardMeetingGuide::class, 'sample_only' => true, 'reads_answers' => [], 'live' => true],
        'bm.open' => ['writes' => true, 'fields' => ['board_id', 'title'], 'class' => Civic\BoardMeetingGuide::class, 'forms' => ['F-ORG-013']],
        'bm.close' => ['writes' => true, 'fields' => ['board_id'], 'class' => Civic\BoardMeetingGuide::class, 'forms' => ['F-ORG-013']],
        'bm.propose' => ['writes' => true, 'fields' => ['board_id', 'text'], 'class' => Civic\BoardMeetingGuide::class, 'forms' => ['F-ORG-012']],
        'bm.vote' => ['writes' => true, 'fields' => ['board_id', 'value'], 'class' => Civic\BoardMeetingGuide::class, 'forms' => ['F-ORG-012']],
        'bm.hand' => ['writes' => true, 'fields' => ['board_id'], 'class' => Civic\BoardMeetingGuide::class],
        'bm.lower' => ['writes' => true, 'fields' => ['board_id'], 'class' => Civic\BoardMeetingGuide::class],
        'bm.recognize' => ['writes' => true, 'fields' => ['board_id'], 'class' => Civic\BoardMeetingGuide::class],
        'bm.yield' => ['writes' => true, 'fields' => ['board_id'], 'class' => Civic\BoardMeetingGuide::class],
        // Work row W-0898: a member's own business in an organization: a motion at a meeting, a dispute, a change of structure (Civic/OrganizationMeetingGuide).
        'om.orgs' => ['writes' => false, 'fields' => [], 'class' => Civic\OrganizationMeetingGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'om.people' => ['writes' => false, 'fields' => [], 'class' => Civic\OrganizationMeetingGuide::class, 'sample_only' => true, 'reads_answers' => ['org']],
        'om.now' => ['writes' => false, 'fields' => [], 'class' => Civic\OrganizationMeetingGuide::class, 'sample_only' => true, 'reads_answers' => ['org'], 'live' => true],
        'om.minutes' => ['writes' => false, 'fields' => [], 'class' => Civic\OrganizationMeetingGuide::class, 'sample_only' => true, 'reads_answers' => ['org']],
        'om.case' => ['writes' => false, 'fields' => [], 'class' => Civic\OrganizationMeetingGuide::class, 'sample_only' => true, 'reads_answers' => ['org'], 'live' => true],
        'om.change' => ['writes' => false, 'fields' => [], 'class' => Civic\OrganizationMeetingGuide::class, 'sample_only' => true, 'reads_answers' => ['org'], 'live' => true],
        'om.open' => ['writes' => true, 'fields' => ['organization_id', 'title'], 'class' => Civic\OrganizationMeetingGuide::class, 'forms' => ['F-ORG-013']],
        'om.close' => ['writes' => true, 'fields' => ['organization_id'], 'class' => Civic\OrganizationMeetingGuide::class, 'forms' => ['F-ORG-013']],
        'om.propose' => ['writes' => true, 'fields' => ['organization_id', 'text'], 'class' => Civic\OrganizationMeetingGuide::class, 'forms' => ['F-ORG-012']],
        'om.vote' => ['writes' => true, 'fields' => ['organization_id', 'value'], 'class' => Civic\OrganizationMeetingGuide::class, 'forms' => ['F-ORG-012']],
        'om.dispute' => ['writes' => true, 'fields' => ['organization_id', 'title', 'statement'], 'class' => Civic\OrganizationMeetingGuide::class, 'forms' => ['F-ORG-014']],
        'om.restructure' => ['writes' => true, 'fields' => ['organization_id', 'to_structure'], 'class' => Civic\OrganizationMeetingGuide::class, 'forms' => ['F-ORG-009']],
        'om.consent' => ['writes' => true, 'fields' => ['organization_id'], 'class' => Civic\OrganizationMeetingGuide::class, 'forms' => ['F-ORG-009']],
        'om.hear' => ['writes' => true, 'fields' => ['organization_id', 'hearer_id'], 'class' => Civic\OrganizationMeetingGuide::class, 'forms' => ['F-ORG-014']],
        'om.decide' => ['writes' => true, 'fields' => ['organization_id', 'outcome'], 'class' => Civic\OrganizationMeetingGuide::class, 'forms' => ['F-ORG-014']],
        'bg.chamber' => ['writes' => false, 'fields' => [], 'class' => Civic\BudgetActGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'bg.draft' => ['writes' => true, 'fields' => ['legislature_id', 'period', 'purpose', 'amount'], 'class' => Civic\BudgetActGuide::class, 'forms' => ['F-LEG-039']],
        'bg.enact' => ['writes' => true, 'fields' => ['legislature_id'], 'class' => Civic\BudgetActGuide::class, 'forms' => ['F-LEG-039']],
        'bg.cast' => ['writes' => true, 'fields' => ['legislature_id', 'value'], 'class' => Civic\BudgetActGuide::class, 'forms' => ['F-LEG-004']],
        'bg.result' => ['writes' => false, 'fields' => [], 'class' => Civic\BudgetActGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'jn.court' => ['writes' => false, 'fields' => [], 'class' => Civic\JudgeNominationGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'jn.people' => ['writes' => false, 'fields' => [], 'class' => Civic\JudgeNominationGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'jn.propose' => ['writes' => true, 'fields' => ['judiciary_id', 'legislature_id', 'nominee', 'statement', 'path'], 'class' => Civic\JudgeNominationGuide::class, 'forms' => ['F-LEG-037']],
        'jn.cast' => ['writes' => true, 'fields' => ['judiciary_id', 'legislature_id', 'which', 'value', 'path'], 'class' => Civic\JudgeNominationGuide::class, 'forms' => ['F-LEG-004', 'F-LEG-005']],
        // Work row W-0881: the committee path (F-LEG-038 designation, then F-LEG-037 in the committee).
        'jn.committee' => ['writes' => false, 'fields' => [], 'class' => Civic\JudgeNominationGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'jn.designate' => ['writes' => true, 'fields' => ['judiciary_id'], 'class' => Civic\JudgeNominationGuide::class, 'forms' => ['F-LEG-038']],
        'jn.cseated' => ['writes' => false, 'fields' => [], 'class' => Civic\JudgeNominationGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'jn.seated' => ['writes' => false, 'fields' => [], 'class' => Civic\JudgeNominationGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'dr.department' => ['writes' => false, 'fields' => [], 'class' => Civic\DepartmentReportGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'dr.file' => ['writes' => true, 'fields' => ['department_id', 'kind', 'body'], 'class' => Civic\DepartmentReportGuide::class, 'forms' => ['F-BOG-002']],
        'dr.filed' => ['writes' => false, 'fields' => [], 'class' => Civic\DepartmentReportGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'es.election' => ['writes' => false, 'fields' => [], 'class' => Civic\ElectionScheduleGuide::class, 'sample_only' => true, 'reads_answers' => []],
        'es.order' => ['writes' => true, 'fields' => ['election_id', 'start', 'gap'], 'class' => Civic\ElectionScheduleGuide::class, 'forms' => ['F-ELB-001']],
        'es.dates' => ['writes' => false, 'fields' => [], 'class' => Civic\ElectionScheduleGuide::class, 'sample_only' => true, 'reads_answers' => []],
    ];

    /** A run's subject: "<kind>:<uuid>", the one thing the run is about (a vote, a case). */
    public const SUBJECT = '/^([a-z][a-z0-9_-]{0,39}):([0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12})$/';

    /** W-0527: a subject that is a thing of the app with a word for its id (a set of tools), not a row. */
    public const NAMED = '/^(bundle):([a-z][a-z0-9_]{0,39})$/';

    /** The largest sealed value set of one act request, in bytes of JSON. */
    public const MAX_SEALED_BYTES = 8192;

    public const CLAIM_SECONDS = 120;

    /** How long a kept practice read lives. */
    public const READ_SECONDS = 600;

    /** Replays of earlier practice acts that failed in the open rehearsal: such a world keeps no read. */
    private int $replayFaults = 0;

    public function __construct(private readonly FlowRuns $runs) {}

    /**
     * Performs the act of a step once. Answers the act's record and whether it was kept from before.
     *
     * @return array{record: array, again: bool}
     */
    public function perform(array $def, object $row, FlowHolder $holder, string $stepId, ?array $sealed = null): array
    {
        $step = $this->runs->shownStep($def, $row, $holder, $stepId);
        if (($step['kind'] ?? null) !== 'act' || ! is_array($step['act'] ?? null)) {
            throw new FlowRefusal(__('This step has no act.'), 422);
        }
        $sealed = self::sealedValues($step, $sealed);
        if ($row->mode === 'practice') {
            $record = $this->rehearse($def, $row, $holder, $step, $sealed);
            $record['pass'] = (int) $row->pass;
            $record['at'] = now()->toIso8601String();
            $record = self::keptRecord($step, FlowRefusal::record($record));
            $this->keep($row, $stepId, $record);

            return ['record' => $record, 'again' => false];
        }

        $claim = $this->claim($row, $stepId);
        if ($claim !== null) {
            return $claim;
        }
        try {
            $facts = self::withSubject(FlowRuns::facts($row, $holder), self::subject($def, $row, null));
            $payload = $this->payload($step['act'], $this->onPath($def, FlowRuns::decode($this->runs->fresh($row)->answers), $facts), $facts) + $sealed;
            $record = isset($step['act']['form'])
                ? $this->file((string) $step['act']['form'], $holder, $payload)
                : $this->service((string) $step['act']['service'], $holder, $payload);
        } catch (\Throwable $e) {
            $this->release($row, $stepId);
            throw $e;
        }
        // A ballot's receipt goes to the voter once, in this answer only (as on the ballot page).
        $receipt = $sealed !== [] && ($record['status'] ?? null) === 'accepted'
            ? app(\App\Domain\Ballots\BallotReceiptHolder::class)->take()?->ballotHash : null;
        $record['pass'] = (int) $row->pass;
        $record['at'] = now()->toIso8601String();
        // Lane Q2: the words of a refusal for a person, at the one place every act record passes.
        $record = self::keptRecord($step, FlowRefusal::record($record));
        $this->keep($row, $stepId, $record);

        return ['record' => $record, 'again' => false] + ($receipt !== null ? ['receipt' => $receipt] : []);
    }

    /**
     * Lane GF3-B: the sealed values of an act request. A step that lists `sealed` keys (a ballot's
     * rankings) takes those values from its screen with the act request itself: they go into the
     * act's payload and are never kept in the run (answers or acts), so the run holds no part of the
     * choice. A step without `sealed` takes none. A sealed step asked without its values is refused
     * before anything is filed, so no rejection entry is written.
     *
     * @return array<string, mixed>
     */
    public static function sealedValues(array $step, ?array $sent): array
    {
        $keys = (array) ($step['act']['sealed'] ?? []);
        if ($keys === []) {
            return [];
        }
        $sent ??= [];
        $json = json_encode($sent);
        if ($json === false || strlen($json) > self::MAX_SEALED_BYTES) {
            throw new FlowRefusal(__('The values are too large.'), 422);
        }
        $out = [];
        foreach ($keys as $k) {
            $v = $sent[$k] ?? null;
            if ($v === null || $v === '' || $v === []) {
                throw new FlowRefusal(__('This step takes its values from its own screen. Use the button on the screen.'), 422);
            }
            $out[$k] = $v;
        }

        return $out;
    }

    /**
     * The record a sealed step keeps: that the step was done and the plain outcome. No audit id,
     * no receipt, no payload. In practice the sample others and the sample count stay too.
     */
    private static function keptRecord(array $step, array $record): array
    {
        if (((array) ($step['act']['sealed'] ?? [])) === []) {
            return $record;
        }
        $keep = ['status', 'form', 'service', 'name', 'who', 'reason', 'citation', 'training', 'pass', 'at', 'practice', 'held'];
        if (! empty($record['practice'])) {
            $keep[] = 'others';
        }

        return array_intersect_key($record, array_flip($keep));
    }

    /** The words of an info step's read service. */
    public function read(array $def, object $row, FlowHolder $holder, string $stepId): array
    {
        $step = $this->runs->shownStep($def, $row, $holder, $stepId);
        // Lane GF7: a server step of a hosted flow reads its data from the host (the lists the step shows).
        if (($step['kind'] ?? null) === 'own' && ! empty($step['server'])) {
            $host = FlowHosts::of($def);
            // Work row W-1028: in practice the host reads inside a rehearsal, so a read that makes a
            // row (the home household of a person) leaves nothing.
            $data = $row->mode === 'practice'
                ? app(Rehearsal::class)->run(fn () => $host->stepData($def, $row, $holder, $stepId))['value']
                : $host->stepData($def, $row, $holder, $stepId);
            if ($data !== null) {
                return $data;
            }
        }
        $svc = $step['read']['service'] ?? null;
        // Lane GF3-B: an own screen may read too (the ballot screens read the race they show).
        if (! in_array($step['kind'] ?? null, ['info', 'own'], true) || ! is_string($svc) || ! isset(self::SERVICES[$svc]) || self::SERVICES[$svc]['writes']) {
            throw new FlowRefusal(__('This step reads nothing.'), 404);
        }
        $answers = fn () => $this->onPath($def, FlowRuns::decode($row->answers), FlowRuns::facts($row, $holder));
        if ($row->mode !== 'practice') {
            return $this->service($svc, $holder, ['subject' => self::subject($def, $row, null), 'answers' => $answers()]);
        }

        // A read of the same sample world was answered a moment ago: the kept answer (lane GF2b).
        $ctx = $this->keepsReads($svc) ? $this->context($def, $row, $holder) : null;
        $worldKey = $ctx !== null ? $this->worldKey($def, $ctx, $stepId) : null;
        $key = $ctx !== null ? self::readKey($worldKey, $svc, $ctx) : null;
        if ($key !== null && is_array($kept = Cache::get($key))) {
            return $kept + ['practice' => true];
        }

        // Practice reads the practice world: the scenario and the run's earlier acts, then nothing stays.
        try {
            $out = app(Rehearsal::class)->run(function () use ($def, $row, $holder, $stepId, $svc, $answers, $ctx, $worldKey, $key) {
                $world = $this->stage($def, $row, $holder, $stepId);
                $value = $this->service($svc, $holder, ['subject' => self::subject($def, $row, $world), 'answers' => $answers()]);
                // The other read steps of this same world are answered now, while the world stands.
                $more = $ctx !== null && $this->replayFaults === 0 ? $this->readsOfWorld($def, $row, $holder, $ctx, $world, $worldKey, [$key => true]) : [];

                return ['value' => $value, 'keep' => $ctx !== null && $this->replayFaults === 0 ? [$key => $value] + $more : []];
            });
        } finally {
            $this->forgetRoles($holder);
        }
        $this->keepReads($out['value']['keep']);

        return $out['value']['value'] + ['practice' => true];
    }

    /** True when the practice answer of a read service may be kept: the switch is on and the service sees only the sample world. */
    private function keepsReads(string $svc): bool
    {
        return (bool) config('flows.practice.keep_reads', true) && ! empty(self::SERVICES[$svc]['sample_only']);
    }

    /**
     * What a practice world of the run is made from, read once per request.
     *
     * @return array{row: object, holder: FlowHolder, scenario: ?array, acts: array, facts: array, stamp: ?string, path: list<string>, answers: array}
     */
    private function context(array $def, object $row, FlowHolder $holder): array
    {
        $facts = FlowRuns::facts($row, $holder);
        $answers = FlowRuns::decode($row->answers);

        return ['row' => $row, 'holder' => $holder,
            'scenario' => is_string($def['practice'] ?? null) ? app(Scenarios::class)->play($def['practice']) : null,
            'acts' => FlowRuns::currentActs($row), 'facts' => $facts, 'stamp' => null,
            'path' => FlowPath::path($def, $answers, $facts), 'answers' => $this->onPath($def, $answers, $facts)];
    }

    /**
     * The earlier acts a practice request at $stepId replays, in flow order: the accepted acts of
     * this pass on the path before the step ($through: and the step itself). A sealed act kept none
     * of its values, so it cannot be replayed (lane GF3-B).
     *
     * @return list<array>
     */
    private function replayed(array $def, array $acts, array $path, string $stepId, bool $through = false): array
    {
        $out = [];
        foreach ($def['steps'] as $s) {
            if ($s['id'] === $stepId && ! $through) {
                break;
            }
            if (($s['kind'] ?? null) === 'act' && in_array($s['id'], $path, true) && ($acts[$s['id']]['status'] ?? null) === 'accepted'
                && ((array) ($s['act']['sealed'] ?? [])) === []) {
                $out[] = $s;
            }
            if ($s['id'] === $stepId) {
                break;
            }
        }

        return $out;
    }

    /**
     * The key of the sample world a practice request at $stepId stands in: everything the world is
     * built from. Two requests with the same key build the same world.
     */
    private function worldKey(array $def, array &$ctx, string $stepId, bool $through = false): string
    {
        $ctx['stamp'] ??= md5((string) json_encode($def)).md5((string) json_encode($ctx['scenario']));
        $replayed = [];
        $after = [];
        foreach ($this->replayed($def, $ctx['acts'], $ctx['path'], $stepId, $through) as $s) {
            $replayed[] = [$s['id'], $this->payload($s['act'], $ctx['answers'], $ctx['facts'])];
            $after[$s['id']] = true;
        }
        $moves = [];
        foreach ((array) ($ctx['scenario']['moves'] ?? []) as $i => $mv) {
            if (! isset($after[$mv['after'] ?? ''])) {
                continue;
            }
            foreach ((array) ($mv['act']['payload'] ?? []) as $k => $ref) {
                if (is_string($ref) && str_starts_with($ref, 'answers.')) {
                    $moves[$i.'.'.$k] = self::dig($ref, ['answers' => $ctx['answers']]);
                }
            }
        }
        $row = $ctx['row'];

        return hash('sha256', (string) json_encode([
            (string) $row->id, (int) $row->pass, (string) $row->subject_ref, $ctx['holder']->key, app()->getLocale(),
            $ctx['stamp'], $replayed, $moves,
        ]));
    }

    /** The key of one kept read: the world, the service, and the answers the service reads. */
    private static function readKey(string $worldKey, string $svc, array $ctx): string
    {
        $uses = array_intersect_key($ctx['answers'], array_flip((array) (self::SERVICES[$svc]['reads_answers'] ?? [])));
        ksort($uses);

        return 'flow-practice-read:'.hash('sha256', $worldKey.'|'.$svc.'|'.json_encode($uses));
    }

    /**
     * The answers of every keepable read step on the path whose world is $worldKey, by read key.
     * Only inside the rehearsal that built that world. A read that fails here is left out: its own
     * request runs it and answers the failure.
     *
     * @param  array<string, true>  $have  read keys answered already
     * @return array<string, array>
     */
    private function readsOfWorld(array $def, object $row, FlowHolder $holder, array $ctx, array $world, string $worldKey, array $have = []): array
    {
        $out = [];
        foreach ($def['steps'] as $s) {
            $svc = $s['read']['service'] ?? null;
            if (! in_array($s['kind'] ?? null, ['info', 'own'], true) || ! is_string($svc) || ! isset(self::SERVICES[$svc]) || self::SERVICES[$svc]['writes']
                || ! $this->keepsReads($svc) || ! in_array($s['id'], $ctx['path'], true)) {
                continue;
            }
            $key = self::readKey($worldKey, $svc, $ctx);
            if (isset($have[$key]) || isset($out[$key]) || $this->worldKey($def, $ctx, $s['id']) !== $worldKey) {
                continue;
            }
            try {
                $out[$key] = $this->service($svc, $holder, ['subject' => self::subject($def, $row, $world), 'answers' => $ctx['answers']]);
            } catch (\Throwable) {
                // Left out.
            }
        }

        return $out;
    }

    /** Keeps read answers, outside the rehearsal (inside one the cache is an overlay that ends with it). */
    private function keepReads(array $reads): void
    {
        foreach ($reads as $key => $value) {
            try {
                Cache::put($key, $value, self::READ_SECONDS);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * Lane GF4: one read service of the allow-list, outside a run. The launch cards ask a flow's own
     * first read whether the person may do the act now (FlowLaunch). It reads the real world only:
     * no run, no practice world. A writing service is refused.
     */
    public function probe(string $svc, FlowHolder $holder, array $payload): array
    {
        if (! isset(self::SERVICES[$svc]) || self::SERVICES[$svc]['writes']) {
            throw new FlowRefusal(__('This service does not read.'), 422);
        }

        return $this->service($svc, $holder, $payload);
    }

    /**
     * The subject of a run, for an act payload (facts.subject.<key>) and for a read service.
     * A real run: the kind and id of its subject_ref ("vote:<uuid>"). A practice run: the keys the
     * scenario's `subject` map names, read from the practice world (so it exists only in a rehearsal).
     *
     * @return array<string, string>
     */
    public static function subject(array $def, object $row, ?array $world): array
    {
        if ($row->mode !== 'practice') {
            $ref = (string) ($row->subject_ref ?? '');

            return preg_match(self::SUBJECT, $ref, $m) || preg_match(self::NAMED, $ref, $m) ? ['kind' => $m[1], 'id' => strtolower($m[2])] : [];
        }
        $scenario = is_string($def['practice'] ?? null) ? app(Scenarios::class)->play($def['practice']) : null;
        $out = [];
        foreach ((array) ($scenario['subject'] ?? []) as $k => $ref) {
            $v = $world === null ? null : self::dig((string) $ref, ['world' => $world['world']]);
            if (is_scalar($v)) {
                $out[(string) $k] = (string) $v;
            }
        }

        return $out;
    }

    /** The facts of a run with the keys of its subject (facts.subject.<key>) beside facts.subject.named. */
    private static function withSubject(array $facts, array $subject): array
    {
        $facts['subject'] = $subject + (array) ($facts['subject'] ?? []);

        return $facts;
    }

    /** A practice world may seat the person in a sample office. The cached roles of the person end with it. */
    private function forgetRoles(FlowHolder $holder): void
    {
        if ($holder->isPerson()) {
            \App\Services\Flows\Practice\Worlds\SampleOffices::forget($holder->user);
        }
    }

    /**
     * Rehearses the act of a step: the same gates and the same answer as the real act, then nothing
     * stays. The record says practice; held effects are counted (what the real act would also
     * have sent or queued).
     */
    public function rehearse(array $def, object $row, FlowHolder $holder, array $step, array $sealed = []): array
    {
        $act = $step['act'];
        $base = isset($act['form'])
            ? ['form' => FormRegistry::canonical((string) $act['form'])] + $this->formMeta((string) $act['form'])
            : ['service' => $act['service'] ?? null];
        $blocked = $this->practiceBlock($act, $def);
        if ($blocked !== []) {
            return $base + ['status' => 'practice_unavailable', 'practice' => true,
                'reason' => __('Practice is not available for this step. Nothing was filed.')];
        }
        try {
            $out = app(Rehearsal::class)->run(function () use ($def, $row, $holder, $step, $sealed) {
                try {
                    $world = $this->stage($def, $row, $holder, $step['id']);
                    $record = $this->actOnce($def, $row, $holder, $step['act'], $world, $sealed);
                    if (($record['status'] ?? null) === 'accepted') {
                        $record['others'] = $this->moves($def, $row, $holder, $step['id'], $world);
                    }
                    // A sample ballot's receipt means nothing outside the rehearsal: it never leaves.
                    app(\App\Domain\Ballots\BallotReceiptHolder::class)->take();
                    // The reads of the screens after this act, while the world stands (lane GF2b). The
                    // world here is the one a later read builds: the scenario, the earlier acts, this
                    // act and its moves. A sealed act is not replayed later, so nothing is kept after it.
                    if (($record['status'] ?? null) === 'accepted' && $sealed === [] && ((array) ($step['act']['sealed'] ?? [])) === []
                        && $this->replayFaults === 0 && config('flows.practice.keep_reads', true)) {
                        $record['_reads'] = $this->readsAfter($def, $row, $holder, $step['id'], $world);
                    }

                    return $record;
                } catch (\Throwable $e) {
                    report($e);

                    return ['status' => 'error', 'reason' => __('This step could not run in practice. Nothing was filed.')];
                }
            });
        } finally {
            $this->forgetRoles($holder);
        }
        $record = $out['value'];
        $this->keepReads((array) ($record['_reads'] ?? []));
        unset($record['audit'], $record['_reads']);

        return $base + $record + ['practice' => true, 'held' => $out['held']];
    }

    /**
     * Why an act cannot be rehearsed: the uncontainable calls in its form's code, and in the code
     * of the forms the flow's scenario moves file. Empty: it can.
     *
     * @return list<string>
     */
    public function practiceBlock(array $act, ?array $def = null): array
    {
        // Lane GF3-B: a service that files engine forms names them (`forms`); they are scanned too.
        $forms = isset($act['form']) ? [(string) $act['form']] : (array) (self::SERVICES[$act['service'] ?? '']['forms'] ?? []);
        $out = [];
        foreach ($forms as $form) {
            try {
                array_push($out, ...app(RehearsalScan::class)->form($form));
            } catch (\InvalidArgumentException) {
                $out[] = 'not a form';
            }
        }

        return $out;
    }

    /**
     * Builds the practice world for a request at $stepId: the scenario, then the run's earlier
     * accepted acts of this pass in flow order (each with the scenario moves after it). Only inside
     * a rehearsal.
     */
    private function stage(array $def, object $row, FlowHolder $holder, string $stepId): array
    {
        $world = ['cast' => [], 'world' => []];
        $this->replayFaults = 0;
        $scenario = is_string($def['practice'] ?? null) ? app(Scenarios::class)->play($def['practice']) : null;
        if ($scenario !== null) {
            $world = app(Scenarios::class)->build($scenario, $holder);
        }
        $facts = FlowRuns::facts($row, $holder);
        $path = FlowPath::path($def, FlowRuns::decode($row->answers), $facts);
        foreach ($this->replayed($def, FlowRuns::currentActs($row), $path, $stepId) as $s) {
            try {
                $this->actOnce($def, $row, $holder, $s['act'], $world);
                $this->moves($def, $row, $holder, $s['id'], $world);
            } catch (\Throwable $e) {
                $this->replayFaults++;
                report($e);
            }
        }

        return $world;
    }

    /**
     * The answers of the read steps that stand in the world just after the accepted act of $stepId,
     * by read key. The run is read as it will be kept: the act accepted, its outcome its answer.
     *
     * @return array<string, array>
     */
    private function readsAfter(array $def, object $row, FlowHolder $holder, string $stepId, array $world): array
    {
        $after = clone $row;
        $acts = FlowRuns::decode($row->acts);
        $acts[$stepId] = ['status' => 'accepted', 'pass' => (int) $row->pass];
        $answers = FlowRuns::decode($row->answers);
        $answers[$stepId] = ['status' => 'accepted'];
        $after->acts = FlowRuns::encode($acts);
        $after->answers = FlowRuns::encode($answers);
        $ctx = $this->context($def, $after, $holder);

        return $this->readsOfWorld($def, $after, $holder, $ctx, $world, $this->worldKey($def, $ctx, $stepId, true));
    }

    /** Runs one act of the run's holder with the run's answers. */
    private function actOnce(array $def, object $row, FlowHolder $holder, array $act, array $world, array $sealed = []): array
    {
        $facts = self::withSubject(FlowRuns::facts($row, $holder), self::subject($def, $row, $world));
        $payload = $this->payload($act, $this->onPath($def, FlowRuns::decode($row->answers), $facts), $facts) + $sealed;

        return isset($act['form'])
            ? $this->file((string) $act['form'], $holder, $payload)
            : $this->service((string) $act['service'], $holder, $payload);
    }

    /**
     * The scripted moves of the simulated others after an act step: each cast member files the
     * move's act through the same engine and gates.
     *
     * @return list<array<string, mixed>>
     */
    private function moves(array $def, object $row, FlowHolder $holder, string $after, array $world): array
    {
        $scenario = is_string($def['practice'] ?? null) ? app(Scenarios::class)->play($def['practice']) : null;
        $out = [];
        $answers = $this->onPath($def, FlowRuns::decode($row->answers), FlowRuns::facts($row, $holder));
        $scope = ['answers' => $answers, 'world' => $world['world'],
            'cast' => array_map(fn ($c) => ['id' => (string) $c['user']->getKey()], $world['cast'])];
        foreach ((array) ($scenario['moves'] ?? []) as $mv) {
            if (($mv['after'] ?? null) !== $after || ! isset($world['cast'][$mv['by'] ?? ''])) {
                continue;
            }
            $cast = $world['cast'][$mv['by']];
            $payload = [];
            foreach ((array) ($mv['act']['payload'] ?? []) as $k => $ref) {
                $payload[$k] = self::dig((string) $ref, $scope);
            }
            $payload = array_merge($payload, (array) ($mv['act']['fixed'] ?? []));
            $by = FlowHolder::person($cast['user']);
            $r = isset($mv['act']['form'])
                ? $this->file((string) $mv['act']['form'], $by, $payload)
                : $this->service((string) $mv['act']['service'], $by, $payload);
            unset($r['audit']);
            // Lane GF4: the move's own label key says what the sample person did ("{by} voted yes").
            $out[] = ['by' => $cast['name']] + (is_string($mv['label'] ?? null) ? ['label' => $mv['label']] : []) + $r;
        }

        return $out;
    }

    /**
     * The answers of the steps on the run's path now, and the extra answers. An answer of a step the
     * person left by going Back and taking the other branch never reaches an act.
     */
    public function onPath(array $def, array $answers, array $facts): array
    {
        $keep = array_merge(FlowPath::path($def, $answers, $facts), (array) ($def['extra_answers'] ?? []));

        return array_intersect_key($answers, array_flip($keep));
    }

    /**
     * The payload: refs read from the answers and facts, then the fixed values. A payload value may
     * be a list of refs: the first one that holds a value gives it (the ranked ballot reads the race
     * of the which-race step, else the race step's one race).
     */
    public function payload(array $act, array $answers, array $facts): array
    {
        $out = [];
        $scope = ['answers' => $answers, 'facts' => $facts];
        foreach ((array) ($act['payload'] ?? []) as $k => $ref) {
            $v = null;
            foreach (is_array($ref) ? $ref : [$ref] as $one) {
                $v = Condition::read($one, $scope);
                if ($v !== null && $v !== '' && $v !== []) {
                    break;
                }
            }
            // values: an option value is kebab-case; the form may take another spelling
            // (constitutional-major is filed as constitutional_major).
            $map = $act['values'][$k] ?? null;
            if (is_array($map) && is_string($v) && array_key_exists($v, $map)) {
                $v = $map[$v];
            }
            $out[$k] = $v;
        }

        // A fixed value a person reads (the sample cause of a practice act) is in the language of the reader. A code stays.
        return array_merge($out, Words::of((array) ($act['fixed'] ?? [])));
    }

    /**
     * Claims the act under a row lock. Answers the kept record when the act is already accepted
     * (or still running) in this pass; null when this request may run it.
     */
    private function claim(object $row, string $stepId): ?array
    {
        return DB::transaction(function () use ($row, $stepId) {
            $fresh = DB::table(FlowRuns::TABLE)->where('id', $row->id)->lockForUpdate()->first();
            $acts = FlowRuns::decode($fresh->acts);
            $cur = $acts[$stepId] ?? null;
            $pass = (int) $fresh->pass;
            if (is_array($cur) && (int) ($cur['pass'] ?? 0) === $pass) {
                if (($cur['status'] ?? null) === 'accepted') {
                    return ['record' => $cur, 'again' => true];
                }
                if (($cur['status'] ?? null) === 'filing' && now()->diffInSeconds(\Illuminate\Support\Carbon::parse($cur['at'] ?? '2000-01-01'), true) < self::CLAIM_SECONDS) {
                    return ['record' => ['status' => 'filing', 'pass' => $pass], 'again' => true];
                }
            }
            $acts[$stepId] = ['status' => 'filing', 'pass' => $pass, 'at' => now()->toIso8601String()];
            $this->runs->write($row->id, ['acts' => FlowRuns::encode($acts)]);

            return null;
        });
    }

    private function release(object $row, string $stepId): void
    {
        DB::transaction(function () use ($row, $stepId) {
            $fresh = DB::table(FlowRuns::TABLE)->where('id', $row->id)->lockForUpdate()->first();
            $acts = FlowRuns::decode($fresh->acts);
            if (($acts[$stepId]['status'] ?? null) === 'filing') {
                unset($acts[$stepId]);
                $this->runs->write($row->id, ['acts' => FlowRuns::encode($acts)]);
            }
        });
    }

    /** Keeps the record of the act and its outcome as the step's answer, so a later step may branch on it. */
    private function keep(object $row, string $stepId, array $record): void
    {
        DB::transaction(function () use ($row, $stepId, $record) {
            $fresh = DB::table(FlowRuns::TABLE)->where('id', $row->id)->lockForUpdate()->first();
            $acts = FlowRuns::decode($fresh->acts);
            $answers = FlowRuns::decode($fresh->answers);
            $acts[$stepId] = $record;
            $answers[$stepId] = ['status' => $record['status']];
            $this->runs->write($row->id, ['acts' => FlowRuns::encode($acts), 'answers' => FlowRuns::encode($answers)]);
        });
    }

    /** Files a real form through the engine. Every gate of the engine stands. */
    private function file(string $formId, FlowHolder $holder, array $payload): array
    {
        $canonical = FormRegistry::canonical($formId);
        $base = ['form' => $canonical] + $this->formMeta($canonical);
        if (! $holder->isPerson()) {
            return $base + ['status' => 'refused', 'reason' => __('Sign in first. A form is filed by a person.'), 'citation' => null];
        }
        try {
            $result = app(ConstitutionalEngine::class)->file($canonical, $holder->user, $payload);
        } catch (TrainingRequired $e) {
            return $base + [
                'status' => 'refused', 'reason' => $e->getMessage(), 'citation' => $e->citationForAPerson(),
                'training' => $e->trainingRequired(),
            ];
        } catch (ConstitutionalViolation $e) {
            return $base + ['status' => 'refused', 'reason' => $e->getMessage(), 'citation' => $e->citationForAPerson()];
        }
        $entry = $result->entry;

        return $base + ['status' => 'accepted', 'audit' => $entry->getKey() !== null ? (string) $entry->getKey() : null];
    }

    /** The value at a dotted ref in a scenario scope (answers, world, cast), or null. */
    private static function dig(string $ref, array $scope): mixed
    {
        $v = $scope;
        foreach (explode('.', $ref) as $part) {
            if (! is_array($v) || ! array_key_exists($part, $v)) {
                return null;
            }
            $v = $v[$part];
        }

        return $v;
    }

    /** @return array{name: string, who: list<string>} */
    private function formMeta(string $formId): array
    {
        $meta = FormRegistry::meta($formId);

        return ['name' => $meta['name'], 'who' => array_values($meta['roles'])];
    }

    /** Runs one allow-listed service for the holder. */
    private function service(string $id, FlowHolder $holder, array $payload): array
    {
        if (! isset(self::SERVICES[$id])) {
            throw new FlowRefusal(__('This service is not on the allow-list.'), 422);
        }
        if (! $holder->isPerson()) {
            return ['service' => $id, 'status' => 'refused', 'reason' => __('Sign in first.')];
        }
        $uid = (string) $holder->user->getKey();
        $tz = (string) ($holder->user->timezone ?? 'UTC') ?: 'UTC';

        return match ($id) {
            'tasks.add' => $this->tasksAdd($uid, $tz, $payload),
            'tasks.read' => ['service' => $id, 'status' => 'read', 'words' => app(SpokenTasks::class)->due($uid, 'all', $tz)],
            'chamber.floor', 'chamber.quorum', 'chamber.threshold', 'chamber.result' => app(Civic\ChamberVoteGuide::class)->read($id, $holder->user, $payload),
            'court.docket' => app(Civic\CourtHearingGuide::class)->read($holder->user, $payload),
            default => ['service' => $id] + app(self::SERVICES[$id]['class'])->run($id, $holder, $payload),
        };
    }

    private function tasksAdd(string $uid, string $tz, array $payload): array
    {
        $title = trim((string) ($payload['title'] ?? ''));
        if ($title === '') {
            return ['service' => 'tasks.add', 'status' => 'refused', 'reason' => __('Tell me what the task is.')];
        }

        // The task service reads a day said at the end of the words as the due day.
        $day = in_array($payload['day'] ?? null, ['today', 'tomorrow'], true) ? ' '.$payload['day'] : '';

        return ['service' => 'tasks.add', 'status' => 'accepted', 'words' => app(SpokenTasks::class)->add($uid, $title.$day, $tz)];
    }
}
