<?php

namespace App\Domain\Ballots;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\Ballot;
use App\Models\BallotEnvelope;
use App\Models\Election;
use App\Models\ElectionRace;
use App\Models\ReferendumQuestion;
use App\Models\User;
use App\Services\AuditService;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * THE single writer of the secrecy boundary (design §B.5.1) — the only
 * code unit allowed to insert into `ballot_envelopes` or `ballots`.
 * BallotSecrecyTest greps the codebase for rogue writers; adding another
 * insert path is a constitutional violation, not a refactor.
 *
 * The write pipeline — ONE transaction, in order:
 *   1. envelope insert (voter-linked, content-free) — the DB unique
 *      (race_id, user_id, kind) is the double-vote authority; a unique
 *      violation surfaces as DoubleVoteException (citation Art. II §2).
 *   2. per-election data key ensured (generated under row lock on first
 *      ballot if WI-B3's ranked_open hook hasn't already — two concurrent
 *      first ballots can never mint two keys).
 *   3. ballot insert (content, voter-free): sodium-encrypted canonical
 *      rankings, fresh 32-byte salt, ballot_hash = sha256(salt ‖ canonical),
 *      HOUR-TRUNCATED cast_bucket — deliberately NO other timestamp
 *      anywhere on the row (wall-clock insert time is a linking channel).
 * Returns the {ballot_hash, salt} receipt — shown once, stored nowhere
 * voter-linked.
 *
 * AUDIT DISCIPLINE (§B.5.6) — exactly ONE chain entry per ballot, payload
 * participation ONLY ({race_id, envelope_id}): NEVER the ballot_hash
 * (hash + chain-seq adjacency would re-link voter↔ballot), NEVER rankings,
 * never the salt. Two entry points keep that exact:
 *   - commit()          — standalone/system callers: appends the
 *                         'ballot.committed' entry itself.
 *   - commitForEngine() — the F-IND-007 path via EngineBallotBox
 *                         (BallotBoxDelegate): returns the chain-safe
 *                         payload WITHOUT appending — ConstitutionalEngine
 *                         records that payload as the handler's
 *                         'ballot.committed' entry (one entry, same shape).
 *
 * decryptForCount() — TRUST BOUNDARY: this method takes no actor and does
 * no authorization. Anything holding the app key + DB can decrypt ballots
 * (§B.5.2 states this plainly: encryption protects against DB
 * exfiltration, not the server operator). The boundary is therefore
 * code-shaped, not credential-shaped: its only legitimate callers are the
 * tabulation pipeline (TabulateElectionJob / CountbackService, WI-B5) and
 * audit re-runs — never a controller, never anything with an HTTP request
 * in its call stack. Decrypted rankings exist only in memory and flow
 * straight into BallotSet grouping, which strips even ordering.
 */
class BallotBox
{
    /**
     * W-0759: the smallest number of ballots that hides one voter. The daily preview of a race is
     * shown from this many ballots on, and changes only after this many new ballots. Desk default
     * of 2026-12-23: the number of the batch rule of 2026-12-20.
     */
    public const SMALLEST_CROWD = 20;

    public function __construct(
        private readonly AuditService $audit,
    ) {
    }

    /**
     * Commit one ranked ballot. See class docblock for the exact sequence.
     *
     * @param  list<string>  $rankings  ordered candidacy UUIDs, most-preferred
     *                                  first (write-ins included — any validated
     *                                  candidacy id, tabulated identically)
     *
     * @throws DoubleVoteException        second ballot in the same race/kind
     * @throws ConstitutionalViolation    ranked window not open
     * @throws \InvalidArgumentException  malformed rankings (not UUIDs, repeats, empty)
     */
    public function commit(User $voter, ElectionRace $race, array $rankings, string $kind = Ballot::KIND_RANKED): BallotReceipt
    {
        return DB::transaction(function () use ($voter, $race, $rankings, $kind): BallotReceipt {
            [$receipt, $payload] = $this->write($voter, $race, $rankings, $kind);

            // Participation-only audit entry (design §B.5.6).
            $this->audit->append(
                module: 'elections',
                event: 'ballot.committed',
                payload: $payload,
                ref: 'F-IND-007',
                actorId: $voter->id,
                jurisdictionId: $race->jurisdiction_id,
            );

            return $receipt;
        });
    }

    /**
     * The F-IND-007 engine path (called via EngineBallotBox): same write
     * pipeline, NO audit append — the returned payload IS the chain entry
     * (ConstitutionalEngine appends it as the handler's 'ballot.committed'
     * event inside the same engine transaction). Appending here too would
     * double-enter every ballot.
     *
     * @param  list<string>  $rankings
     * @return array{0: BallotReceipt, 1: array{race_id: string, envelope_id: string}}
     */
    public function commitForEngine(User $voter, ElectionRace $race, array $rankings): array
    {
        return DB::transaction(fn (): array => $this->write($voter, $race, $rankings, Ballot::KIND_RANKED));
    }

    /**
     * The F-IND-008 engine path (Phase C — the "extended with question id"
     * evolution the B-7 migration anticipated): same secrecy boundary,
     * question-scoped. Envelope (kind 'referendum', referendum_question_id,
     * race_id NULL — voter-linked, content-free) + anonymous ballot row
     * (question id in clear — no voter linkage, so it leaks nothing; the
     * {question_id, choice} payload sealed under the ELECTION's existing
     * wrapped key). NO audit append — the returned payload is the engine's
     * single chain entry (participation only, never the choice).
     *
     * @return array{0: BallotReceipt, 1: array{referendum_question_id: string, envelope_id: string}}
     */
    public function commitReferendumForEngine(User $voter, ReferendumQuestion $question, string $choice): array
    {
        return DB::transaction(function () use ($voter, $question, $choice): array {
            // Canonicalize (and validate) BEFORE any state is touched.
            $canonical = BallotCrypto::canonicalReferendum((string) $question->id, $choice);

            $election = $question->election()->firstOrFail();

            // Defense in depth — the F-IND-008 handler gates the window
            // constitutionally; the box refuses out-of-window writes too.
            if ($election->status !== Election::STATUS_RANKED_OPEN) {
                throw new ConstitutionalViolation(
                    "Referendum ballots may only be committed while the ranked window is open (election status: {$election->status}).",
                    'Art. II §6'
                );
            }

            // 1. Envelope — the partial unique (question, voter) is the
            //    double-vote authority.
            try {
                $envelope = BallotEnvelope::create([
                    'race_id'                => null,
                    'user_id'                => $voter->id,
                    'kind'                   => Ballot::KIND_REFERENDUM,
                    'referendum_question_id' => $question->id,
                    'committed_at'           => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                throw new DoubleVoteException(Ballot::KIND_REFERENDUM);
            }

            // 2. Per-election data key (the same wrapped key as ranked).
            $dataKey = $this->ensureElectionKey($election);

            // 3. Anonymous ballot row.
            $salt = BallotCrypto::newSaltHex();
            $hash = BallotCrypto::commitmentHash($salt, $canonical);

            Ballot::create([
                'id'                     => (string) Str::uuid(), // random v4 — see write()
                'race_id'                => null,
                'kind'                   => Ballot::KIND_REFERENDUM,
                'referendum_question_id' => $question->id,
                'payload_encrypted'      => BallotCrypto::encryptCanonical($canonical, $dataKey),
                'salt'                   => $salt,
                'ballot_hash'            => $hash,
                'cast_bucket'            => CarbonImmutable::now('UTC')->startOfHour(),
                'counted'                => false,
            ]);

            return [
                new BallotReceipt($hash, $salt),
                ['referendum_question_id' => (string) $question->id, 'envelope_id' => (string) $envelope->id],
            ];
        });
    }

    /**
     * How many ballots this voter has committed — the ONE participation read
     * outside the count pipeline, and it lives here for the same reason the
     * writes do: BallotBox owns the secrecy boundary, so nothing else may name
     * these tables (BallotSecrecyTest greps app/ for `table('ballot_envelopes')`
     * and for the model's write verbs).
     *
     * Why a per-voter count is SAFE, and where the line is. `ballot_envelopes`
     * is the voter-linked, CONTENT-FREE half; `ballots` is the content-bearing,
     * VOTER-FREE half and carries no user_id at all. Counting envelopes for one
     * user therefore proves THAT they voted and can never expose HOW — it reads
     * only the side of the boundary that already knows who they are. This is the
     * rail AchievementCatalog states as PI-2: "electoral participation reads
     * `ballot_envelopes`, NEVER `ballots`."
     *
     * The line: a COUNT for a single voter is fine. Do NOT extend this into
     * anything that pairs a voter with a race-and-time (a per-race envelope list
     * or a committed_at) and then reads `ballots` in the same breath — envelope
     * ordering against hour-bucketed ballots is exactly the linking channel the
     * cast_bucket truncation exists to destroy.
     *
     * Player-facing callers: the civic home and the personal record, both of
     * which used to hard-code 0 behind a stale "// Phase B" comment and so told
     * every voter their record held no ballots.
     */
    public function participationCountFor(User $voter): int
    {
        return BallotEnvelope::query()
            ->where('user_id', (string) $voter->getKey())
            ->count();
    }

    /**
     * WHO has committed a ballot of one kind: the keyset read of the achievement
     * state sweep (ACH-VOT-001 ranked, ACH-VOT-002 referendum). It lives here for
     * the same reason participationCountFor() does: BallotBox owns the secrecy
     * boundary and nothing else names these tables.
     *
     * It reads the voter-linked, CONTENT-FREE half only and returns exactly two
     * columns: the envelope id (the paging key) and the user id. It returns no
     * race, no question and no time, and it never reads `ballots`, so it proves
     * THAT a person voted and cannot show how, where or when. Do not add
     * race_id, committed_at or created_at to this select (see the line drawn in
     * participationCountFor()).
     *
     * @return \Illuminate\Database\Query\Builder  rows of {k_id, holder_id}
     */
    public function participantKeyset(string $kind): \Illuminate\Database\Query\Builder
    {
        if (! in_array($kind, [BallotEnvelope::KIND_RANKED, BallotEnvelope::KIND_REFERENDUM], true)) {
            throw new \InvalidArgumentException('Unknown ballot kind.');
        }

        return BallotEnvelope::query()->toBase()
            ->where('kind', $kind)
            ->select('id as k_id', 'user_id as holder_id');
    }

    /**
     * Decrypt a question's referendum ballots for the tally — same TRUST
     * BOUNDARY as decryptForCount(): legitimate callers are the tabulation
     * pipeline (ReferendumService::tallyForElection) and audit re-runs
     * only. Commitments re-verified on the way out; a payload whose inner
     * question id disagrees with the row aborts the count.
     *
     * @return Generator<int, string> 'yes' | 'no', in ballot_hash order
     */
    public function decryptReferendumForCount(ReferendumQuestion $question): Generator
    {
        $query = Ballot::query()
            ->where('referendum_question_id', $question->id)
            ->where('kind', Ballot::KIND_REFERENDUM)
            ->orderBy('ballot_hash');

        if (! $query->clone()->exists()) {
            return;
        }

        $election = $question->election()->firstOrFail();

        if ($election->ballot_key_wrapped === null) {
            throw new RuntimeException(
                "Question {$question->id} has ballots but election {$election->id} has no wrapped ballot key."
            );
        }

        $dataKey = BallotCrypto::unwrapDataKey($election->ballot_key_wrapped, self::kek());

        foreach ($query->cursor() as $ballot) {
            $canonical = BallotCrypto::decryptToCanonical($ballot->payload_encrypted, $dataKey);

            if (! hash_equals($ballot->ballot_hash, BallotCrypto::commitmentHash($ballot->salt, $canonical))) {
                throw new RuntimeException(
                    "Ballot {$ballot->id} failed commitment re-verification. Tampering or key mismatch; aborting count."
                );
            }

            $decoded = BallotCrypto::decryptReferendum($ballot->payload_encrypted, $dataKey);

            if ($decoded['question_id'] !== strtolower((string) $question->id)) {
                throw new RuntimeException(
                    "Ballot {$ballot->id} payload names a different question. Mis-filed row; aborting count."
                );
            }

            yield $decoded['choice'];
        }
    }

    /**
     * Mark a question's referendum ballots counted (the tally's bookkeeping
     * step — parity with race tabulation). Lives HERE because BallotBox is
     * the single writer of the secrecy tables (BallotSecrecyTest pins it).
     */
    public function markReferendumBallotsCounted(ReferendumQuestion $question): int
    {
        return Ballot::query()
            ->where('referendum_question_id', (string) $question->id)
            ->where('kind', Ballot::KIND_REFERENDUM)
            ->update(['counted' => true]);
    }

    /**
     * Steps 1–3 of the class docblock. Audit is the CALLER's duty — exactly
     * one participation entry per ballot, via one of the two public paths.
     *
     * @return array{0: BallotReceipt, 1: array{race_id: string, envelope_id: string}}
     */
    private function write(User $voter, ElectionRace $race, array $rankings, string $kind): array
    {
        if ($kind !== Ballot::KIND_RANKED) {
            throw new \InvalidArgumentException(
                'write() commits ranked ballots only. Referendum ballots go through commitReferendumForEngine (F-IND-008).'
            );
        }

        // Canonicalize (and validate) BEFORE any state is touched.
        $canonical = BallotCrypto::canonicalRankings($rankings);

        $election = $race->election()->firstOrFail();

        // Mechanism-level defense in depth: the form handler (WI-B4) gates
        // the window constitutionally; the box refuses out-of-window writes
        // even when called directly.
        if ($election->status !== Election::STATUS_RANKED_OPEN) {
            throw new ConstitutionalViolation(
                "Ballots may only be committed while the ranked window is open (election status: {$election->status}).",
                'Art. II §2'
            );
        }

        // 1. Envelope — the DB unique is the double-vote authority.
        try {
            $envelope = BallotEnvelope::create([
                'race_id'      => $race->id,
                'user_id'      => $voter->id,
                'kind'         => $kind,
                'committed_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw new DoubleVoteException($kind);
        }

        // 2. Per-election data key.
        $dataKey = $this->ensureElectionKey($election);

        // 3. Anonymous ballot row.
        $salt = BallotCrypto::newSaltHex();
        $hash = BallotCrypto::commitmentHash($salt, $canonical);

        Ballot::create([
            // EXPLICIT random v4 — Ballot uses HasUuids, whose default
            // client-generated id is ORDERED (time-encoding); a
            // time-ordered PK would leak precise insert time and defeat
            // cast_bucket truncation (design: "random — no sequence").
            'id'                => (string) Str::uuid(),
            'race_id'           => $race->id,
            'kind'              => $kind,
            'payload_encrypted' => BallotCrypto::encryptCanonical($canonical, $dataKey),
            'salt'              => $salt,
            'ballot_hash'       => $hash,
            'cast_bucket'       => CarbonImmutable::now('UTC')->startOfHour(),
            'counted'           => false,
        ]);

        return [
            new BallotReceipt($hash, $salt),
            ['race_id' => $race->id, 'envelope_id' => $envelope->id],
        ];
    }

    /**
     * Decrypt a race's ranked ballots for tabulation — see the TRUST
     * BOUNDARY note in the class docblock. Yields one ordered candidacy-id
     * list per ballot, in ballot_hash order (deterministic and decorrelated
     * from insertion order; BallotSet grouping erases order anyway).
     *
     * Every ballot's commitment is re-verified on the way out
     * (sha256(salt ‖ canonical) must equal the stored ballot_hash) — a
     * mismatch means row tampering or key confusion and aborts the count.
     *
     * @return Generator<int, list<string>>
     */
    public function decryptForCount(ElectionRace $race): Generator
    {
        $query = Ballot::query()
            ->where('race_id', $race->id)
            ->where('kind', Ballot::KIND_RANKED)
            ->orderBy('ballot_hash');

        if (! $query->clone()->exists()) {
            return;
        }

        $election = $race->election()->firstOrFail();

        if ($election->ballot_key_wrapped === null) {
            throw new RuntimeException(
                "Race {$race->id} has ballots but election {$election->id} has no wrapped ballot key. Key was lost or rows were written outside BallotBox."
            );
        }

        $dataKey = BallotCrypto::unwrapDataKey($election->ballot_key_wrapped, self::kek());

        foreach ($query->cursor() as $ballot) {
            $canonical = BallotCrypto::decryptToCanonical($ballot->payload_encrypted, $dataKey);

            if (! hash_equals($ballot->ballot_hash, BallotCrypto::commitmentHash($ballot->salt, $canonical))) {
                throw new RuntimeException(
                    "Ballot {$ballot->id} failed commitment re-verification. Tampering or key mismatch; aborting count."
                );
            }

            yield BallotCrypto::decryptRankings($ballot->payload_encrypted, $dataKey);
        }
    }

    /**
     * Ensure the election has a wrapped data key, returning the RAW key.
     *
     * The elections.ballot_key_wrapped writer (the only one): WI-B3's
     * ranked_open transition calls this once up front; commit() calls it
     * defensively per ballot. Generation runs under a row lock so two
     * concurrent first-ballots can never mint different keys (which would
     * leave earlier ballots undecryptable).
     *
     * Key generation is a state change → audited (no key material in the
     * payload, obviously).
     */
    public function ensureElectionKey(Election $election): string
    {
        $kek = self::kek();

        if ($election->ballot_key_wrapped !== null) {
            return BallotCrypto::unwrapDataKey($election->ballot_key_wrapped, $kek);
        }

        return DB::transaction(function () use ($election, $kek): string {
            $fresh = Election::query()->whereKey($election->id)->lockForUpdate()->firstOrFail();

            if ($fresh->ballot_key_wrapped !== null) {
                $election->ballot_key_wrapped = $fresh->ballot_key_wrapped;

                return BallotCrypto::unwrapDataKey($fresh->ballot_key_wrapped, $kek);
            }

            $dataKey = BallotCrypto::generateDataKey();

            $fresh->forceFill([
                'ballot_key_wrapped' => BallotCrypto::wrapDataKey($dataKey, $kek),
            ])->save();

            $election->ballot_key_wrapped = $fresh->ballot_key_wrapped;

            $this->audit->append(
                module: 'elections',
                event: 'election.ballot_key_generated',
                payload: ['election_id' => $election->id],
                ref: 'WF-CIV-04',
                actorId: null,
                jurisdictionId: $fresh->jurisdiction_id,
            );

            return $dataKey;
        });
    }

    // ── The copy to the mesh (operator ruling 2026-12-19, night; work row W-0996) ────────────────

    /**
     * The ballot proof of a key: opens every ballot of one race or one referendum question under
     * the election key this node holds now, re-verifies each commitment on the way, and returns
     * how many opened. No ballot content leaves this class. A ballot that does not open throws.
     * The re-wrap of an election key (BallotKeyRewrapService) asks for this number when a race
     * has no certified count yet.
     */
    public function openedCount(ElectionRace|ReferendumQuestion $of): int
    {
        $n = 0;
        foreach ($of instanceof ElectionRace ? $this->decryptForCount($of) : $this->decryptReferendumForCount($of) as $ignored) {
            $n++;
        }

        return $n;
    }

    /** The two secrecy tables, as the mesh copy names them. */
    public const MESH_COPY_TABLES = ['ballot_envelopes', 'ballots'];

    /**
     * The rows of one secrecy table by id, for the copy of a community to another node.
     *
     * The copy lives here because BallotBox owns the secrecy boundary. The caller (MeshCopy) sends
     * a ballot row at once under the key of its batch (work row W-1092, MeshCopyBatches), which
     * the receiving node gets only when the batch is full or one hour old. That node opens the
     * copies of a batch together, in the order of their random ids and never in the order of
     * writing. A ballot row stays encrypted under the election key. An envelope row holds no
     * content. The two are never joined here.
     *
     * @param  list<string>  $ids
     * @return list<array<string, mixed>> the rows, ordered by id
     */
    public function meshCopyRows(string $table, array $ids): array
    {
        $ids = array_values(array_filter($ids, fn ($id) => is_string($id) && Str::isUuid($id)));
        if ($ids === []) {
            return [];
        }
        $rows = match ($table) {
            'ballots' => Ballot::query()->whereIn('id', $ids)->orderBy('id')->toBase()->get(),
            'ballot_envelopes' => BallotEnvelope::query()->whereIn('id', $ids)->orderBy('id')->toBase()->get(),
            default => throw new RuntimeException("[$table] is not a ballot table."),
        };

        return $rows->map(fn ($r) => (array) $r)->all();
    }

    /** The next ids of one secrecy table after an id, for the first copy. Ordered by the random id. */
    public function meshCopyIdsAfter(string $table, ?string $after, int $limit): array
    {
        $query = match ($table) {
            'ballots' => Ballot::query(),
            'ballot_envelopes' => BallotEnvelope::query(),
            default => throw new RuntimeException("[$table] is not a ballot table."),
        };

        return $query->when($after !== null, fn ($q) => $q->where('id', '>', $after))->orderBy('id')->limit(max(1, $limit))
            ->toBase()->pluck('id')->map(fn ($i) => (string) $i)->all();
    }

    /**
     * Writes copied rows of one secrecy table on the node that opens the community. A row this
     * node already holds is kept as it is: a ballot is never changed, and the one-ballot-per-voter
     * index of the envelopes stays the authority. Returns how many rows were new.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public function meshCopyRestore(string $table, array $rows): int
    {
        $columns = match ($table) {
            'ballots' => ['id', 'race_id', 'kind', 'referendum_question_id', 'payload_encrypted', 'salt', 'ballot_hash', 'cast_bucket', 'counted'],
            'ballot_envelopes' => ['id', 'race_id', 'user_id', 'kind', 'referendum_question_id', 'committed_at', 'created_at'],
            default => throw new RuntimeException("[$table] is not a ballot table."),
        };
        $new = 0;
        foreach ($rows as $row) {
            $clean = array_intersect_key($row, array_flip($columns));
            if (! Str::isUuid((string) ($clean['id'] ?? ''))) {
                continue;
            }
            if ($table === 'ballots') {
                // The count of this node decides what is counted here.
                $clean['counted'] = false;
                $new += Ballot::insertOrIgnore($clean);
            } else {
                $new += BallotEnvelope::insertOrIgnore($clean);
            }
        }

        return $new;
    }

    /**
     * Work row W-1082: takes back rows of one secrecy table that a handover wrote here from the
     * copy and that was then refused. The caller names only ids from its own undo rows of that
     * handover, so a ballot cast on this node is never named. Returns how many rows left.
     *
     * @param  list<string>  $ids
     */
    public function meshCopyUndo(string $table, array $ids): int
    {
        $ids = array_values(array_filter($ids, fn ($id) => Str::isUuid((string) $id)));
        if ($ids === []) {
            return 0;
        }

        return match ($table) {
            'ballots' => Ballot::query()->whereIn('id', $ids)->where('counted', false)->toBase()->delete(),
            'ballot_envelopes' => BallotEnvelope::query()->whereIn('id', $ids)->toBase()->delete(),
            default => throw new RuntimeException("[$table] is not a ballot table."),
        };
    }

    /** KEK derived from the live app key (see BallotCrypto::kekFromAppKey). */
    private static function kek(): string
    {
        return BallotCrypto::kekFromAppKey((string) config('app.key'));
    }
}
