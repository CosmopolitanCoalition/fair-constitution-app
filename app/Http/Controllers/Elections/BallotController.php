<?php

namespace App\Http\Controllers\Elections;

use App\Domain\Ballots\BallotBox;
use App\Domain\Ballots\BallotReceiptHolder;
use App\Domain\Ballots\ReceiptFlash;
use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Forms\Handlers\BallotSubmission;
use App\Domain\Forms\Support\RaceFootprint;
use App\Http\Controllers\Controller;
use App\Http\Presenters\StvRoundPresenter;
use App\Jobs\Elections\RankedStandingsRollupJob;
use App\Models\BallotEnvelope;
use App\Models\Candidacy;
use App\Models\Election;
use App\Models\ElectionRace;
use App\Models\ReferendumQuestion;
use App\Support\ElectionPhase;
use App\Support\SurfaceMeta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * FE-B5 — RankedBallot (PHASE_B_DESIGN_frontend.md §B.5 + §D).
 *
 *   GET  /elections/{election}/ranked-ballot[?race=]   — show
 *   POST /elections/{election}/races/{race}/ballots    — store (F-IND-007)
 *   POST /elections/{election}/referendum-ballots      — storeReferendum (F-IND-008; question-scoped)
 *   POST /receipt-check                                — receiptCheck (public)
 *
 * Receipt flow (§D.3/§D.4): the engine files F-IND-007; BallotBox stashes
 * the {ballot_hash, salt} receipt in the request-scoped
 * BallotReceiptHolder; this controller reads it AFTER file() returns and
 * flashes the hash only, closed under the app key (ReceiptFlash, lane
 * ballot-review W-0689) — session flash is single-pull by construction: the
 * redirect-back response is the only place the hash ever crosses the wire
 * tied to this session. Nothing voter-linked persists it.
 *
 * Write-in search is search-driven through an Inertia partial reload of
 * THIS route (`only: ['writeInMatches'], data: { wq }`) — Earth races can
 * hold thousands of validated non-finalists; the page never enumerates.
 */
class BallotController extends Controller
{
    /** Ballot (Ranked) machine — display contract (§B.5; ESM-05). */
    public const BALLOT_MACHINE = ['Issued', 'Marked', 'Committed', 'Counted', 'Anonymized-Published'];

    public function __construct(
        private readonly ConstitutionalEngine $engine,
        private readonly BallotReceiptHolder $receipts,
    ) {
    }

    public function show(Request $request, Election $election): Response|RedirectResponse
    {
        $user = $request->user();
        $userId = (string) $user->getKey();

        // Race resolution (§B conventions): the viewer's association
        // resolved into this election's race footprints; ?race= narrows
        // multi-race matches but can never bind a foreign race.
        $binding = RaceFootprint::bestRaceForUser($userId, (string) $election->id, $request->query('race'))
            ?? RaceFootprint::bestRaceForUser($userId, (string) $election->id);

        if ($binding === null) {
            // Non-R-04 viewers (or viewers outside every footprint) → the
            // open ballot, with the rights chain spelled out (§B.5).
            return redirect("/elections/{$election->id}/open-ballot")->with(
                'status',
                __('The ranked ballot requires a jurisdictional association inside this race. Voting and candidacy unlock together at residency verification (Art. I). You can browse the open ballot.')
            );
        }

        $race = ElectionRace::query()->findOrFail((string) $binding->race_id);

        $envelope = BallotEnvelope::query()
            ->where('race_id', (string) $race->id)
            ->where('user_id', $userId)
            ->where('kind', BallotEnvelope::KIND_RANKED)
            ->first(['committed_at']);

        return Inertia::render('Elections/RankedBallot', [
            'surface' => SurfaceMeta::for('elections/ranked-ballot'),
            'race' => [
                'id'               => (string) $race->id,
                'election_id'      => (string) $election->id,
                'label'            => $this->raceLabel($race),
                'seats'            => (int) $race->seats,
                'finalist_count'   => (int) $race->finalist_count,
                'phase'            => ElectionPhase::phase($election),
                'ranked_closes_at' => $election->ranked_closes_at?->toIso8601String(),
            ],
            'finalists'         => $this->finalists($race),
            'writeInsAvailable' => $this->writeInsAvailable($race),
            'alreadyVoted'      => $envelope !== null
                ? ['committed_at' => $envelope->committed_at?->toIso8601String()]
                : null,
            // Phase C (C-R1): the F-LEG-023/petition pipeline fills the
            // Phase B slot — scheduled questions of THIS election the
            // viewer's association covers.
            'referendum'        => $this->referendumProp($election, $userId),
            'referendumVoted'   => $this->referendumVoted($election, $userId),
            // Live first-preference projection — a PURE cache read of the daily
            // out-of-band rollup (RankedStandingsRollupJob); never a decrypt
            // (Art. II). Null until the first rollup finds ballots — the Vue
            // renders nothing.
            'liveAggregate'     => $this->liveAggregate($race),
            'machine'           => self::BALLOT_MACHINE,
            // Search-driven write-in lookup (partial reload only).
            'writeInMatches'    => Inertia::optional(
                fn () => $this->searchWriteIns($race, (string) $request->query('wq', ''))
            ),
        ]);
    }

    /**
     * The daily-frozen first-preference projection for the viewer's race — a
     * PURE CACHE READ of the out-of-band RankedStandingsRollupJob's aggregate.
     * It NEVER decrypts (the daily rollup is the only out-of-band decrypt
     * caller; Art. II, RankedLiveAggregateTest). Names are resolved at read
     * time; the cache holds
     * only candidacy ids + counts. Returns null when no aggregate exists yet.
     *
     * @return array{ballotsSoFar: int, asOf: ?string, step: int, quotaIfClosedNow: int, top: list<array{0: string, 1: int}>, remainderNote: ?string}|null
     */
    private function liveAggregate(ElectionRace $race): ?array
    {
        $agg = Cache::get(RankedStandingsRollupJob::CACHE_PREFIX.$race->id);

        if (! is_array($agg) || (int) ($agg['valid'] ?? 0) < 1) {
            return null;
        }

        $names = app(StvRoundPresenter::class)->candidateRefs((string) $race->id);

        $top = [];
        $tail = 0;

        foreach (($agg['first_prefs'] ?? []) as $candidacyId => $votes) {
            if (count($top) < 12) {
                $top[] = [$names[$candidacyId]['name'] ?? __('Unknown candidate'), (int) $votes];
            } else {
                $tail++;
            }
        }

        return [
            'ballotsSoFar'     => (int) $agg['valid'],
            'asOf'             => $agg['as_of'] ?? null,
            // W-0759: the preview changes only after this many new ballots.
            'step'             => BallotBox::SMALLEST_CROWD,
            'quotaIfClosedNow' => (int) $agg['quota'],
            'top'              => $top,
            'remainderNote'    => $tail > 0
                ? trans_choice('{1} +:count more candidate with first-preference support|[2,*] +:count more candidates with first-preference support', $tail, ['count' => $tail])
                : null,
        ];
    }

    /** F-IND-007 — commit the ranked ballot through the engine (§D.3). */
    public function store(Request $request, Election $election, ElectionRace $race): RedirectResponse
    {
        abort_unless((string) $race->election_id === (string) $election->id, 404);

        $validated = $this->validateWithoutOldInput($request, [
            'rankings'   => ['required', 'array', 'min:1'],
            'rankings.*' => ['required', 'uuid'],
        ]);

        $this->engine->file('F-IND-007', $request->user(), [
            'race_id'         => (string) $race->id,
            'rankings'        => array_values($validated['rankings']),
            'jurisdiction_id' => (string) $race->jurisdiction_id,
        ]);

        // The out-of-band receipt (BallotBoxDelegate contract): read once,
        // flash once. After this redirect renders, the hash is gone — no
        // GET endpoint returns it, ballots carry no user link, envelopes
        // carry no hash.
        $receipt = $this->receipts->take();

        $redirect = redirect("/elections/{$election->id}/ranked-ballot")
            ->with('status', __('Ballot committed. Your participation is recorded; your choices are sealed.'));

        // Lane ballot-review (W-0689): the hash is flashed closed, the salt not at all.
        if ($receipt !== null) {
            ReceiptFlash::put($redirect, $receipt);
        }

        return $redirect;
    }

    /**
     * F-IND-008 — commit the referendum ballot through the engine
     * (Phase C C-R1: the Phase B 422 stub goes LIVE). Question-scoped:
     * the body names {question_id, choice}; the handler validates the
     * window + association and BallotBox writes the envelope/anonymous
     * ballot pair under the election's wrapped key. Same single-pull
     * receipt flash as the ranked path.
     */
    public function storeReferendum(Request $request, Election $election): RedirectResponse
    {
        $validated = $this->validateWithoutOldInput($request, [
            'question_id' => ['required', 'uuid'],
            'choice'      => ['required', 'in:yes,no'],
        ]);

        $question = ReferendumQuestion::query()->findOrFail($validated['question_id']);

        abort_unless((string) $question->election_id === (string) $election->id, 404);

        $this->engine->file('F-IND-008', $request->user(), [
            'question_id'     => (string) $question->id,
            'choice'          => $validated['choice'],
            'jurisdiction_id' => (string) $question->jurisdiction_id,
        ]);

        $receipt = $this->receipts->take();

        $redirect = redirect("/elections/{$election->id}/ranked-ballot")
            ->with('status', __('Referendum ballot committed. Your participation is recorded; your choice is sealed.'));

        // Lane ballot-review (W-0689): the hash is flashed closed, the salt not at all.
        if ($receipt !== null) {
            ReceiptFlash::put($redirect, $receipt);
        }

        return $redirect;
    }

    /**
     * POST /receipt-check {hash} — public, unauthenticated-OK (§D): the
     * lookup is anonymized by design; anyone may check any hash against
     * ballots.ballot_hash. Returns found/cast_bucket/counted only — a
     * ballot row carries nothing else linkable.
     */
    public function receiptCheck(Request $request): JsonResponse
    {
        $raw = (string) $request->input('hash', '');
        $hash = strtolower(preg_replace('/\s+/', '', $raw) ?? '');

        if (! preg_match('/^[0-9a-f]{64}$/', $hash)) {
            return response()->json([
                'found'   => false,
                'invalid' => true,
                'message' => __('Not a receipt hash. Receipts are 64 hexadecimal characters.'),
            ]);
        }

        $ballot = app(BallotBox::class)->receipt($hash);

        if ($ballot === null) {
            return response()->json([
                'found'   => false,
                'invalid' => false,
                'message' => __('Not found. Check for typos; hashes are 64 characters.'),
            ]);
        }

        return response()->json([
            'found'       => true,
            'cast_bucket' => $ballot['cast_bucket']?->toIso8601String(),
            'counted'     => $ballot['counted'],
        ]);
    }

    /**
     * Lane ballot-review (W-0689): validate a ballot request without keeping its input.
     *
     * The usual validation failure sends the request back with its input in the session as
     * old input. For a ballot that input is a ranking or a choice, and the session row names
     * the voter. Here a browser request goes back with the errors only. A JSON request gets
     * the usual 422 answer, which keeps nothing in the session.
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function validateWithoutOldInput(Request $request, array $rules): array
    {
        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            if ($request->expectsJson()) {
                throw new ValidationException($validator);
            }

            throw new HttpResponseException(back()->withErrors($validator));
        }

        return $validator->validated();
    }

    // -------------------------------------------------------------------------
    // Props builders
    // -------------------------------------------------------------------------

    /**
     * The Phase B referendum slot, filled (C-R1): the first SCHEDULED
     * question of this election whose jurisdiction the viewer's active
     * associations cover. Null when none — the page renders nothing.
     */
    private function referendumProp(Election $election, string $userId): ?array
    {
        $question = ReferendumQuestion::query()
            ->where('election_id', (string) $election->id)
            ->where('status', ReferendumQuestion::STATUS_SCHEDULED)
            ->whereIn('jurisdiction_id', function ($sub) use ($userId) {
                $sub->select('jurisdiction_id')
                    ->from('residency_confirmations')
                    ->where('user_id', $userId)
                    ->where('is_active', true);
            })
            ->orderBy('created_at')
            ->first();

        if ($question === null) {
            return null;
        }

        return [
            'id'        => (string) $question->id,
            'title'     => __('Referendum question'),
            'text'      => $question->question,
            'law_text'  => $question->law_text,
            'act_type'  => $question->act_type,
            'threshold' => $question->threshold,
            'origin'    => $question->origin,
        ];
    }

    private function referendumVoted(Election $election, string $userId): bool
    {
        return BallotEnvelope::query()
            ->where('user_id', $userId)
            ->where('kind', BallotEnvelope::KIND_REFERENDUM)
            ->whereIn('referendum_question_id', function ($sub) use ($election) {
                $sub->select('id')
                    ->from('referendum_questions')
                    ->where('election_id', (string) $election->id);
            })
            ->exists();
    }

    /**
     * The finalist roster — top X in frozen cutoff order (frozen standings
     * rollup, registration seniority on ties — the same ordering the
     * cutoff applied).
     *
     * @return list<array{candidacy_id: string, name: string, profile_href: string}>
     */
    private function finalists(ElectionRace $race): array
    {
        // The ballot of a real community lists real people only (W-0494).
        return \App\Support\CommunityMode::joinedUsers(DB::table('candidacies as c')
            ->join('users as u', 'u.id', '=', 'c.user_id'), 'u')
            ->leftJoin('approval_standings as s', function ($join) {
                $join->on('s.candidacy_id', '=', 'c.id')->where('s.is_frozen', true);
            })
            ->where('c.race_id', (string) $race->id)
            ->where('c.status', Candidacy::STATUS_FINALIST)
            ->whereNull('c.deleted_at')
            ->orderByRaw('s.approvals_count DESC NULLS LAST')
            ->orderBy('c.validated_at')
            ->orderBy('c.id')
            ->get(['c.id', 'u.name', 'u.display_name'])
            ->map(fn ($row) => [
                'candidacy_id' => (string) $row->id,
                'name'         => $row->display_name ?: $row->name,
                'profile_href' => '/candidates/' . $row->id,
            ])
            ->all();
    }

    /** Count only — the list is search-driven, never enumerated (§B.5). */
    private function writeInsAvailable(ElectionRace $race): int
    {
        return \App\Support\CommunityMode::people(Candidacy::query())
            ->where('race_id', (string) $race->id)
            ->whereIn('status', BallotSubmission::RANKABLE_STATUSES)
            ->where('status', '!=', Candidacy::STATUS_FINALIST)
            ->count();
    }

    /**
     * Server-side write-in search over the race's rankable non-finalists.
     *
     * @return list<array{candidacy_id: string, name: string, status: string}>
     */
    private function searchWriteIns(ElectionRace $race, string $q): array
    {
        $q = trim($q);

        if (mb_strlen($q) < 2) {
            return [];
        }

        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);

        return \App\Support\CommunityMode::joinedUsers(DB::table('candidacies as c')
            ->join('users as u', 'u.id', '=', 'c.user_id'), 'u')
            ->where('c.race_id', (string) $race->id)
            ->whereIn('c.status', BallotSubmission::RANKABLE_STATUSES)
            ->where('c.status', '!=', Candidacy::STATUS_FINALIST)
            ->whereNull('c.deleted_at')
            ->where(function ($query) use ($escaped) {
                $query->where('u.name', 'ilike', "%{$escaped}%")
                    ->orWhere('u.display_name', 'ilike', "%{$escaped}%");
            })
            ->orderBy('u.name')
            ->limit(10)
            ->get(['c.id', 'c.status', 'u.name', 'u.display_name'])
            ->map(fn ($row) => [
                'candidacy_id' => (string) $row->id,
                'name'         => $row->display_name ?: $row->name,
                'status'       => $row->status,
            ])
            ->all();
    }

    private function raceLabel(ElectionRace $race): string
    {
        $jurisdiction = $race->jurisdiction?->name ?? __('Race');

        if ($race->isAtLarge()) {
            return trans_choice('{1} :jurisdiction at-large, :seats seat|[2,*] :jurisdiction at-large, :seats seats', (int) $race->seats, ['jurisdiction' => $jurisdiction, 'seats' => $race->seats]);
        }

        $number = $race->district?->district_number;

        return $number !== null
            ? trans_choice('{1} :jurisdiction, district :number · :seats seat|[2,*] :jurisdiction, district :number · :seats seats', (int) $race->seats, ['jurisdiction' => $jurisdiction, 'number' => $number, 'seats' => $race->seats])
            : trans_choice('{1} :jurisdiction, :seats seat|[2,*] :jurisdiction, :seats seats', (int) $race->seats, ['jurisdiction' => $jurisdiction, 'seats' => $race->seats]);
    }
}
