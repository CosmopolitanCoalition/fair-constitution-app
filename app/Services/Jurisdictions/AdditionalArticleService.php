<?php

namespace App\Services\Jurisdictions;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\ArticleProposal;
use App\Models\ChamberVote;
use App\Models\ChamberVoteProposal;
use App\Models\Law;
use App\Models\LawVersion;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\MultiJurisdictionVote;
use App\Services\AuditService;
use App\Services\ChamberVoteService;
use App\Services\ConstitutionalValidator;
use App\Services\EnactmentService;
use App\Services\Executive\ExecutiveFormationService;
use App\Services\MultiJurisdictionVoteService;
use App\Services\PublicRecordService;
use App\Support\ReaderLanguage;

/**
 * Lane exec-articles (W-0714): the additional articles of a jurisdiction
 * (Art. VII, registry key additional_articles).
 *
 * A serving member proposes a new article (title and text), an amendment of
 * one (new text), or its repeal. Which vote decides:
 *  - The jurisdiction has constituent jurisdictions (direct children with a
 *    legislature, the same rule conversions use): a multi_jurisdiction_votes
 *    row of kind additional_articles opens. It passes only when the number of
 *    constituents that say yes reaches the `required` the vote service
 *    computes through ConstitutionalValidator::supermajority.
 *  - No constituents: the legislature decides by its own supermajority
 *    through the chamber vote engine (both chambers of a bicameral
 *    legislature, by the engine's per-kind lanes). The registry has no
 *    chamber key for this, so the vote opens under committee_create, the
 *    supermajority key the F-LEG-012 / F-LEG-029 precedent uses; the
 *    proposal kind names the act.
 *
 * An adopted article is a law of kind constitutional_article. An amendment
 * adds a law version and keeps every earlier one. A repeal marks the law
 * repealed; its versions stay.
 *
 * Hard rules: settings an article states are checked with the existing
 * ConstitutionalValidator::checkSettingChange, and conditions on voting or
 * candidacy with the existing rights guard. A breach is refused with its
 * reason. Settings an article states are not applied here; settings change
 * through the setting bill (F-LEG-031).
 */
class AdditionalArticleService
{
    /** The chamber vote key used when there are no constituents (see class note). */
    public const CHAMBER_VOTE_TYPE = 'committee_create';

    public const FORM = 'F-LEG-040';

    public function __construct(
        private readonly AuditService $audit,
        private readonly PublicRecordService $records,
        private readonly ConstitutionalValidator $validator,
        private readonly EnactmentService $enactments,
        private readonly MultiJurisdictionVoteService $processes,
        private readonly ChamberVoteService $votes,
        private readonly ExecutiveFormationService $formation,
    ) {
    }

    // =========================================================================
    // Propose
    // =========================================================================

    /**
     * @param  array{action?: string, law_id?: string, title?: string, body?: string, provisions?: array}  $input
     * @return array<string, mixed>
     */
    public function propose(Legislature $legislature, LegislatureMember $proposer, array $input): array
    {
        $action = (string) ($input['action'] ?? ArticleProposal::ACTION_ADD);

        if (! in_array($action, ArticleProposal::ACTIONS, true)) {
            throw new ConstitutionalViolation(__('Choose to add, amend or repeal an article.'), 'Art. VII');
        }

        $title = trim((string) ($input['title'] ?? ''));
        $body = trim((string) ($input['body'] ?? ''));
        $law = null;

        if ($action === ArticleProposal::ACTION_ADD) {
            if ($title === '' || $body === '') {
                throw new ConstitutionalViolation(__('A new article needs a title and a text.'), 'Art. VII');
            }
        } else {
            $law = $this->articleOf($legislature, (string) ($input['law_id'] ?? ''));

            if ($action === ArticleProposal::ACTION_AMEND && $body === '') {
                throw new ConstitutionalViolation(__('An amendment needs the new text of the article.'), 'Art. VII');
            }

            $pending = ArticleProposal::query()
                ->where('law_id', (string) $law->id)
                ->where('status', ArticleProposal::STATUS_OPEN)
                ->exists();

            if ($pending) {
                throw new ConstitutionalViolation(__('This article already has an open proposal. Wait until it is decided.'), 'Art. VII');
            }
        }

        if (mb_strlen($title) > 255) {
            throw new ConstitutionalViolation(__('The title is longer than 255 characters.'), 'Art. VII');
        }

        $constituents = $this->formation->constituentJurisdictionIds($legislature);
        $provisions = $this->normalizeProvisions((array) ($input['provisions'] ?? []));

        // The hard rules, checked before any vote opens.
        $this->assertProvisions($provisions, $constituents !== []);

        $proposal = ArticleProposal::create([
            'jurisdiction_id' => (string) $legislature->jurisdiction_id,
            'legislature_id' => (string) $legislature->id,
            'proposed_by_member_id' => (string) $proposer->id,
            'action' => $action,
            'law_id' => $law?->id,
            'title' => $action === ArticleProposal::ACTION_ADD ? $title : ($law?->title),
            'body' => $action === ArticleProposal::ACTION_REPEAL ? null : $body,
            'provisions' => $provisions === [] ? null : $provisions,
            'path' => $constituents !== [] ? ArticleProposal::PATH_CONSTITUENTS : ArticleProposal::PATH_CHAMBER,
            'status' => ArticleProposal::STATUS_OPEN,
        ]);

        if ($constituents !== []) {
            $process = $this->processes->open(
                'additional_articles',
                $legislature,
                $constituents,
                MultiJurisdictionVote::BASIS_SUPERMAJORITY,
                null,
                ArticleProposal::SUBJECT_TYPE,
                (string) $proposal->id,
            );

            $proposal->forceFill(['process_id' => (string) $process->id])->save();

            return [
                'action' => 'article_proposed',
                'article_action' => $action,
                'proposal_id' => (string) $proposal->id,
                'path' => ArticleProposal::PATH_CONSTITUENTS,
                'process_id' => (string) $process->id,
                'constituents' => count($constituents),
                'required' => (int) $process->required,
            ];
        }

        $chamberProposal = ChamberVoteProposal::create([
            'legislature_id' => (string) $legislature->id,
            'proposal_kind' => ChamberVoteProposal::KIND_ADDITIONAL_ARTICLE,
            'payload' => ['article_proposal_id' => (string) $proposal->id, 'action' => $action, 'title' => $proposal->title],
            'proposed_by_member_id' => (string) $proposer->id,
            'status' => ChamberVoteProposal::STATUS_OPEN,
        ]);

        $vote = $this->votes->open(
            bodyType: ChamberVote::BODY_LEGISLATURE,
            bodyId: (string) $legislature->id,
            voteType: self::CHAMBER_VOTE_TYPE,
            votable: $chamberProposal,
            stage: ChamberVote::STAGE_FLOOR,
            opener: $proposer,
        );

        $chamberProposal->forceFill(['vote_id' => (string) $vote->id])->save();
        $proposal->forceFill(['chamber_proposal_id' => (string) $chamberProposal->id, 'vote_id' => (string) $vote->id])->save();

        return [
            'action' => 'article_proposed',
            'article_action' => $action,
            'proposal_id' => (string) $proposal->id,
            'path' => ArticleProposal::PATH_CHAMBER,
            'chamber_proposal_id' => (string) $chamberProposal->id,
            'vote_id' => (string) $vote->id,
        ];
    }

    /**
     * A constituent chamber moves its decision to a vote of its own (ordinary
     * majority, the generic constituent consent vote).
     */
    public function openConstituentConsent(MultiJurisdictionVote $process, Legislature $chamber, LegislatureMember $opener): ChamberVote
    {
        if ($process->kind !== 'additional_articles' || $process->subject_type !== ArticleProposal::SUBJECT_TYPE) {
            throw new ConstitutionalViolation(__('This is not an additional-article vote.'), 'Art. VII');
        }

        return $this->formation->openConstituentConsentVote($process, $chamber, $opener);
    }

    // =========================================================================
    // Decide
    // =========================================================================

    /** The constituent vote closed: apply on a pass, close on a fail. */
    public function onProcessEvaluated(MultiJurisdictionVote $process): void
    {
        if ($process->status === MultiJurisdictionVote::STATUS_OPEN) {
            return;
        }

        $proposal = ArticleProposal::query()->where('process_id', (string) $process->id)->first();

        if ($proposal === null || $proposal->status !== ArticleProposal::STATUS_OPEN) {
            return;
        }

        if ($process->status !== MultiJurisdictionVote::STATUS_PASSED) {
            $this->reject($proposal, 'multi_jurisdiction_vote', (string) $process->id);

            return;
        }

        $this->apply($proposal, 'multi_jurisdiction_vote', (string) $process->id);
    }

    /**
     * The legislature adopted the article at its supermajority (no constituents).
     *
     * @return array{0: string, 1: string} [result_type, result_id]
     */
    public function adoptFromChamber(ChamberVoteProposal $chamberProposal, ChamberVote $vote): array
    {
        $proposal = ArticleProposal::query()->where('chamber_proposal_id', (string) $chamberProposal->id)->firstOrFail();

        if ($proposal->status !== ArticleProposal::STATUS_OPEN) {
            return ['article_proposals', (string) $proposal->id];
        }

        $law = $this->apply($proposal, 'chamber_vote', (string) $vote->id);

        return $law !== null ? ['laws', (string) $law->id] : ['article_proposals', (string) $proposal->id];
    }

    /** The legislature's vote failed. */
    public function rejectFromChamber(ChamberVoteProposal $chamberProposal): void
    {
        $proposal = ArticleProposal::query()->where('chamber_proposal_id', (string) $chamberProposal->id)->first();

        if ($proposal !== null && $proposal->status === ArticleProposal::STATUS_OPEN) {
            $this->reject($proposal, 'chamber_vote', (string) $chamberProposal->vote_id);
        }
    }

    /**
     * Write the adopted change: a new article (version 1), an amendment (a new
     * version, the old ones kept) or a repeal. Returns the article's law.
     */
    public function apply(ArticleProposal $proposal, string $sourceRefType, string $sourceRefId): ?Law
    {
        $legislature = Legislature::query()->findOrFail((string) $proposal->legislature_id);

        // The hard rules are checked again at adoption, in case a bound
        // changed while the vote was open. A breach closes the proposal
        // without effect; it never blocks the vote from closing.
        try {
            $this->assertProvisions((array) ($proposal->provisions ?? []), $proposal->path === ArticleProposal::PATH_CONSTITUENTS);
        } catch (ConstitutionalViolation) {
            $this->reject($proposal, $sourceRefType, $sourceRefId);

            return null;
        }

        if ($proposal->action === ArticleProposal::ACTION_ADD) {
            $law = $this->enactments->enactConstitutionalArticle(
                $legislature,
                (string) $proposal->title,
                (string) $proposal->body,
                $sourceRefType,
                $sourceRefId,
            );
        } else {
            $law = Law::query()->find((string) $proposal->law_id);

            if ($law === null || $law->status === Law::STATUS_REPEALED) {
                // The article was repealed while this vote was open: nothing to change.
                $this->reject($proposal, $sourceRefType, $sourceRefId);

                return null;
            }

            if ($proposal->action === ArticleProposal::ACTION_AMEND) {
                $law = $this->enactments->amendLaw(
                    $law,
                    (string) $proposal->body,
                    LawVersion::SOURCE_LEGISLATIVE_AMENDMENT,
                    $sourceRefType,
                    $sourceRefId,
                    self::FORM,
                );
            } else {
                $law->forceFill(['status' => Law::STATUS_REPEALED])->save();

                $this->audit->append(
                    module: 'legislature',
                    event: 'law.repealed',
                    payload: [
                        'law_id' => (string) $law->id,
                        'act_number' => $law->act_number,
                        'kind' => $law->kind,
                        'version_no' => (int) $law->current_version_no,
                        'source_ref' => [$sourceRefType => $sourceRefId],
                    ],
                    ref: self::FORM,
                    jurisdictionId: (string) $law->jurisdiction_id,
                );

                $this->records->publish(
                    kind: 'act',
                    title: __(':act repealed', ['act' => $law->act_number]),
                    body: __('The additional article ":title" is repealed. Its text and history stay on record.', ['title' => $law->title]),
                    attrs: [
                        'jurisdiction_id' => (string) $law->jurisdiction_id,
                        'legislature_id' => (string) $law->legislature_id,
                        'via_form' => self::FORM,
                        'subject_type' => 'law',
                        'subject_id' => (string) $law->id,
                    ],
                );
            }
        }

        $proposal->forceFill([
            'status' => ArticleProposal::STATUS_ADOPTED,
            'law_id' => (string) $law->id,
            'result_version_no' => (int) $law->current_version_no,
            'decided_at' => now(),
        ])->save();

        $this->audit->append(
            module: 'legislature',
            event: 'article.adopted',
            payload: [
                'proposal_id' => (string) $proposal->id,
                'article_action' => $proposal->action,
                'law_id' => (string) $law->id,
                'version_no' => (int) $law->current_version_no,
                'path' => $proposal->path,
                'source_ref' => [$sourceRefType => $sourceRefId],
            ],
            ref: self::FORM,
            jurisdictionId: (string) $proposal->jurisdiction_id,
        );

        return $law;
    }

    private function reject(ArticleProposal $proposal, string $sourceRefType, string $sourceRefId): void
    {
        $proposal->forceFill(['status' => ArticleProposal::STATUS_REJECTED, 'decided_at' => now()])->save();

        $this->audit->append(
            module: 'legislature',
            event: 'article.rejected',
            payload: [
                'proposal_id' => (string) $proposal->id,
                'article_action' => $proposal->action,
                'law_id' => $proposal->law_id !== null ? (string) $proposal->law_id : null,
                'path' => $proposal->path,
                'source_ref' => [$sourceRefType => $sourceRefId],
            ],
            ref: self::FORM,
            jurisdictionId: (string) $proposal->jurisdiction_id,
        );
    }

    // =========================================================================
    // Hard rules
    // =========================================================================

    /**
     * Provisions are optional. `settings`: setting key => value the article
     * states. `conditions`: anything the article would require of a voter or
     * a candidate. Values from a form arrive as text and are read as numbers
     * or true/false where they look like one.
     *
     * @return array<string, array<string, mixed>>
     */
    public function normalizeProvisions(array $provisions): array
    {
        $unknown = array_diff(array_keys($provisions), ['settings', 'conditions']);

        if ($unknown !== []) {
            throw new ConstitutionalViolation(
                __('An article can state settings and conditions only (not: :keys).', ['keys' => ReaderLanguage::list($unknown)]),
                'Art. VII'
            );
        }

        $out = [];

        $settings = [];
        foreach ((array) ($provisions['settings'] ?? []) as $key => $value) {
            $key = trim((string) $key);
            if ($key === '') {
                continue;
            }
            $settings[$key] = self::readValue($value);
        }
        if ($settings !== []) {
            $out['settings'] = $settings;
        }

        $conditions = array_filter((array) ($provisions['conditions'] ?? []), fn ($v, $k) => trim((string) $k) !== '', ARRAY_FILTER_USE_BOTH);
        if ($conditions !== []) {
            $out['conditions'] = $conditions;
        }

        return $out;
    }

    /**
     * Refuse an article that contradicts a hard rule. Each stated setting
     * runs through ConstitutionalValidator::checkSettingChange (bounds, the
     * allowed voting method, the supermajority fraction, the lockstep and
     * ordering rules, and the dual-door keys, which need the constituent
     * door). Conditions run through the rights guard of the candidacy form;
     * any condition is refused, because voting and candidacy have no
     * requirement beyond residency (Art. I).
     */
    public function assertProvisions(array $provisions, bool $constituentDoor): void
    {
        foreach ((array) ($provisions['settings'] ?? []) as $key => $value) {
            $this->validator->checkSettingChange([
                'setting_key' => (string) $key,
                'value' => $value,
                'requires_constituent_consent' => $constituentDoor,
            ]);
        }

        $conditions = (array) ($provisions['conditions'] ?? []);

        if ($conditions === []) {
            return;
        }

        $reason = __('An additional article cannot add a condition or a charge to voting or to standing for office. Residency is the only requirement.');

        try {
            $this->validator->check('F-IND-011', $conditions);
        } catch (ConstitutionalViolation $e) {
            throw new ConstitutionalViolation($reason.' ('.$e->getMessage().')', $e->citation);
        }

        throw new ConstitutionalViolation($reason, 'Art. I');
    }

    private static function readValue(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $trimmed = trim($value);

        if ($trimmed === 'true' || $trimmed === 'false') {
            return $trimmed === 'true';
        }

        if (is_numeric($trimmed)) {
            return str_contains($trimmed, '.') ? (float) $trimmed : (int) $trimmed;
        }

        return $trimmed;
    }

    // =========================================================================
    // Read
    // =========================================================================

    /** The in-force or repealed article this legislature may change, or refuse. */
    private function articleOf(Legislature $legislature, string $lawId): Law
    {
        $law = $lawId !== '' ? Law::query()->find($lawId) : null;

        if ($law === null
            || $law->kind !== Law::KIND_CONSTITUTIONAL_ARTICLE
            || (string) $law->jurisdiction_id !== (string) $legislature->jurisdiction_id) {
            throw new ConstitutionalViolation(__('Choose an additional article of this jurisdiction.'), 'Art. VII');
        }

        if ($law->status === Law::STATUS_REPEALED) {
            throw new ConstitutionalViolation(__('This article is repealed. Propose a new article instead.'), 'Art. VII');
        }

        return $law;
    }

    /**
     * The articles of one jurisdiction with their full version history, and
     * the latest proposals with their vote progress. Bounded reads only.
     *
     * @return array{articles: list<array<string, mixed>>, proposals: list<array<string, mixed>>}
     */
    public function forJurisdiction(string $jurisdictionId, int $limit = 100): array
    {
        $laws = Law::query()
            ->where('jurisdiction_id', $jurisdictionId)
            ->whereIn('status', [Law::STATUS_IN_FORCE, Law::STATUS_AMENDED, Law::STATUS_REPEALED])
            ->where('kind', Law::KIND_CONSTITUTIONAL_ARTICLE)
            ->orderBy('enacted_at')
            ->limit($limit)
            ->get();

        $versions = $laws->isEmpty() ? collect() : LawVersion::query()
            ->whereIn('law_id', $laws->pluck('id')->all())
            ->orderByDesc('version_no')
            ->get()
            ->groupBy('law_id');

        $articles = $laws->map(fn (Law $law) => [
            'id' => (string) $law->id,
            'act_number' => $law->act_number,
            'title' => $law->title,
            'status' => $law->status === Law::STATUS_REPEALED ? 'repealed' : 'in_force',
            'enacted_on' => $law->enacted_at?->toDateString(),
            'current_version_no' => (int) $law->current_version_no,
            'versions' => collect($versions[(string) $law->id] ?? [])->map(fn (LawVersion $v) => [
                'version_no' => (int) $v->version_no,
                'text' => $v->text,
                'source' => $v->source,
                'created_on' => $v->created_at?->toDateString(),
            ])->values()->all(),
        ])->values()->all();

        $rows = \Illuminate\Support\Facades\Schema::hasTable('article_proposals')
            ? ArticleProposal::query()
                ->where('jurisdiction_id', $jurisdictionId)
                ->orderByDesc('created_at')
                ->limit(30)
                ->get()
            : collect();

        $processIds = $rows->pluck('process_id')->filter()->all();
        $processes = $processIds === [] ? collect() : MultiJurisdictionVote::query()
            ->whereIn('id', $processIds)
            ->with('consents')
            ->get()
            ->keyBy('id');

        $voteIds = $rows->pluck('vote_id')->filter()->all();
        $chamberVotes = $voteIds === [] ? collect() : ChamberVote::query()
            ->whereIn('id', $voteIds)
            ->with('tallies')
            ->get()
            ->keyBy('id');

        $proposals = $rows->map(function (ArticleProposal $row) use ($processes, $chamberVotes) {
            $process = $row->process_id !== null ? ($processes[$row->process_id] ?? null) : null;
            $vote = $row->vote_id !== null ? ($chamberVotes[$row->vote_id] ?? null) : null;

            return [
                'id' => (string) $row->id,
                'action' => $row->action,
                'title' => $row->title,
                'body' => $row->body,
                'path' => $row->path,
                'status' => $row->status,
                'law_id' => $row->law_id !== null ? (string) $row->law_id : null,
                'result_version_no' => $row->result_version_no,
                'proposed_on' => $row->created_at?->toDateString(),
                'decided_on' => $row->decided_at?->toDateString(),
                'process' => $process !== null ? [
                    'id' => (string) $process->id,
                    'status' => $process->status,
                    'total' => (int) $process->constituent_total,
                    'required' => (int) $process->required,
                    'yes' => (int) $process->yes_count,
                    'no' => (int) $process->no_count,
                    'pending_jurisdiction_ids' => $process->consents
                        ->where('result', 'pending')
                        ->whereNull('chamber_vote_id')
                        ->pluck('jurisdiction_id')
                        ->map(fn ($id) => (string) $id)
                        ->values()
                        ->all(),
                ] : null,
                'chamber_vote' => $vote !== null ? [
                    'id' => (string) $vote->id,
                    'status' => $vote->status,
                    'outcome' => $vote->outcome,
                    'lanes' => $vote->tallies->map(fn ($t) => [
                        'lane' => $t->lane,
                        'yes' => (int) ($t->yes ?? 0),
                        'serving' => (int) $t->serving,
                        'required_yes' => (int) $t->required_yes,
                    ])->values()->all(),
                    'href' => '/legislatures/'.$row->legislature_id.'/chamber',
                ] : null,
            ];
        })->values()->all();

        return ['articles' => $articles, 'proposals' => $proposals];
    }
}
