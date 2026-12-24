<?php

namespace App\Services\Notifier;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-0918: civic events reach the person.
 *
 * Six civic events each raise one P2 signal, through the one notifier, to the people the event
 * concerns. The notifier applies the rules of each person, quiet hours first. The phone notice
 * opens the item (W-0919).
 *
 *   ballot      a ballot window opens (the open ballot or the ranked ballot of an election): the
 *               residents of its place who hold the right to vote
 *   vote        a chamber vote is called: the serving members of the legislature or the committee
 *   meeting     a committee meeting is called: the members seated on the committee
 *   hearing     a hearing is set in a case: the parties, the person who filed, the judges of the panel
 *   jury        a jury order draws jurors: the people summoned
 *   petition    a petition reaches its threshold: the person who made it and the people who signed it
 *
 * Every read goes by the id of the election, the body, the case or the petition, in bounded chunks,
 * never over every account. Only real accounts are reached (AudienceMembers::people). The words of
 * a signal name the event, never how anyone voted.
 */
class CivicSignals
{
    public const SOURCES = ['ballot' => 'civic_ballot', 'vote' => 'civic_vote', 'meeting' => 'civic_meeting',
        'hearing' => 'civic_hearing', 'jury' => 'civic_jury', 'petition' => 'civic_petition'];

    private const CHUNK = 500;

    /**
     * The hook a civic service calls: the signal is raised after the change is committed, and a fault of
     * the signal never undoes or stops the civic act.
     */
    public static function after(string $event, string $id): void
    {
        DB::afterCommit(fn () => rescue(fn () => app(self::class)->{$event}($id), null, false));
    }

    /** A ballot window of an election opened. */
    public function ballotOpened(string $electionId): ?string
    {
        $e = $this->row('elections', $electionId, ['id', 'jurisdiction_id', 'status']);
        if ($e === null || ! in_array($e->status, ['approval_open', 'ranked_open'], true)) {
            return null;
        }
        $people = $this->keyset(fn () => DB::table('residency_confirmations')->where('jurisdiction_id', $e->jurisdiction_id)
            ->where('is_active', true)->where('voting_right_active', true), 'user_id');
        $ranked = $e->status === 'ranked_open';

        return $this->raise('ballot', $people, fn () => __('A ballot is open'),
            fn () => $ranked ? __('The ranked ballot of an election in your place is open. You can rank the finalists now.')
                : __('The open ballot of an election in your place is open. You can mark the candidates you approve now.'),
            'ballot:'.$e->id.':'.$e->status, '/elections/'.$e->id.($ranked ? '/ranked-ballot' : '/open-ballot'));
    }

    /** A chamber vote was called: a floor vote of a legislature or a vote of a committee. */
    public function voteCalled(string $voteId): ?string
    {
        $v = $this->row('chamber_votes', $voteId, ['id', 'body_type', 'body_id', 'legislature_id']);
        if ($v === null) {
            return null;
        }
        if ($v->body_type === 'committee') {
            return $this->raise('vote', $this->committeeMembers((string) $v->body_id), fn () => __('A committee vote is called'),
                fn () => __('A vote is open in a committee you sit on. Cast your vote before it closes.'), 'vote:'.$v->id, '/committees/'.$v->body_id);
        }
        if ($v->body_type !== 'legislature' || $v->legislature_id === null) {
            return null;
        }

        return $this->raise('vote', $this->legislatureMembers((string) $v->legislature_id), fn () => __('A chamber vote is called'),
            fn () => __('A vote is open in your legislature. Cast your vote before it closes.'), 'vote:'.$v->id, '/legislatures/'.$v->legislature_id);
    }

    /** A committee meeting was called. */
    public function meetingCalled(string $meetingId): ?string
    {
        $m = $this->row('committee_meetings', $meetingId, ['id', 'committee_id', 'scheduled_for']);
        if ($m === null) {
            return null;
        }

        return $this->raise('meeting', $this->committeeMembers((string) $m->committee_id), fn () => __('A committee meeting is called'),
            fn () => __('A meeting of a committee you sit on is called for :when (UTC).', ['when' => substr((string) $m->scheduled_for, 0, 16)]),
            'meeting:'.$m->id, '/rooms/committee/'.$m->id);
    }

    /** A hearing was set in a case. */
    public function hearingSet(string $caseId): ?string
    {
        $c = $this->row('cases', $caseId, ['id', 'panel_id', 'filed_by_user_id', 'filed_on_behalf_of_user_id']);
        if ($c === null) {
            return null;
        }
        $people = array_filter([(string) $c->filed_by_user_id, (string) $c->filed_on_behalf_of_user_id]);
        if (Schema::hasTable('case_parties')) {
            $people = [...$people, ...$this->keyset(fn () => DB::table('case_parties')->where('case_id', $c->id)->where('status', 'active')
                ->whereNull('deleted_at')->whereNotNull('party_user_id'), 'party_user_id')];
        }
        if ($c->panel_id !== null && Schema::hasTable('panel_judges')) {
            $people = [...$people, ...$this->keyset(fn () => DB::table('panel_judges')->where('panel_id', $c->panel_id)
                ->whereNull('deleted_at')->whereNotNull('user_id'), 'user_id')];
        }

        return $this->raise('hearing', $people, fn () => __('A hearing is set'), fn () => __('A hearing is set in a case you take part in. The arguments are open.'),
            'hearing:'.$c->id, '/cases/'.$c->id);
    }

    /** A jury order drew jurors. */
    public function juryOrdered(string $juryId): ?string
    {
        $j = $this->row('juries', $juryId, ['id', 'case_id']);
        if ($j === null) {
            return null;
        }
        $people = $this->keyset(fn () => DB::table('jury_members')->where('jury_id', $j->id)->whereNull('deleted_at'), 'user_id');

        return $this->raise('jury', $people, fn () => __('You are summoned for a jury'),
            fn () => __('A court drew you for the jury pool of a case. Open the case to see your summons.'), 'jury:'.$j->id, '/cases/'.$j->case_id);
    }

    /** A petition reached its signature threshold. */
    public function petitionThreshold(string $petitionId): ?string
    {
        $p = $this->row('petitions', $petitionId, ['id', 'creator_user_id']);
        if ($p === null) {
            return null;
        }
        $people = [(string) $p->creator_user_id, ...$this->keyset(fn () => DB::table('petition_signatures')->where('petition_id', $p->id)
            ->whereNull('revoked_at'), 'user_id')];

        return $this->raise('petition', $people, fn () => __('A petition reached its threshold'),
            fn () => __('A petition you made or signed has enough signatures. The election board checks the signatures next.'),
            'petition:'.$p->id, '/civic/petitions/'.$p->id);
    }

    // ------------------------------------------------------------------ the people of a body

    /** @return list<string> the serving members of a legislature */
    private function legislatureMembers(string $legislatureId): array
    {
        return $this->keyset(fn () => DB::table('legislature_members')->where('legislature_id', $legislatureId)
            ->whereIn('status', ['elected', 'seated'])->whereNull('deleted_at'), 'user_id');
    }

    /** @return list<string> the members seated on a committee */
    private function committeeMembers(string $committeeId): array
    {
        if (! Schema::hasTable('committee_seats')) {
            return [];
        }

        return $this->keyset(fn () => DB::table('committee_seats as s')->join('legislature_members as m', 'm.id', '=', 's.member_id')
            ->where('s.committee_id', $committeeId)->where('s.status', 'assigned')->whereNull('m.deleted_at'), 'm.user_id', 's.id');
    }

    // ------------------------------------------------------------------ the parts

    private function row(string $table, string $id, array $columns): ?object
    {
        if (! Notifier::ready() || ! \Illuminate\Support\Str::isUuid($id) || ! Schema::hasTable($table)) {
            return null;
        }

        return DB::table($table)->where('id', $id)->first($columns);
    }

    /**
     * The values of one column, read by id in chunks of CHUNK rows, at most civic_audience_max.
     *
     * @param  callable(): \Illuminate\Database\Query\Builder  $query
     * @return list<string>
     */
    private function keyset(callable $query, string $column, string $key = 'id'): array
    {
        $max = max(1, (int) config('notifier.civic_audience_max', 5000));
        $out = [];
        $after = null;
        do {
            $rows = $query()->when($after !== null, fn ($q) => $q->where($key, '>', $after))->orderBy($key)->limit(self::CHUNK)
                ->get([$key.' as k', $column.' as v']);
            foreach ($rows as $r) {
                $out[] = (string) $r->v;
            }
            $after = $rows->last()?->k;
        } while ($rows->count() === self::CHUNK && count($out) < $max);

        return array_slice($out, 0, $max);
    }

    /**
     * One P2 signal to the people. The person's own P2 channels; the rules of the notifier apply.
     * Lane reader-language: the title and the body are functions, so each person reads them in their own language.
     */
    private function raise(string $source, array $people, Closure $title, Closure $body, string $key, string $open): ?string
    {
        $people = array_values(array_unique(array_filter($people)));
        if ($people === []) {
            return null;
        }

        return app(Notifier::class)->signal(self::SOURCES[$source], 'people', null, 2, $title, $body, $key, ['people' => $people, 'open' => $open]);
    }
}
