<?php

namespace App\Services\Civic;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Organizations\StaffTask;
use App\Http\Presenters\CandidacyPanel;
use App\Models\CivicEndorsement;
use App\Models\Endorsement;
use App\Models\Organization;
use App\Models\OrgStaffGrant;
use App\Models\User;
use App\Services\Organizations\OrgDelegationService;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane civic-endorse (W-0700, ruling policy-endorse = A, 2026-12-14).
 *
 * A person or an organization publicly endorses a bill, a law, a referendum question, a petition
 * or an open chamber vote, the way they endorse a candidate. The same two forms carry it:
 * F-IND-025 endorses and F-IND-026 withdraws. The form handlers send a payload that names a
 * subject_type to this class. A payload with a candidacy_id stays on the candidate path.
 *
 * The rights follow the candidate endorsement:
 *  - a person must be a resident of the place of the subject (an active residency association
 *    with its jurisdiction, Art. I);
 *  - an organization acts through a person it authorized: its agent, or a person it granted the
 *    endorsements task through staff delegation (F-ORG-011). The check is
 *    OrgDelegationService::mayPerform with StaffTask::ENDORSEMENTS (operator correction 2026-12-14).
 *    A person who works for the organization still endorses in their own name as any person does.
 *
 * An endorsement is public speech and never a vote. Nothing here reads or writes a tally, a
 * quorum, a cast or a ballot. Every list is paged by keyset, 20 rows a page.
 */
class CivicEndorsements
{
    public const TABLE = 'civic_endorsements';

    public const PAGE_SIZE = 20;

    /** At most this many organizations of one viewer are offered as an endorser on one page. */
    public const VIEWER_ORGANIZATIONS = 20;

    /** The task passed to the one acting-right check: the agent, or a person granted this bucket. */
    public const ACTING_TASK = StaffTask::ENDORSEMENTS;

    public function __construct(private readonly OrgDelegationService $delegation) {}

    // ── subjects ──────────────────────────────────────────────────────────────

    /**
     * The subject a civic endorsement names, or null when it does not exist.
     *
     * @return array{kind: string, id: string, jurisdiction_id: ?string, title: string, status: string, open: bool, href: string, carried: list<array{kind: string, id: string}>, became_law: ?array{id: string, title: string}}|null
     */
    public function subject(string $kind, string $id): ?array
    {
        if (! in_array($kind, CivicEndorsement::SUBJECTS, true) || ! Str::isUuid($id)) {
            return null;
        }

        return match ($kind) {
            CivicEndorsement::SUBJECT_BILL => $this->bill($id),
            CivicEndorsement::SUBJECT_LAW => $this->law($id),
            CivicEndorsement::SUBJECT_REFERENDUM => $this->referendum($id),
            CivicEndorsement::SUBJECT_PETITION => $this->petition($id),
            CivicEndorsement::SUBJECT_CHAMBER_VOTE => $this->chamberVote($id),
        };
    }

    private function bill(string $id): ?array
    {
        $row = DB::table('bills')->where('id', $id)->whereNull('deleted_at')
            ->first(['id', 'jurisdiction_id', 'title', 'status', 'enacted_law_id']);
        if ($row === null) {
            return null;
        }
        $law = $row->enacted_law_id !== null
            ? DB::table('laws')->where('id', $row->enacted_law_id)->whereNull('deleted_at')->first(['id', 'title'])
            : null;

        return [
            'kind' => CivicEndorsement::SUBJECT_BILL,
            'id' => (string) $row->id,
            'jurisdiction_id' => $row->jurisdiction_id !== null ? (string) $row->jurisdiction_id : null,
            'title' => (string) $row->title,
            'status' => (string) $row->status,
            // A bill that became a law is endorsed as the law from then on.
            'open' => ! in_array($row->status, ['failed', 'withdrawn', 'enacted'], true),
            'href' => '/bills/'.$row->id,
            'carried' => [],
            'became_law' => $law !== null ? ['id' => (string) $law->id, 'title' => (string) $law->title] : null,
        ];
    }

    private function law(string $id): ?array
    {
        $row = DB::table('laws')->where('id', $id)->whereNull('deleted_at')
            ->first(['id', 'jurisdiction_id', 'title', 'act_number', 'status', 'enacting_bill_id']);
        if ($row === null) {
            return null;
        }

        return [
            'kind' => CivicEndorsement::SUBJECT_LAW,
            'id' => (string) $row->id,
            'jurisdiction_id' => $row->jurisdiction_id !== null ? (string) $row->jurisdiction_id : null,
            'title' => trim($row->act_number.' '.$row->title),
            'status' => (string) $row->status,
            'open' => in_array($row->status, ['in_force', 'amended'], true),
            'href' => $row->enacting_bill_id !== null ? '/bills/'.$row->enacting_bill_id : '/system/public-records',
            // An endorsement of the bill stays on the law it became, shown as given to the bill.
            'carried' => $row->enacting_bill_id !== null
                ? [['kind' => CivicEndorsement::SUBJECT_BILL, 'id' => (string) $row->enacting_bill_id]]
                : [],
            'became_law' => null,
        ];
    }

    private function referendum(string $id): ?array
    {
        $row = DB::table('referendum_questions')->where('id', $id)->whereNull('deleted_at')
            ->first(['id', 'jurisdiction_id', 'question', 'status']);
        if ($row === null) {
            return null;
        }

        return [
            'kind' => CivicEndorsement::SUBJECT_REFERENDUM,
            'id' => (string) $row->id,
            'jurisdiction_id' => $row->jurisdiction_id !== null ? (string) $row->jurisdiction_id : null,
            'title' => (string) $row->question,
            'status' => (string) $row->status,
            // Open until the population has voted on it.
            'open' => in_array($row->status, ['queued', 'scheduled'], true),
            'href' => $this->referendumHrefs([(string) $row->jurisdiction_id])[(string) $row->jurisdiction_id] ?? '/system/public-records',
            'carried' => [],
            'became_law' => null,
        ];
    }

    private function petition(string $id): ?array
    {
        $row = DB::table('petitions')->where('id', $id)->whereNull('deleted_at')
            ->first(['id', 'jurisdiction_id', 'title', 'status']);
        if ($row === null) {
            return null;
        }

        return [
            'kind' => CivicEndorsement::SUBJECT_PETITION,
            'id' => (string) $row->id,
            'jurisdiction_id' => $row->jurisdiction_id !== null ? (string) $row->jurisdiction_id : null,
            'title' => (string) $row->title,
            'status' => (string) $row->status,
            'open' => ! in_array($row->status, ['adopted', 'rejected', 'invalidated'], true),
            'href' => '/civic/petitions/'.$row->id,
            'carried' => [],
            'became_law' => null,
        ];
    }

    private function chamberVote(string $id): ?array
    {
        // A vote of a legislature or of one of its committees. A board vote of an organization is not civic business.
        $row = DB::table('chamber_votes')->where('id', $id)->whereIn('body_type', ['legislature', 'committee'])
            ->first(['id', 'jurisdiction_id', 'legislature_id', 'vote_type', 'status']);
        if ($row === null) {
            return null;
        }

        return [
            'kind' => CivicEndorsement::SUBJECT_CHAMBER_VOTE,
            'id' => (string) $row->id,
            'jurisdiction_id' => $row->jurisdiction_id !== null ? (string) $row->jurisdiction_id : null,
            'title' => ucfirst(str_replace('_', ' ', (string) $row->vote_type)),
            'status' => (string) $row->status,
            'open' => $row->status === 'open',
            'href' => $row->legislature_id !== null ? '/legislatures/'.$row->legislature_id.'/session' : '/system/public-records',
            'carried' => [],
            'became_law' => null,
        ];
    }

    /** The referendum page of each place, by one bounded lookup of legislatures. */
    private function referendumHrefs(array $jurisdictionIds): array
    {
        $ids = array_values(array_unique(array_filter($jurisdictionIds)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('legislatures')->whereIn('jurisdiction_id', $ids)->whereNull('deleted_at')->orderBy('id')
            ->limit(count($ids) * 2)->get(['id', 'jurisdiction_id']) as $legislature) {
            $out[(string) $legislature->jurisdiction_id] ??= '/legislatures/'.$legislature->id.'/referendums';
        }

        return $out;
    }

    // ── rights ────────────────────────────────────────────────────────────────

    /** An active residency association with the place. One indexed lookup. */
    public function isResident(string $userId, ?string $jurisdictionId): bool
    {
        if ($jurisdictionId === null || $jurisdictionId === '') {
            return false;
        }

        return DB::table('residency_confirmations')
            ->where('user_id', $userId)
            ->where('jurisdiction_id', $jurisdictionId)
            ->where('is_active', true)
            ->exists();
    }

    /** May this person act for this organization in a civic endorsement: the agent, or a person granted the endorsements task. */
    public function mayActFor(User $actor, string $organizationId): bool
    {
        return $this->delegation->mayPerform($organizationId, $actor, self::ACTING_TASK);
    }

    // ── the two acts (called by the F-IND-025 and F-IND-026 handlers) ─────────

    /**
     * F-IND-025 with a subject: record the endorsement. The same endorsement twice is one row.
     *
     * @return array<string, mixed> the recorded payload for the audit chain
     */
    public function endorse(User $actor, array $payload): array
    {
        $subject = $this->requireSubject($payload);
        [$type, $endorserId] = $this->endorserFor($actor, $subject, $payload);

        if (! $subject['open']) {
            throw new ConstitutionalViolation(
                __('This item no longer takes new endorsements.'),
                'CGA Forms Catalog (F-IND-025)'
            );
        }

        $statement = isset($payload['statement']) && trim((string) $payload['statement']) !== ''
            ? mb_substr(trim((string) $payload['statement']), 0, 2000)
            : null;

        $row = DB::transaction(function () use ($subject, $type, $endorserId, $actor, $statement) {
            $existing = CivicEndorsement::query()
                ->where('subject_type', $subject['kind'])->where('subject_id', $subject['id'])
                ->where('endorser_type', $type)->where('endorser_id', $endorserId)
                ->lockForUpdate()->first();
            $row = $existing ?? new CivicEndorsement();
            $row->fill([
                'subject_type' => $subject['kind'],
                'subject_id' => $subject['id'],
                'jurisdiction_id' => $subject['jurisdiction_id'],
                'endorser_type' => $type,
                'endorser_id' => $endorserId,
                'acted_by_user_id' => (string) $actor->getKey(),
                'statement' => $statement,
                'endorsed_at' => now(),
                'withdrawn_at' => null,
                'is_active' => true,
            ])->save();

            return $row;
        });

        return [
            'endorsement_id' => (string) $row->id,
            'subject_type' => $subject['kind'],
            'subject_id' => $subject['id'],
            'endorser_type' => $type,
            'endorser_id' => $endorserId,
            'acted_by_user_id' => (string) $actor->getKey(),
            'is_public' => true,
            'withdrawn' => false,
        ];
    }

    /**
     * F-IND-026 with a subject: withdraw the endorser's own active endorsement. The row stays,
     * marked withdrawn, so the record and the audit chain keep it.
     *
     * @return array<string, mixed> the recorded payload for the audit chain
     */
    public function withdraw(User $actor, array $payload): array
    {
        $subject = $this->requireSubject($payload);
        [$type, $endorserId] = $this->endorserFor($actor, $subject, $payload, false);

        $row = CivicEndorsement::query()
            ->where('subject_type', $subject['kind'])->where('subject_id', $subject['id'])
            ->where('endorser_type', $type)->where('endorser_id', $endorserId)
            ->where('is_active', true)->whereNull('withdrawn_at')
            ->first();

        if ($row === null) {
            throw new ConstitutionalViolation(
                __('There is no active endorsement of this item to withdraw.'),
                'CGA Forms Catalog (F-IND-026)'
            );
        }

        $row->fill(['withdrawn_at' => now(), 'is_active' => false, 'acted_by_user_id' => (string) $actor->getKey()])->save();

        return [
            'endorsement_id' => (string) $row->id,
            'subject_type' => $subject['kind'],
            'subject_id' => $subject['id'],
            'endorser_type' => $type,
            'endorser_id' => $endorserId,
            'acted_by_user_id' => (string) $actor->getKey(),
            'withdrawn' => true,
        ];
    }

    private function requireSubject(array $payload): array
    {
        $subject = $this->subject((string) ($payload['subject_type'] ?? ''), (string) ($payload['subject_id'] ?? ''));
        if ($subject === null) {
            throw new ConstitutionalViolation(
                __('The item to endorse was not found.'),
                'CGA Forms Catalog (F-IND-025)'
            );
        }

        return $subject;
    }

    /**
     * Who endorses: the organization named in the payload when the actor may act for it, or the
     * actor as a person when the actor is a resident of the place. A withdrawal by a person needs
     * no residency: a person may always take back their own words.
     *
     * @return array{0: string, 1: string} [endorser type, endorser id]
     */
    private function endorserFor(User $actor, array $subject, array $payload, bool $endorsing = true): array
    {
        $organizationId = (string) ($payload['organization_id'] ?? '');
        if ($organizationId !== '') {
            $org = Str::isUuid($organizationId)
                ? DB::table('organizations')->where('id', $organizationId)->whereNull('deleted_at')->first(['id', 'status'])
                : null;
            if ($org === null) {
                throw new ConstitutionalViolation(__('The organization was not found.'), 'CGA Forms Catalog (F-IND-025)');
            }
            if (! $this->mayActFor($actor, $organizationId)) {
                throw new ConstitutionalViolation(
                    __('Only a person this organization authorized may endorse for it.'),
                    'CGA Forms Catalog (R-23)'
                );
            }
            if ($endorsing && $org->status === Organization::STATUS_DISSOLVED) {
                throw new ConstitutionalViolation(__('A dissolved organization cannot endorse.'), 'CGA Forms Catalog (F-IND-025)');
            }

            return [Endorsement::ENDORSER_ORGANIZATION, (string) $org->id];
        }

        if ($endorsing && ! $this->isResident((string) $actor->getKey(), $subject['jurisdiction_id'])) {
            throw new ConstitutionalViolation(
                __('Endorsing requires residency in this place. You can read, not endorse, here.'),
                'Art. I'
            );
        }

        return [Endorsement::ENDORSER_USER, (string) $actor->getKey()];
    }

    // ── reading ───────────────────────────────────────────────────────────────

    /**
     * The public endorsements of one subject, newest first, one page. For a law the endorsements
     * of the bill it came from are included and marked as given to the bill.
     *
     * @return array{rows: list<array<string, mixed>>, next: ?string, previous: ?string}
     */
    public function listFor(array $subject, ?string $cursor): array
    {
        $pairs = array_merge([['kind' => $subject['kind'], 'id' => $subject['id']]], $subject['carried']);
        $query = DB::table(self::TABLE)
            ->where(function ($q) use ($pairs) {
                foreach ($pairs as $pair) {
                    $q->orWhere(fn ($w) => $w->where('subject_type', $pair['kind'])->where('subject_id', $pair['id']));
                }
            })
            ->where('is_active', true)->whereNull('withdrawn_at')
            ->select(['id', 'subject_type', 'subject_id', 'endorser_type', 'endorser_id', 'statement', 'endorsed_at']);

        $page = $this->page($query, $cursor);
        $names = $this->endorserNames($page['items']);
        $rows = array_map(fn ($r) => [
            'id' => (string) $r->id,
            'endorser_type' => (string) $r->endorser_type,
            'endorser_id' => (string) $r->endorser_id,
            'name' => $names[$r->endorser_type.':'.$r->endorser_id] ?? '',
            'href' => $r->endorser_type === Endorsement::ENDORSER_ORGANIZATION
                ? '/organizations/'.$r->endorser_id
                : '/people?who='.$r->endorser_id,
            'statement' => $r->statement,
            'endorsed_at' => $r->endorsed_at,
            // Set when the row was given to another subject, the bill a law came from.
            'given_to' => $r->subject_type !== $subject['kind'] ? (string) $r->subject_type : null,
        ], $page['items']);

        return ['rows' => $rows, 'next' => $page['next'], 'previous' => $page['previous']];
    }

    /**
     * What one person or one organization endorses now, newest first, one page.
     *
     * @return array{rows: list<array<string, mixed>>, next: ?string, previous: ?string}
     */
    public function givenBy(string $endorserType, string $endorserId, ?string $cursor): array
    {
        $query = DB::table(self::TABLE)
            ->where('endorser_type', $endorserType)->where('endorser_id', $endorserId)
            ->where('is_active', true)->whereNull('withdrawn_at')
            ->select(['id', 'subject_type', 'subject_id', 'endorsed_at']);

        $page = $this->page($query, $cursor);
        $subjects = $this->subjectLabels($page['items']);
        $rows = array_map(fn ($r) => [
            'id' => (string) $r->id,
            'subject_type' => (string) $r->subject_type,
            'subject_id' => (string) $r->subject_id,
            'title' => $subjects[$r->subject_type.':'.$r->subject_id]['title'] ?? '',
            'href' => $subjects[$r->subject_type.':'.$r->subject_id]['href'] ?? null,
            'endorsed_at' => $r->endorsed_at,
        ], $page['items']);

        return ['rows' => $rows, 'next' => $page['next'], 'previous' => $page['previous']];
    }

    /**
     * What the viewer may do on this subject: as a person, and for each organization the viewer
     * is the agent of (at most VIEWER_ORGANIZATIONS). active_on names the subject that holds the
     * viewer's active endorsement, so a withdrawal on a law page reaches an endorsement of its bill.
     */
    public function viewerState(array $subject, ?User $viewer): array
    {
        if ($viewer === null) {
            return ['signed_in' => false, 'person' => null, 'organizations' => []];
        }
        $viewerId = (string) $viewer->getKey();
        $pairs = array_merge([['kind' => $subject['kind'], 'id' => $subject['id']]], $subject['carried']);

        // The organizations the viewer may endorse for: as its agent, or by an active endorsements grant.
        $orgs = DB::table('organizations')->whereNull('deleted_at')
            ->where(function ($q) use ($viewerId) {
                $q->where('agent_user_id', $viewerId);
                if (Schema::hasTable('org_staff_grants')) {
                    $q->orWhereIn('id', DB::table('org_staff_grants')->where('grantee_user_id', $viewerId)
                        ->where('task', self::ACTING_TASK)->where('status', OrgStaffGrant::STATUS_ACTIVE)->whereNull('deleted_at')
                        ->select('organization_id'));
                }
            })
            ->orderBy('name')->limit(self::VIEWER_ORGANIZATIONS)->get(['id', 'name', 'status']);

        $endorserIds = array_merge([$viewerId], $orgs->pluck('id')->map(fn ($v) => (string) $v)->all());
        $active = DB::table(self::TABLE)
            ->where(function ($q) use ($pairs) {
                foreach ($pairs as $pair) {
                    $q->orWhere(fn ($w) => $w->where('subject_type', $pair['kind'])->where('subject_id', $pair['id']));
                }
            })
            ->whereIn('endorser_id', $endorserIds)
            ->where('is_active', true)->whereNull('withdrawn_at')
            ->get(['subject_type', 'subject_id', 'endorser_type', 'endorser_id']);

        $activeOn = function (string $type, string $id) use ($active, $subject): ?array {
            $hit = null;
            foreach ($active as $row) {
                if ($row->endorser_type === $type && (string) $row->endorser_id === $id) {
                    // The subject itself wins over a carried one.
                    if ($hit === null || $row->subject_type === $subject['kind']) {
                        $hit = ['kind' => (string) $row->subject_type, 'id' => (string) $row->subject_id];
                    }
                }
            }

            return $hit;
        };

        $resident = $this->isResident($viewerId, $subject['jurisdiction_id']);
        $personOn = $activeOn(Endorsement::ENDORSER_USER, $viewerId);
        $personHere = $personOn !== null && $personOn['kind'] === $subject['kind'];

        return [
            'signed_in' => true,
            'person' => [
                'resident' => $resident,
                'active_on' => $personOn,
                'can_endorse' => $resident && $subject['open'] && ! $personHere,
                'can_withdraw' => $personOn !== null,
            ],
            'organizations' => $orgs->map(function ($org) use ($activeOn, $subject) {
                $on = $activeOn(Endorsement::ENDORSER_ORGANIZATION, (string) $org->id);
                $here = $on !== null && $on['kind'] === $subject['kind'];

                return [
                    'id' => (string) $org->id,
                    'name' => (string) $org->name,
                    'active_on' => $on,
                    'can_endorse' => $subject['open'] && ! $here && $org->status !== Organization::STATUS_DISSOLVED,
                    'can_withdraw' => $on !== null,
                ];
            })->values()->all(),
        ];
    }

    /** One keyset page, newest first. A bad cursor reads the first page. */
    private function page($query, ?string $cursor): array
    {
        $position = null;
        if ($cursor !== null && $cursor !== '' && strlen($cursor) <= 2048) {
            // A cursor is text from the address. One that does not decode to both keys reads the first page, never a fault.
            try {
                $position = Cursor::fromEncoded($cursor);
                $parts = $position?->toArray() ?? [];
                if (! array_key_exists('endorsed_at', $parts) || ! array_key_exists('id', $parts)
                    || ! is_scalar($parts['endorsed_at']) || ! is_scalar($parts['id'])) {
                    $position = null;
                }
            } catch (\Throwable) {
                $position = null;
            }
        }
        $page =$query->orderByDesc('endorsed_at')->orderByDesc('id')
            // The position is given here and never read from the request by the paginator: with no position the
            // paginator would decode the raw 'cursor' of the address itself, and a bad one would fault there.
            ->cursorPaginate(self::PAGE_SIZE, ['*'], '_civic_endorsements_position', $position);

        return [
            'items' => $page->items(),
            'next' => $page->nextCursor()?->encode(),
            'previous' => $page->previousCursor()?->encode(),
        ];
    }

    /** Display names of the endorsers on one page: people by the profile rule, organizations by name. */
    private function endorserNames(array $rows): array
    {
        $people = [];
        $orgs = [];
        foreach ($rows as $r) {
            if ($r->endorser_type === Endorsement::ENDORSER_ORGANIZATION) {
                $orgs[] = (string) $r->endorser_id;
            } else {
                $people[] = (string) $r->endorser_id;
            }
        }
        $out = [];
        foreach (CandidacyPanel::displayNames($people) as $id => $name) {
            $out[Endorsement::ENDORSER_USER.':'.$id] = (string) $name;
        }
        if ($orgs !== []) {
            foreach (DB::table('organizations')->whereIn('id', array_values(array_unique($orgs)))->get(['id', 'name']) as $org) {
                $out[Endorsement::ENDORSER_ORGANIZATION.':'.$org->id] = (string) $org->name;
            }
        }

        return $out;
    }

    /** Title and link of each subject on one page, by one bounded lookup per kind. */
    private function subjectLabels(array $rows): array
    {
        $byKind = [];
        foreach ($rows as $r) {
            $byKind[$r->subject_type][] = (string) $r->subject_id;
        }
        $out = [];
        foreach ($byKind as $kind => $ids) {
            $ids = array_values(array_unique($ids));
            switch ($kind) {
                case CivicEndorsement::SUBJECT_BILL:
                    foreach (DB::table('bills')->whereIn('id', $ids)->get(['id', 'title']) as $b) {
                        $out['bill:'.$b->id] = ['title' => (string) $b->title, 'href' => '/bills/'.$b->id];
                    }
                    break;
                case CivicEndorsement::SUBJECT_LAW:
                    foreach (DB::table('laws')->whereIn('id', $ids)->get(['id', 'title', 'act_number', 'enacting_bill_id']) as $l) {
                        $out['law:'.$l->id] = ['title' => trim($l->act_number.' '.$l->title),
                            'href' => $l->enacting_bill_id !== null ? '/bills/'.$l->enacting_bill_id : '/system/public-records'];
                    }
                    break;
                case CivicEndorsement::SUBJECT_REFERENDUM:
                    $questions = DB::table('referendum_questions')->whereIn('id', $ids)->get(['id', 'question', 'jurisdiction_id']);
                    $hrefs = $this->referendumHrefs($questions->pluck('jurisdiction_id')->map(fn ($v) => (string) $v)->all());
                    foreach ($questions as $q) {
                        $out['referendum:'.$q->id] = ['title' => (string) $q->question, 'href' => $hrefs[(string) $q->jurisdiction_id] ?? '/system/public-records'];
                    }
                    break;
                case CivicEndorsement::SUBJECT_PETITION:
                    foreach (DB::table('petitions')->whereIn('id', $ids)->get(['id', 'title']) as $p) {
                        $out['petition:'.$p->id] = ['title' => (string) $p->title, 'href' => '/civic/petitions/'.$p->id];
                    }
                    break;
                case CivicEndorsement::SUBJECT_CHAMBER_VOTE:
                    foreach (DB::table('chamber_votes')->whereIn('id', $ids)->get(['id', 'vote_type', 'legislature_id']) as $v) {
                        $out['chamber_vote:'.$v->id] = ['title' => ucfirst(str_replace('_', ' ', (string) $v->vote_type)),
                            'href' => $v->legislature_id !== null ? '/legislatures/'.$v->legislature_id.'/session' : '/system/public-records'];
                    }
                    break;
            }
        }

        return $out;
    }
}
