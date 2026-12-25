<?php

namespace App\Services\Legislature;

use App\Support\ReaderLanguage;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * W-0692 (lane minutes-rooms): the draft minutes of one legislature session, built from the
 * record.
 *
 * The draft lists attendance, each motion with its mover, each vote with its recorded counts,
 * its roll call and its outcome, and each act adopted, in the order they happened. It comes
 * back as structured data and as a readable text.
 *
 * Every count is read from the stored rows (chamber_vote_tallies, vote_casts,
 * session_attendance). The draft text is never read back. publishedBody() builds the text
 * again from the record when the minutes are published, so an edit to a draft cannot change a
 * recorded count. The Speaker adds an addendum below it.
 *
 * Every query is bounded by one session: its attendance rows, its motions, and the votes of
 * its legislature that were held in it (read through the legislature_id index). The minutes
 * state 'Guests present: n' when guests with no account were admitted to the chamber call
 * while the session sat (setup flow G9); a guest holds no act in them.
 */
class MinutesDraftBuilder
{
    /** The most names read for one roll call. The largest chamber has fewer serving members. */
    private const ROLL_CALL_LIMIT = 5000;

    /** How many ids go into one whereIn list. */
    private const ID_BATCH = 1000;

    /** The words that start the Speaker's addendum in the published minutes. */
    public const ADDENDUM_HEADING = 'Addendum from the Speaker';

    /**
     * Build the draft from the record. Nothing is written.
     *
     * @return array{session: array, attendance: array, events: list<array>, text: string}
     */
    public function build(string $sessionId): array
    {
        $session = DB::table('legislature_sessions')->where('id', $sessionId)->first();
        if ($session === null) {
            throw new InvalidArgumentException(__('Unknown session.'));
        }

        $attendanceRows = DB::table('session_attendance')->where('session_id', $sessionId)->get(['member_id', 'status']);
        $motions = DB::table('motions')->where('session_id', $sessionId)->whereNull('deleted_at')
            ->orderBy('created_at')->orderBy('id')
            ->get(['id', 'moved_by_member_id', 'kind', 'text', 'status', 'vote_id', 'bill_id', 'created_at']);

        // The votes held in this session, read through the legislature index, plus any vote a
        // motion of this session names.
        $votes = DB::table('chamber_votes')
            ->where('legislature_id', $session->legislature_id)
            ->whereIn('status', ['open', 'closed', 'void'])
            ->where('held_in_session_id', $sessionId)
            ->get(['id', 'votable_type', 'votable_id', 'vote_type', 'vote_method', 'threshold_basis', 'serving_snapshot', 'opened_at', 'decided_at', 'outcome', 'status', 'speaker_tiebreak'])
            ->keyBy('id');
        $missing = $motions->pluck('vote_id')->filter()->map(fn ($id) => (string) $id)
            ->reject(fn ($id) => $votes->has($id))->values()->all();
        if ($missing !== []) {
            foreach (DB::table('chamber_votes')->whereIn('id', $missing)
                ->get(['id', 'votable_type', 'votable_id', 'vote_type', 'vote_method', 'threshold_basis', 'serving_snapshot', 'opened_at', 'decided_at', 'outcome', 'status', 'speaker_tiebreak']) as $vote) {
                $votes->put((string) $vote->id, $vote);
            }
        }

        $voteIds = $votes->keys()->map(fn ($id) => (string) $id)->all();
        $tallies = $voteIds === [] ? collect() : DB::table('chamber_vote_tallies')->whereIn('vote_id', $voteIds)
            ->orderBy('lane')->get(['vote_id', 'lane', 'serving', 'required_yes', 'present', 'yes', 'no', 'abstain', 'passed'])
            ->groupBy('vote_id');

        $casts = [];
        foreach ($voteIds as $voteId) {
            $casts[$voteId] = DB::table('vote_casts')->where('vote_id', $voteId)
                ->orderBy('cast_at')->orderBy('id')->limit(self::ROLL_CALL_LIMIT)
                ->get(['member_id', 'value', 'is_tiebreak'])->all();
        }

        // Names: one bounded read of the members and their chosen public names.
        $memberIds = $attendanceRows->pluck('member_id')
            ->merge($motions->pluck('moved_by_member_id'))
            ->merge(collect($casts)->flatten(1)->pluck('member_id'))
            ->filter()->map(fn ($id) => (string) $id)->unique()->values()->all();
        $names = $this->memberNames($memberIds);

        $billTitles = $this->billTitles($votes->where('votable_type', 'bill')->pluck('votable_id')
            ->merge($motions->pluck('bill_id'))->filter()->map(fn ($id) => (string) $id)->unique()->values()->all());

        $attendance = $this->attendance($attendanceRows, $names);

        $events = [];
        $index = 0;
        foreach ($motions as $motion) {
            $events[] = [
                'type' => 'motion',
                'at' => $this->iso($motion->created_at),
                'motion_id' => (string) $motion->id,
                'mover' => $names[(string) $motion->moved_by_member_id]['name'] ?? 'Member',
                'kind' => (string) $motion->kind,
                'text' => (string) $motion->text,
                'status' => (string) $motion->status,
                'bill' => $motion->bill_id !== null ? ($billTitles[(string) $motion->bill_id] ?? null) : null,
                '_ts' => $this->ts($motion->created_at),
                '_rank' => 0,
                '_i' => $index++,
            ];
        }
        foreach ($votes as $voteId => $vote) {
            $at = $this->iso($vote->decided_at ?? $vote->opened_at);
            $subject = match ((string) $vote->votable_type) {
                'motion' => 'motion',
                'bill' => $billTitles[(string) $vote->votable_id] ?? 'bill',
                default => str_replace('_', ' ', (string) $vote->vote_type),
            };
            $lanes = [];
            foreach ($tallies->get($voteId, collect()) as $tally) {
                $lanes[] = [
                    'lane' => (string) $tally->lane,
                    'serving' => (int) $tally->serving,
                    'required_yes' => (int) $tally->required_yes,
                    'present' => $tally->present !== null ? (int) $tally->present : null,
                    'yes' => (int) $tally->yes,
                    'no' => (int) $tally->no,
                    'abstain' => (int) $tally->abstain,
                    'passed' => $tally->passed === null ? null : (bool) $tally->passed,
                ];
            }
            $roll = [];
            foreach ($casts[(string) $voteId] ?? [] as $cast) {
                $roll[] = [
                    'name' => $names[(string) $cast->member_id]['name'] ?? 'Member',
                    'value' => $cast->value !== null ? (string) $cast->value : 'ranking',
                    'tiebreak' => (bool) $cast->is_tiebreak,
                ];
            }
            $events[] = [
                'type' => 'vote',
                'at' => $at,
                'vote_id' => (string) $voteId,
                'subject' => $subject,
                'subject_type' => (string) $vote->votable_type,
                'vote_type' => (string) $vote->vote_type,
                'method' => (string) $vote->vote_method,
                'threshold' => (string) $vote->threshold_basis,
                'serving' => (int) $vote->serving_snapshot,
                'lanes' => $lanes,
                'outcome' => $vote->outcome !== null ? (string) $vote->outcome : ((string) $vote->status === 'open' ? 'open' : (string) $vote->status),
                'speaker_tiebreak' => (bool) $vote->speaker_tiebreak,
                'roll_call' => $roll,
                '_ts' => $this->ts($vote->decided_at ?? $vote->opened_at),
                '_rank' => 1,
                '_i' => $index++,
            ];
            if ($vote->outcome === 'adopted' && (string) $vote->votable_type !== 'motion') {
                $events[] = [
                    'type' => 'act',
                    'at' => $at,
                    'vote_id' => (string) $voteId,
                    'title' => $subject,
                    'vote_type' => (string) $vote->vote_type,
                    '_ts' => $this->ts($vote->decided_at ?? $vote->opened_at),
                    '_rank' => 2,
                    '_i' => $index++,
                ];
            }
        }

        // The order they happened. Same moment: a motion, then its vote, then the act.
        usort($events, fn (array $a, array $b) => [$a['_ts'], $a['_rank'], $a['_i']] <=> [$b['_ts'], $b['_rank'], $b['_i']]);
        $events = array_map(function (array $e) {
            unset($e['_ts'], $e['_rank'], $e['_i']);

            return $e;
        }, $events);

        $head = [
            'id' => (string) $session->id,
            'legislature_id' => (string) $session->legislature_id,
            'session_no' => (int) $session->session_no,
            'status' => (string) $session->status,
            'opened_at' => $this->iso($session->opened_at ?? null),
            'adjourned_at' => $this->iso($session->adjourned_at ?? null),
            'quorum_met' => $session->quorum_met === null ? null : (bool) $session->quorum_met,
            'quorum_required' => $session->quorum_required !== null ? (int) $session->quorum_required : null,
            'serving_at_open' => $session->serving_at_open !== null ? (int) $session->serving_at_open : null,
            'guests_present' => $this->guestsPresent($session),
        ];

        return [
            'session' => $head,
            'attendance' => $attendance,
            'events' => $events,
            'text' => $this->render($head, $attendance, $events),
        ];
    }

    /**
     * Build the draft and keep it in session_minutes_drafts. Returns the draft with its
     * build time.
     */
    public function store(string $sessionId, ?string $publishedRecordId = null): array
    {
        $draft = $this->build($sessionId);
        $now = now();
        $row = [
            'legislature_id' => $draft['session']['legislature_id'],
            'draft' => json_encode(['session' => $draft['session'], 'attendance' => $draft['attendance'], 'events' => $draft['events']]),
            'text' => $draft['text'],
            'built_at' => $now,
            'updated_at' => $now,
        ];
        if ($publishedRecordId !== null) {
            $row['published_record_id'] = $publishedRecordId;
        }

        if (Schema::hasTable('session_minutes_drafts')) {
            $exists = DB::table('session_minutes_drafts')->where('session_id', $sessionId)->exists();
            if ($exists) {
                DB::table('session_minutes_drafts')->where('session_id', $sessionId)->update($row);
            } else {
                DB::table('session_minutes_drafts')->insert($row + ['id' => (string) Str::uuid(), 'session_id' => $sessionId, 'created_at' => $now]);
            }
        }

        return $draft + ['built_at' => $now->toIso8601String()];
    }

    /** The kept draft of a session, or null when none was built. */
    public function stored(string $sessionId): ?array
    {
        if (! Schema::hasTable('session_minutes_drafts')) {
            return null;
        }
        $row = DB::table('session_minutes_drafts')->where('session_id', $sessionId)->first();
        if ($row === null) {
            return null;
        }
        $data = json_decode((string) $row->draft, true) ?: [];

        return $data + ['text' => (string) $row->text, 'built_at' => $this->iso($row->built_at),
            'published_record_id' => $row->published_record_id !== null ? (string) $row->published_record_id : null];
    }

    /**
     * The text of the published minutes: the record, read again now, then the Speaker's
     * addendum. A draft text sent with the form is never used here.
     */
    public function publishedBody(string $sessionId, ?string $addendum): string
    {
        $body = $this->build($sessionId)['text'];
        $addendum = trim((string) $addendum);
        if ($addendum !== '') {
            $body .= "\n\n".self::ADDENDUM_HEADING."\n".$addendum;
        }

        return $body;
    }

    // -------------------------------------------------------------------------

    /** @return array<string, array{name: string, seat: ?int}> keyed by member id */
    private function memberNames(array $memberIds): array
    {
        $out = [];
        foreach (array_chunk($memberIds, self::ID_BATCH) as $chunk) {
            $members = DB::table('legislature_members')->whereIn('id', $chunk)->get(['id', 'user_id', 'seat_no']);
            $userIds = $members->pluck('user_id')->filter()->map(fn ($id) => (string) $id)->unique()->values()->all();
            $display = $userIds === [] ? collect() : DB::table('users')->whereIn('id', $userIds)->pluck('display_name', 'id');
            foreach ($members as $member) {
                $name = trim((string) ($display[(string) $member->user_id] ?? ''));
                $out[(string) $member->id] = ['name' => $name !== '' ? $name : 'Member', 'seat' => $member->seat_no !== null ? (int) $member->seat_no : null];
            }
        }

        return $out;
    }

    /**
     * Setup flow G9 (W-0785, W-0790): how many guests with no account were admitted to the call
     * of the chamber while the session sat. A guest counts when the host admitted the seat before
     * the session closed and the seat did not end before it opened. One room, read through the
     * room index of guest_call_seats. 0 on a box without guest calls or before the session opens.
     */
    private function guestsPresent(object $session): int
    {
        if (($session->opened_at ?? null) === null || ! Schema::hasTable('guest_call_seats')) {
            return 0;
        }
        $opened = Carbon::parse($session->opened_at);
        $closed = ($session->adjourned_at ?? null) !== null ? Carbon::parse($session->adjourned_at) : now();

        return (int) DB::table('guest_call_seats')
            ->where('room_kind', 'legislature')
            ->where('room_entity_id', (string) $session->legislature_id)
            ->whereNotNull('admitted_at')
            ->where('admitted_at', '<=', $closed)
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $opened))
            ->count();
    }

    /** @return array<string, string> bill title keyed by bill id */
    private function billTitles(array $billIds): array
    {
        if ($billIds === [] || ! Schema::hasTable('bills')) {
            return [];
        }
        $out = [];
        foreach (array_chunk($billIds, self::ID_BATCH) as $chunk) {
            foreach (DB::table('bills')->whereIn('id', $chunk)->get(['id', 'title']) as $bill) {
                $out[(string) $bill->id] = (string) $bill->title;
            }
        }

        return $out;
    }

    private function attendance($rows, array $names): array
    {
        $counts = ['present' => 0, 'compelled' => 0, 'excused' => 0, 'absent' => 0];
        $members = [];
        foreach ($rows as $row) {
            $status = (string) $row->status;
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            $members[] = ['name' => $names[(string) $row->member_id]['name'] ?? 'Member', 'seat' => $names[(string) $row->member_id]['seat'] ?? null, 'status' => $status];
        }
        usort($members, fn ($a, $b) => [$a['seat'] ?? PHP_INT_MAX, $a['name']] <=> [$b['seat'] ?? PHP_INT_MAX, $b['name']]);

        return $counts + ['members' => $members];
    }

    private function render(array $head, array $attendance, array $events): string
    {
        $lines = [];
        $lines[] = 'Minutes of session '.$head['session_no'];
        $lines[] = __('This part is read from the record. Its counts cannot be edited.');
        $lines[] = __('Opened: :opened_at. Closed: :adjourned_at.', ['opened_at' => $head['opened_at'] ?? 'not opened', 'adjourned_at' => $head['adjourned_at'] ?? 'when these minutes are published']);
        $present = $attendance['present'] + $attendance['compelled'];
        $quorum = match ($head['quorum_met']) {
            true => 'met',
            false => 'not met',
            default => 'not counted',
        };
        $lines[] = trans_choice('{1} Quorum: :quorum. :present of :serving_at_open serving member present. Quorum needs :quorum_required.|[2,*] Quorum: :quorum. :present of :serving_at_open serving members present. Quorum needs :quorum_required.', (int) ($head['serving_at_open'] ?? count($attendance['members'])), ['quorum' => $quorum, 'present' => $present, 'serving_at_open' => ($head['serving_at_open'] ?? count($attendance['members'])), 'quorum_required' => $head['quorum_required'] ?? '-']);
        if (($head['guests_present'] ?? 0) > 0) {
            // Guests have no account and no seat. They hold no act in the minutes, only this count.
            $lines[] = __('Guests present: :guests_present.', ['guests_present' => $head['guests_present']]);
        }
        $lines[] = '';
        $lines[] = 'Attendance';
        foreach (['present' => 'Present', 'compelled' => 'Compelled to attend', 'excused' => 'Excused', 'absent' => 'Absent'] as $status => $label) {
            $who = array_column(array_filter($attendance['members'], fn ($m) => $m['status'] === $status), 'name');
            if ($who !== []) {
                $lines[] = '- '.$label.' ('.count($who).'): '.ReaderLanguage::list($who).'.';
            }
        }
        if ($attendance['members'] === []) {
            $lines[] = '- No attendance was recorded.';
        }
        $lines[] = '';
        $lines[] = 'Proceedings, in the order they happened';
        if ($events === []) {
            $lines[] = __('No motion, vote or act was recorded.');
        }
        $n = 0;
        foreach ($events as $event) {
            $n++;
            $when = $event['at'] !== null ? $event['at'].' ' : '';
            if ($event['type'] === 'motion') {
                $line = $n.'. '.$when.'Motion by '.$event['mover'].' ('.str_replace('_', ' ', $event['kind']).'): '.$event['text'];
                if ($event['bill'] !== null) {
                    $line .= ' Bill: '.$event['bill'].'.';
                }
                $lines[] = $line.' Status: '.$event['status'].'.';
            } elseif ($event['type'] === 'vote') {
                $lines[] = $n.'. '.$when.'Vote on '.$event['subject'].'. Needs a '.$event['threshold'].' of '.$event['serving'].' serving members. Outcome: '.$event['outcome'].'.';
                foreach ($event['lanes'] as $lane) {
                    $label = match ($lane['lane']) {
                        'type_a' => 'Population chamber',
                        'type_b' => 'Equal chamber',
                        default => 'Count',
                    };
                    $lines[] = __('   :label: yes :yes, no :no, abstain :abstain. Needed :required_yes yes of :serving serving.', ['label' => $label, 'yes' => $lane['yes'], 'no' => $lane['no'], 'abstain' => $lane['abstain'], 'required_yes' => $lane['required_yes'], 'serving' => $lane['serving']]);
                }
                if ($event['speaker_tiebreak']) {
                    $lines[] = '   '.__('The Speaker broke a tie.');
                }
                if ($event['roll_call'] !== []) {
                    $groups = [];
                    foreach ($event['roll_call'] as $cast) {
                        $groups[$cast['value']][] = $cast['name'].($cast['tiebreak'] ? ' (tie-break)' : '');
                    }
                    $parts = [];
                    foreach ($groups as $value => $who) {
                        $parts[] = $value.': '.ReaderLanguage::list($who);
                    }
                    $lines[] = '   '.__('Roll call. :parts.', ['parts' => implode('. ', $parts)]);
                }
            } else {
                $lines[] = $n.'. '.$when.'Act adopted: '.$event['title'].' ('.str_replace('_', ' ', $event['vote_type']).').';
            }
        }

        return implode("\n", $lines);
    }

    /** Seconds since 1970, for ordering. A missing time sorts last. */
    private function ts($value): int
    {
        return ($value === null || $value === '') ? PHP_INT_MAX : Carbon::parse($value)->getTimestamp();
    }

    private function iso($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse($value)->utc()->format('Y-m-d H:i').' UTC';
    }
}
