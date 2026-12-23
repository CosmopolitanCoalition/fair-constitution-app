<?php

namespace App\Services\Flows\Civic;

use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Redlines\RedlineService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane GF12: the services of the flow `make-agreement` (resources/flows/make-agreement.json). An
 * agreement between residents, with no organization (F-IND-020, ResidentAgreement). The person who
 * offers it signs on creation. Each other party may propose a change to a clause (a redline). Any
 * party may accept or reject a pending change. An accepted change rewrites the clause and clears
 * every signature: all parties sign the new text again. The agreement is in force only when every
 * party has signed.
 *
 *   agree.people   (read) the people whose name starts with the words of step `find`: never the
 *                  person, never a removed account, at most 20. In practice only sample people.
 *   agree.create   files F-IND-020 create_agreement with the title, the terms and the one party.
 *   agree.counter  a sample party's move in practice: a change to the first clause of the newest
 *                  agreement that names the sample party and waits for their signature.
 *   agree.changes  (read) the pending changes the other parties proposed to the person's newest
 *                  offered agreement.
 *   agree.resolve  files F-IND-020 accept_redline or reject_redline on the chosen change.
 *   agree.sign     files F-IND-020 sign_agreement on the person's newest agreement that waits for
 *                  the person's signature. As a sample party's move in practice, the same.
 *   agree.kept     (read) the person's newest agreement now: its status, its parties, its text.
 *
 * Practice replays each earlier act on every request, so a row an act makes has a new id each time.
 * The steps after the offer therefore find "the person's newest agreement" again; they never keep an
 * id an act made.
 */
final class AgreementGuide
{
    public const KEYS = [
        'ag_find_none', 'ag_find_empty', 'ag_person', 'ag_changes_none', 'ag_change_item', 'ag_change_edit', 'ag_change_add',
        'ag_change_strike', 'ag_kept_none', 'ag_kept_title', 'ag_kept_status_offered', 'ag_kept_status_active', 'ag_kept_status_other',
        'ag_kept_party_signed', 'ag_kept_party_waiting', 'ag_kept_clause', 'ag_kept_page', 'ag_sample_change',
    ];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'agree.people' => $this->people($holder, (string) ($payload['answers']['find']['name'] ?? '')),
            'agree.create' => CivicFiling::file('F-IND-020', $holder->user, ['action' => 'create_agreement',
                'title' => (string) ($payload['title'] ?? ''), 'terms' => (string) ($payload['terms'] ?? ''),
                'signers' => array_values(array_filter([$this->party($payload)]))]),
            'agree.counter' => $this->counter($holder),
            'agree.changes' => $this->changes($holder),
            'agree.resolve' => $this->resolve($holder, $payload),
            'agree.sign' => $this->sign($holder),
            'agree.kept' => $this->kept($holder),
        };
    }

    private function people(FlowHolder $holder, string $find): array
    {
        $uid = $holder->isPerson() ? (string) $holder->userId() : null;
        $prefix = mb_strtolower(trim($find));
        if ($uid === null || $prefix === '') {
            return ['status' => 'read', 'found' => false, 'may_act' => $uid !== null, 'open' => $uid !== null, 'items' => [], 'lines' => [self::line('ag_find_empty')]];
        }
        $literal = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $prefix);
        $q = DB::table('users')->whereNull('deleted_at')->where('id', '<>', $uid)->whereRaw("lower(name) LIKE ? ESCAPE '!'", [$literal.'%']);
        if (Rehearsal::open()) {
            // Practice offers an agreement to a sample person only.
            $q->where('email', 'like', 'practice-%@practice.invalid');
        }
        $rows = $q->orderByRaw('lower(name)')->orderBy('id')->limit(20)->get(['id', 'name']);
        if ($rows->isEmpty()) {
            return ['status' => 'read', 'found' => false, 'may_act' => true, 'open' => true, 'items' => [], 'lines' => [self::line('ag_find_none', ['name' => trim($find)])]];
        }

        return ['status' => 'read', 'found' => true, 'may_act' => true, 'open' => true, 'lines' => [],
            'items' => $rows->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) $r->name,
                'line' => self::line('ag_person', ['name' => (string) $r->name])])->values()->all()];
    }

    /**
     * The party the person chose. Practice makes its sample people again on every request, each
     * time with a new id, so the id of an earlier read names nobody now: in practice the sample
     * person of the same name stands in.
     */
    private function party(array $payload): ?string
    {
        $id = is_string($payload['party'] ?? null) && Str::isUuid($payload['party']) ? $payload['party'] : null;
        if (! Rehearsal::open() || ($id !== null && DB::table('users')->where('id', $id)->exists())) {
            return $id;
        }
        $sample = DB::table('users')->where('email', 'like', 'practice-%@practice.invalid')->where('name', (string) ($payload['party_name'] ?? ''))
            ->orderByDesc('created_at')->value('id');

        return $sample !== null ? (string) $sample : $id;
    }

    /** The person's newest agreement still offered (not in force, not ended), or null. */
    private function newest(string $uid): ?object
    {
        return $this->samples(DB::table('resident_agreements')->where('initiator_user_id', $uid)->where('status', 'offered')->whereNull('deleted_at'))
            ->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /**
     * In practice, only the agreements with a sample party: a real agreement of the same second
     * is never the one the practice reads or signs.
     */
    private function samples(\Illuminate\Database\Query\Builder $q, string $col = 'resident_agreements.id'): \Illuminate\Database\Query\Builder
    {
        return ! Rehearsal::open() ? $q : $q->whereExists(fn ($s) => $s->from('resident_agreement_signers as ps')->join('users as pu', 'pu.id', '=', 'ps.signer_user_id')
            ->whereColumn('ps.agreement_id', $col)->where('pu.email', 'like', 'practice-%@practice.invalid'));
    }

    /** A sample party proposes a change to the first clause. Practice only. */
    private function counter(FlowHolder $holder): array
    {
        $uid = (string) $holder->userId();
        $agreement = Rehearsal::open() ? DB::table('resident_agreements as a')->join('resident_agreement_signers as s', 's.agreement_id', '=', 'a.id')
            ->where('s.signer_user_id', $uid)->whereNull('s.signed_at')->where('a.status', 'offered')
            ->orderByDesc('a.created_at')->value('a.id') : null;
        if ($agreement === null) {
            return ['status' => 'refused', 'reason' => __('A guide proposes a change only as a sample party in practice.')];
        }
        $clause = DB::table('clauses')->where('subject_type', RedlineService::SUBJECT_RESIDENT)->where('subject_id', $agreement)
            ->whereNull('deleted_at')->orderBy('ordinal')->value('id');

        return CivicFiling::file('F-IND-020', $holder->user, ['action' => 'propose_redline', 'subject_type' => RedlineService::SUBJECT_RESIDENT,
            'subject_id' => (string) $agreement, 'clause_id' => $clause !== null ? (string) $clause : null, 'kind' => 'edit',
            'body' => app(\App\Services\Flows\Spoken\SpokenWords::class)->t(['catalogue' => 'c_flow_org'], 'ag_sample_change'), 'rationale' => null]);
    }

    private function changes(FlowHolder $holder): array
    {
        $uid = $holder->isPerson() ? (string) $holder->userId() : null;
        $a = $uid !== null ? $this->newest($uid) : null;
        $rows = $a === null ? collect() : DB::table('redlines as r')->join('users as u', 'u.id', '=', 'r.proposer_user_id')
            ->where('r.subject_type', RedlineService::SUBJECT_RESIDENT)->where('r.subject_id', $a->id)->where('r.status', 'pending')
            ->where('r.proposer_user_id', '<>', $uid)->orderBy('r.created_at')->orderBy('r.id')->limit(20)
            ->get(['r.id', 'r.kind', 'r.body', 'u.name']);
        if ($rows->isEmpty()) {
            return ['status' => 'read', 'found' => false, 'items' => [], 'lines' => [self::line('ag_changes_none')]];
        }

        return ['status' => 'read', 'found' => true, 'lines' => [], 'items' => $rows->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) $r->name,
            'line' => self::line('ag_change_item', ['name' => (string) $r->name, 'body' => Str::limit((string) $r->body, 200)],
                ['kind' => in_array($r->kind, ['edit', 'add', 'strike'], true) ? 'ag_change_'.$r->kind : 'ag_change_edit'])])->values()->all()];
    }

    private function resolve(FlowHolder $holder, array $payload): array
    {
        $how = ($payload['value'] ?? null) === 'accept' ? 'accept_redline' : 'reject_redline';
        $redline = $payload['redline_id'] ?? null;
        $uid = (string) $holder->userId();
        // Practice: the change the sample party proposed in this request's replay (see the class note).
        if (Rehearsal::open() && ($a = $this->newest($uid)) !== null) {
            $redline = DB::table('redlines')->where('subject_type', RedlineService::SUBJECT_RESIDENT)->where('subject_id', $a->id)
                ->where('status', 'pending')->where('proposer_user_id', '<>', $uid)->orderBy('created_at')->value('id') ?? $redline;
        }

        return CivicFiling::file('F-IND-020', $holder->user, ['action' => $how, 'redline_id' => is_string($redline) ? $redline : '']);
    }

    private function sign(FlowHolder $holder): array
    {
        $uid = (string) $holder->userId();
        $agreement = $this->samples(DB::table('resident_agreements as a')->join('resident_agreement_signers as s', 's.agreement_id', '=', 'a.id')
            ->where('s.signer_user_id', $uid)->whereNull('s.signed_at')->where('a.status', 'offered')->whereNull('a.deleted_at'), 'a.id')
            ->orderByDesc('a.created_at')->orderByDesc('a.id')->value('a.id');

        return CivicFiling::file('F-IND-020', $holder->user, ['action' => 'sign_agreement', 'agreement_id' => (string) ($agreement ?? '')]);
    }

    private function kept(FlowHolder $holder): array
    {
        $uid = $holder->isPerson() ? (string) $holder->userId() : null;
        $a = $uid === null ? null : $this->samples(DB::table('resident_agreements')->where('initiator_user_id', $uid)->whereNull('deleted_at'))
            ->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($a === null) {
            return ['status' => 'read', 'lines' => [self::line('ag_kept_none')]];
        }
        $status = in_array($a->status, ['offered', 'active'], true) ? 'ag_kept_status_'.$a->status : 'ag_kept_status_other';
        $lines = [self::line('ag_kept_title', ['title' => (string) $a->title]), self::line($status)];
        $signers = DB::table('resident_agreement_signers as s')->join('users as u', 'u.id', '=', 's.signer_user_id')->where('s.agreement_id', $a->id)
            ->orderBy('u.name')->get(['u.name', 's.signed_at']);
        foreach ($signers as $s) {
            $lines[] = self::line($s->signed_at !== null ? 'ag_kept_party_signed' : 'ag_kept_party_waiting', ['name' => (string) $s->name]);
        }
        foreach (DB::table('clauses')->where('subject_type', RedlineService::SUBJECT_RESIDENT)->where('subject_id', $a->id)->whereNull('deleted_at')
            ->orderBy('ordinal')->limit(5)->pluck('body') as $body) {
            $lines[] = self::line('ag_kept_clause', ['body' => Str::limit((string) $body, 300)]);
        }
        $lines[] = self::line('ag_kept_page');

        return ['status' => 'read', 'lines' => $lines];
    }

    private static function line(string $key, array $args = [], array $keys = []): array
    {
        return ChamberVoteGuide::line($key, $args, $keys);
    }
}
