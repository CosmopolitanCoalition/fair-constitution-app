<?php

namespace App\Services\Signing;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Organizations\StaffTask;
use App\Models\User;
use App\Services\Organizations\OrgDelegationService;
use App\Services\Redlines\RedlineService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Row W-1115: what can be sent for signature, read from its own tables:
 *
 *   resident      an agreement between residents (F-IND-020)
 *   org_contract  a contract of an organization (F-ORG-001)
 *   org_document  one version of a document of an organization
 *
 * For each: the exact text, its SHA-256, who the parties are, who may send it, who may read it, and the existing
 * form that records the signature in the app. This class writes nothing itself.
 */
class SignatureSubjects
{
    public const RESIDENT = RedlineService::SUBJECT_RESIDENT;

    public const CONTRACT = RedlineService::SUBJECT_ORG_CONTRACT;

    public const DOCUMENT = 'org_document';

    public const TYPES = [self::RESIDENT, self::CONTRACT, self::DOCUMENT];

    public function __construct(private readonly OrgDelegationService $delegation) {}

    /**
     * One subject, or null. "open" says whether it can still be signed. A party with "signed" false has no
     * signature in the app on the text of now.
     *
     * @return array{type: string, id: string, organization_id: ?string, title: string, kind: string, href: string, open: bool,
     *     sections: list<array{heading: ?string, body: string}>, parties: list<array{user_id: ?string, name: string, party: string, signed: bool}>}|null
     */
    public function find(string $type, string $id): ?array
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        return match ($type) {
            self::RESIDENT => $this->resident($id),
            self::CONTRACT => $this->contract($id),
            self::DOCUMENT => $this->document($id),
            default => null,
        };
    }

    /** The SHA-256 of the exact text. A change of one letter gives another one. */
    public static function fingerprint(array $subject): string
    {
        return hash('sha256', (string) json_encode([$subject['type'], $subject['id'], $subject['sections']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** May this person send the subject for signature? A party of an agreement or a contract, and the people who keep the documents of the organization. */
    public function maySend(array $subject, User $by): bool
    {
        return match ($subject['type']) {
            self::RESIDENT => $this->isParty($subject, (string) $by->id),
            self::CONTRACT => $this->isParty($subject, (string) $by->id) || $this->delegation->mayPerform((string) $subject['organization_id'], $by, StaffTask::CONTRACTS),
            default => $this->delegation->mayPerform((string) $subject['organization_id'], $by, StaffTask::DOCUMENTS),
        };
    }

    public function isParty(array $subject, string $userId): bool
    {
        return in_array($userId, array_column($subject['parties'], 'user_id'), true);
    }

    /** The party of this person on this subject, or null. */
    public static function partyOf(array $subject, string $userId): ?array
    {
        foreach ($subject['parties'] as $p) {
            if ($p['user_id'] === $userId) {
                return $p;
            }
        }

        return null;
    }

    /** Holds the row of an agreement or a contract until the step ends, so an accepted change waits for it. A version of a document never changes. */
    public function hold(string $type, string $id): void
    {
        $table = [self::RESIDENT => 'resident_agreements', self::CONTRACT => 'org_contracts'][$type] ?? null;
        if ($table !== null) {
            DB::table($table)->where('id', $id)->lockForUpdate()->value('id');
        }
    }

    /**
     * Records the signature of this person in the app with the form that exists for it. The form decides, as it
     * does without a signing program. Returns false when no form is left to file for this person.
     */
    public function record(array $subject, User $by, string $party): bool
    {
        if ($subject['type'] === self::RESIDENT && (self::partyOf($subject, (string) $by->id)['signed'] ?? true) === false) {
            app(ConstitutionalEngine::class)->file('F-IND-020', $by, ['action' => 'sign_agreement', 'agreement_id' => $subject['id']]);

            return true;
        }
        if ($subject['type'] === self::CONTRACT && $party === 'org' && ! $this->orgSigned($subject)) {
            app(ConstitutionalEngine::class)->file('F-ORG-001', $by, ['action' => 'countersign_contract', 'organization_id' => $subject['organization_id'], 'contract_id' => $subject['id']]);

            return true;
        }

        return false;
    }

    /** Is the signature of this side in the app still missing, and can this person give it with a form? */
    public function awaits(array $subject, string $userId, string $party): bool
    {
        return $subject['open'] && match ($subject['type']) {
            self::RESIDENT => (self::partyOf($subject, $userId)['signed'] ?? true) === false,
            self::CONTRACT => $party === 'org' && ! $this->orgSigned($subject),
            default => false,
        };
    }

    private function orgSigned(array $subject): bool
    {
        foreach ($subject['parties'] as $p) {
            if ($p['party'] === 'org') {
                return $p['signed'];
            }
        }

        return true;
    }

    /**
     * What this person can send for signature now, newest first. "people" says that the sender names who signs.
     *
     * @return list<array{type: string, id: string, title: string, people: bool}>
     */
    public function sendable(User $by, int $limit = 20): array
    {
        $uid = (string) $by->id;
        $mine = fn (string $task) => DB::table('organizations as o')->whereNull('o.deleted_at')->where(fn ($q) => $q->where('o.agent_user_id', $uid)
            ->orWhereIn('o.id', DB::table('org_staff_grants')->where('grantee_user_id', $uid)->where('task', $task)->where('status', 'active')->whereNull('deleted_at')->select('organization_id')))->select('o.id');
        $found = [
            [self::RESIDENT, DB::table('resident_agreement_signers as s')->join('resident_agreements as a', 'a.id', '=', 's.agreement_id')->where('s.signer_user_id', $uid)->whereIn('a.status', ['offered', 'active'])
                ->whereNull('a.deleted_at')->orderByDesc('a.created_at')->limit($limit)->pluck('a.id')],
            [self::CONTRACT, DB::table('org_contracts')->whereNull('deleted_at')->whereIn('status', ['draft', 'offered', 'active'])
                ->where(fn ($q) => $q->where(fn ($c) => $c->where('counterparty_type', 'users')->where('counterparty_id', $uid))->orWhereIn('organization_id', $mine(StaffTask::CONTRACTS)))
                ->orderByDesc('created_at')->limit($limit)->pluck('id')],
            // The newest version of each document. An older version is not signed any more.
            [self::DOCUMENT, DB::table('org_document_packages as p')->join('org_document_package_versions as v', 'v.package_id', '=', 'p.id')->whereNull('p.deleted_at')->where('p.status', 'active')
                ->whereIn('p.organization_id', $mine(StaffTask::DOCUMENTS))
                ->whereNotExists(fn ($n) => $n->from('org_document_package_versions as n')->whereColumn('n.package_id', 'v.package_id')->whereColumn('n.version_no', '>', 'v.version_no'))
                ->orderByDesc('v.created_at')->limit($limit)->pluck('v.id')],
        ];
        $out = [];
        foreach ($found as [$type, $ids]) {
            foreach ($ids as $id) {
                $s = $this->find($type, (string) $id);
                if ($s !== null && $s['open'] && $this->maySend($s, $by)) {
                    $out[] = ['type' => $type, 'id' => (string) $id, 'title' => $s['title'], 'people' => $type === self::DOCUMENT];
                }
            }
        }

        return $out;
    }

    private function resident(string $id): ?array
    {
        $a = DB::table('resident_agreements')->where('id', $id)->first();
        if ($a === null || ($a->deleted_at ?? null) !== null) {
            return null;
        }
        $clauses = $this->clauses(self::RESIDENT, $id);
        $signers = DB::table('resident_agreement_signers as s')->leftJoin('users as u', 'u.id', '=', 's.signer_user_id')->where('s.agreement_id', $id)
            ->orderBy('s.created_at')->orderBy('s.id')->get(['s.signer_user_id', 's.signed_at', 'u.name'])
            ->sortBy(fn ($s) => (string) $s->signer_user_id === (string) $a->initiator_user_id ? 0 : 1)->values(); // the person who wrote it comes first

        return ['type' => self::RESIDENT, 'id' => $id, 'organization_id' => null, 'title' => (string) $a->title, 'kind' => __('Agreement between residents'), 'href' => '/economy/resident-agreements',
            'open' => in_array((string) $a->status, ['offered', 'active'], true),
            // The clauses are the text of now: they start as the whole terms, and an accepted change is made in them.
            'sections' => $clauses !== [] ? $clauses : [['heading' => null, 'body' => (string) $a->terms]],
            'parties' => $signers->map(fn ($s) => ['user_id' => (string) $s->signer_user_id, 'name' => (string) ($s->name ?? __('A former member')), 'party' => 'party', 'signed' => $s->signed_at !== null])->all()];
    }

    private function contract(string $id): ?array
    {
        $c = DB::table('org_contracts')->where('id', $id)->whereNull('deleted_at')->first();
        $org = $c === null ? null : DB::table('organizations')->where('id', $c->organization_id)->whereNull('deleted_at')->first(['id', 'name', 'agent_user_id']);
        if ($org === null) {
            return null;
        }
        $agent = $org->agent_user_id === null ? null : (string) $org->agent_user_id;
        if ($c->counterparty_type === 'users') {
            [$otherId, $otherName] = [(string) $c->counterparty_id, DB::table('users')->where('id', $c->counterparty_id)->value('name')];
        } else {
            $other = DB::table('organizations')->where('id', $c->counterparty_id)->first(['name', 'agent_user_id']);
            [$otherId, $otherName] = [$other?->agent_user_id === null ? null : (string) $other->agent_user_id, $other?->name];
        }
        $otherName = (string) ($otherName ?? __('A former member'));
        $kind = match ((string) $c->kind) {
            'labor_recurring', 'labor_single' => __('Work contract'),
            'commercial' => __('Commercial contract'),
            default => __('Contract'),
        };
        $clauses = $this->clauses(self::CONTRACT, $id);

        return ['type' => self::CONTRACT, 'id' => $id, 'organization_id' => (string) $org->id, 'title' => __(':kind: :one and :two', ['kind' => $kind, 'one' => $org->name, 'two' => $otherName]), 'kind' => $kind, 'href' => '/economy/agreements/'.$id,
            'open' => in_array((string) $c->status, ['draft', 'offered', 'active'], true),
            // The terms stand. An accepted change of a contract is a clause that comes after them.
            'sections' => [['heading' => null, 'body' => (string) $c->terms], ...array_map(fn ($s) => ['heading' => $s['heading'] ?? __('Accepted change'), 'body' => $s['body']], $clauses)],
            'parties' => [
                ['user_id' => $agent, 'name' => __(':name for :organization', ['name' => (string) ($agent === null ? __('The agent') : DB::table('users')->where('id', $agent)->value('name')), 'organization' => $org->name]), 'party' => 'org', 'signed' => $c->signed_by_org_at !== null],
                ['user_id' => $otherId, 'name' => $otherName, 'party' => 'counterparty', 'signed' => $c->signed_by_counterparty_at !== null],
            ]];
    }

    private function document(string $id): ?array
    {
        $v = DB::table('org_document_package_versions as v')->join('org_document_packages as p', 'p.id', '=', 'v.package_id')->join('organizations as o', 'o.id', '=', 'p.organization_id')
            ->where('v.id', $id)->whereNull('p.deleted_at')->whereNull('o.deleted_at')->first(['v.version_no', 'v.content', 'p.name', 'p.status', 'p.organization_id', 'o.name as organization']);

        return $v === null ? null : ['type' => self::DOCUMENT, 'id' => $id, 'organization_id' => (string) $v->organization_id,
            'title' => __(':document, version :number', ['document' => $v->name, 'number' => $v->version_no]), 'kind' => __('Document of :organization', ['organization' => $v->organization]), 'href' => '/organizations/'.$v->organization_id,
            'open' => $v->status === 'active', 'sections' => [['heading' => null, 'body' => (string) $v->content]], 'parties' => []];
    }

    /** @return list<array{heading: ?string, body: string}> */
    private function clauses(string $type, string $id): array
    {
        return DB::table('clauses')->where('subject_type', $type)->where('subject_id', $id)->whereNull('deleted_at')->orderBy('ordinal')->get(['heading', 'body'])
            ->map(fn ($c) => ['heading' => $c->heading, 'body' => (string) $c->body])->all();
    }
}
