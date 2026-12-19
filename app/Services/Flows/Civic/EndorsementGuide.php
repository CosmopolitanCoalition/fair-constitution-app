<?php

namespace App\Services\Flows\Civic;

use App\Models\Candidacy;
use App\Models\Endorsement;
use App\Services\Flows\FlowHolder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane GF12: the services of the flow `endorse-candidate` (resources/flows/endorse-candidate.json).
 * Two real paths endorse a candidate.
 *
 *   As a person (F-IND-025, withdrawn by F-IND-026): any person endorses any candidacy at any time
 *   (operator ruling 2026-12-19). The election board check does not decide it. Private by default.
 *   A person may endorse the person's own candidacy (ruling 2026-12-19, row W-0978).
 *   As an organization (F-ORG-002): the agent answers a request of the candidate (F-CAN-002), or
 *   endorses unasked on the page of the candidate (action 'endorse'). An organization's endorsement is public.
 *
 *   endorse.candidacies  (read) the standing candidacies the person may look at: the run's subject
 *                        (a candidacy, or the sample election in practice), else the candidacies in
 *                        elections of the person's home places. Each says whether the board checked it.
 *   endorse.mine         files F-IND-025 with the chosen candidacy, public when the person chose so.
 *   endorse.requests     (read) the pending requests to the organizations whose agent is the person.
 *   endorse.record       (read) the endorsements of the chosen candidacy now: the person's, the
 *                        organization's, and how many others are public.
 */
final class EndorsementGuide
{
    public const KEYS = [
        'en_none', 'en_no_place2', 'gate_practice', 'en_item', 'en_item_checked', 'en_item_unchecked', 'en_req_none', 'en_req_item',
        'en_rec_none', 'en_rec_mine_public', 'en_rec_mine_private', 'en_rec_mine_none', 'en_rec_org', 'en_rec_org_none', 'en_rec_public',
        'en_rec_page',
    ];

    private const STANDING = [Candidacy::STATUS_REGISTERED, Candidacy::STATUS_VALIDATED, Candidacy::STATUS_IN_POOL, Candidacy::STATUS_FINALIST];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'endorse.candidacies' => $this->candidacies($holder, (array) ($payload['subject'] ?? [])),
            'endorse.mine' => CivicFiling::file('F-IND-025', $holder->user, ['candidacy_id' => (string) ($payload['candidacy_id'] ?? ''),
                'is_public' => ($payload['seen'] ?? null) === 'public']),
            'endorse.requests' => $this->requests($holder, (array) ($payload['subject'] ?? [])),
            'endorse.record' => $this->record($holder, (array) ($payload['answers'] ?? [])),
        };
    }

    private function candidacies(FlowHolder $holder, array $subject): array
    {
        $uid = $holder->isPerson() ? (string) $holder->userId() : null;
        if ($uid === null) {
            return $this->none('none', 'en_none');
        }
        $q = DB::table('candidacies as c')->join('users as u', 'u.id', '=', 'c.user_id')->join('elections as e', 'e.id', '=', 'c.election_id')
            ->leftJoin('jurisdictions as j', 'j.id', '=', 'e.jurisdiction_id')
            ->whereIn('c.status', self::STANDING)->whereNull('c.deleted_at')->whereNull('e.deleted_at');
        $one = self::uuid($subject['id'] ?? null);
        $election = self::uuid($subject['election'] ?? null);
        if ($one !== null && ($subject['kind'] ?? null) === 'candidacy') {
            $q->where('c.id', $one);
        } elseif ($election !== null) {
            $q->where('c.election_id', $election);
        } elseif (isset($subject['kind'])) {
            return $this->none('none', 'en_none');
        } else {
            $places = DB::table('residency_confirmations')->where('user_id', $uid)->where('is_active', true)->pluck('jurisdiction_id')->all();
            if ($places === []) {
                return $this->none('not_resident', 'en_no_place2');
            }
            $q->whereIn('e.jurisdiction_id', $places);
        }
        $rows = $q->orderBy('c.created_at')->orderBy('c.id')->limit(20)->get(['c.id', 'c.race_id', 'u.name', 'u.display_name', 'j.name as place']);
        if ($rows->isEmpty()) {
            return $this->none('none', 'en_none');
        }
        $items = $rows->map(function ($r) {
            $name = (string) ($r->display_name ?: $r->name);

            return ['id' => (string) $r->id, 'name' => $name, 'line' => self::line('en_item', ['name' => $name, 'place' => (string) ($r->place ?? '?')]),
                'lines' => [self::line($r->race_id !== null ? 'en_item_checked' : 'en_item_unchecked')],
                'keep' => ['checked' => $r->race_id !== null]];
        })->values()->all();

        return ['status' => 'read', 'words' => '', 'who' => ['R-01'], 'found' => true, 'may_act' => true, 'open' => true, 'items' => $items, 'lines' => []];
    }

    private function requests(FlowHolder $holder, array $subject): array
    {
        $uid = $holder->isPerson() ? (string) $holder->userId() : null;
        $q = DB::table('endorsement_requests as r')->join('organizations as o', 'o.id', '=', 'r.organization_id')
            ->join('candidacies as c', 'c.id', '=', 'r.candidacy_id')->join('users as u', 'u.id', '=', 'c.user_id')
            ->where('o.agent_user_id', $uid ?? '')->whereNull('o.deleted_at')->where('r.status', 'pending');
        if (($election = self::uuid($subject['election'] ?? null)) !== null) {
            $q->where('c.election_id', $election);
        }
        $rows = $uid === null ? collect() : $q->orderBy('r.requested_at')->orderBy('r.id')->limit(20)
            ->get(['r.id', 'r.candidacy_id', 'o.name as org', 'u.name', 'u.display_name']);
        if ($rows->isEmpty()) {
            return ['status' => 'read', 'found' => false, 'items' => [], 'lines' => [self::line('en_req_none')]];
        }

        return ['status' => 'read', 'found' => true, 'lines' => [], 'items' => $rows->map(function ($r) {
            $name = (string) ($r->display_name ?: $r->name);

            return ['id' => (string) $r->id, 'name' => $name, 'line' => self::line('en_req_item', ['name' => $name, 'org' => (string) $r->org]),
                'keep' => ['candidacy_id' => (string) $r->candidacy_id]];
        })->values()->all()];
    }

    private function record(FlowHolder $holder, array $answers): array
    {
        $uid = $holder->isPerson() ? (string) $holder->userId() : null;
        $cid = self::uuid($answers['candidacy']['id'] ?? null) ?? self::uuid($answers['request']['candidacy_id'] ?? null);
        $c = $cid !== null ? DB::table('candidacies')->where('id', $cid)->first(['id', 'election_id']) : null;
        if ($c === null || $uid === null) {
            return ['status' => 'read', 'lines' => [self::line('en_rec_none')]];
        }
        $live = fn () => Endorsement::query()->where('endorsements.election_id', $c->election_id)->where('endorsements.candidate_id', $c->id)
            ->where('endorsements.is_active', true)->whereNull('endorsements.withdrawn_at');
        $lines = [];
        if (isset($answers['candidacy'])) {
            $mine = $live()->logicalType(Endorsement::ENDORSER_USER)->where('endorsements.endorser_id', $uid)->first();
            $lines[] = self::line($mine === null ? 'en_rec_mine_none' : ($mine->is_public ? 'en_rec_mine_public' : 'en_rec_mine_private'));
        }
        if (isset($answers['request'])) {
            $orgs = DB::table('organizations')->where('agent_user_id', $uid)->whereNull('deleted_at')->pluck('name', 'id');
            $held = $live()->logicalType(Endorsement::ENDORSER_ORGANIZATION)->whereIn('endorsements.endorser_id', $orgs->keys()->all())
                ->pluck('endorsements.endorser_id')->all();
            $lines[] = $held !== [] ? self::line('en_rec_org', ['org' => (string) $orgs[$held[0]]]) : self::line('en_rec_org_none');
        }
        $lines[] = self::line('en_rec_public', ['n' => $live()->where('endorsements.is_public', true)->count()]);
        $lines[] = self::line('en_rec_page');

        return ['status' => 'read', 'lines' => $lines];
    }

    private function none(string $why, string $key): array
    {
        return ['status' => 'read', 'words' => '', 'who' => ['R-01'], 'found' => false, 'may_act' => false, 'open' => false, 'offer_practice' => true,
            'why' => $why, 'items' => [], 'lines' => [self::line($key), self::line('gate_practice')]];
    }

    private static function uuid(mixed $v): ?string
    {
        return is_string($v) && Str::isUuid($v) ? strtolower($v) : null;
    }

    private static function line(string $key, array $args = [], array $keys = []): array
    {
        return ChamberVoteGuide::line($key, $args, $keys);
    }
}
