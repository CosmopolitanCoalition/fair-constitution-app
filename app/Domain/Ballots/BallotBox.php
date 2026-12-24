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
use App\Services\Federation\Copy\MeshCopyBatches;
use App\Support\DemoMode;
use App\Support\StatusWords;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
 *   2. the PUBLIC half of the election key is read (W-0762). It was made
 *      when the ranked window opened (ensureElectionKey). The cast never
 *      makes, unwraps or holds the half that opens a ballot.
 *   3. ballot (content, voter-free): sodium-encrypted canonical
 *      rankings, fresh 32-byte salt, ballot_hash = sha256(salt ‖ canonical),
 *      HOUR-TRUNCATED cast_bucket — deliberately NO other timestamp
 *      anywhere on the row (wall-clock insert time is a linking channel).
 *      It goes CLOSED into the waiting room `ballot_pool`, never straight
 *      into `ballots` (W-0757).
 * Returns the {ballot_hash, salt} receipt — shown once, stored nowhere
 * voter-linked.
 *
 * THE MIXER (W-0757). PostgreSQL keeps the place and the transaction of a
 * row, and envelope and ballot are written in one transaction. So a ballot
 * row written at the cast could be paired with its voter by position. mix()
 * runs apart from every cast. It moves waiting ballots into `ballots` in
 * groups of SMALLEST_CROWD or more, in hash order, with new random ids and
 * one hour for the group, and it always leaves SMALLEST_CROWD ballots
 * behind. The waiting row itself shows no fingerprint, no salt and no
 * length. drain() empties the room when the vote is closed. Every read for a
 * count sees both the mixed and the waiting ballots.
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
                    __('Referendum ballots may only be committed while the ranked window is open (election status: :status).', ['status' => StatusWords::word($election->status)]),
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

            // 2. The public half of the election key (the same pair as ranked).
            $publicKey = self::closingKey($election);

            // 3. The anonymous ballot, closed, into the waiting room.
            $salt = BallotCrypto::newSaltHex();
            $hash = BallotCrypto::commitmentHash($salt, $canonical);

            $this->putInPool('referendum_question_id', (string) $question->id, BallotCrypto::sealCanonical($canonical, $publicKey), $salt, $hash, $publicKey);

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
        foreach ($this->opened('referendum_question_id', (string) $question->id) as [$canonical, $what]) {
            $decoded = BallotCrypto::referendumFrom($canonical);

            if ($decoded['question_id'] !== strtolower((string) $question->id)) {
                throw new RuntimeException(
                    "{$what} payload names a different question. Mis-filed row; aborting count."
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
                __('Ballots may only be committed while the ranked window is open (election status: :status).', ['status' => StatusWords::word($election->status)]),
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

        // 2. The public half of the election key.
        $publicKey = self::closingKey($election);

        // 3. The anonymous ballot, closed, into the waiting room.
        $salt = BallotCrypto::newSaltHex();
        $hash = BallotCrypto::commitmentHash($salt, $canonical);

        $this->putInPool('race_id', (string) $race->id, BallotCrypto::sealCanonical($canonical, $publicKey), $salt, $hash, $publicKey);

        return [
            new BallotReceipt($hash, $salt),
            ['race_id' => $race->id, 'envelope_id' => $envelope->id],
        ];
    }

    /**
     * Decrypt a race's ranked ballots for tabulation — see the TRUST
     * BOUNDARY note in the class docblock. Yields one ordered candidacy-id
     * list per ballot, in the order of opened(): by ballot_hash (deterministic and decorrelated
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
        foreach ($this->opened('race_id', (string) $race->id) as [$canonical]) {
            yield BallotCrypto::rankingsFrom($canonical);
        }
    }

    // ── The waiting room and the mixer (W-0757) ──────────────────────────────────────────────────

    /** The waiting room. This class alone names it. */
    private const POOL = 'ballot_pool';

    /** The most ballots one step of the mixer moves, or one read of the waiting room opens. */
    private const MIX_STEP = 500;

    /** Puts one new ballot, closed, into the waiting room. */
    private function putInPool(string $column, string $of, string $payload, string $salt, string $hash, string $publicKey): void
    {
        DB::table(self::POOL)->insert([
            'id' => (string) Str::uuid(), // random v4: an ordered id would encode the time
            $column => $of,
            'sealed' => BallotCrypto::sealWaiting(['payload' => $payload, 'salt' => $salt, 'hash' => $hash], $publicKey),
            'seek' => BallotCrypto::seekValue($hash, (string) config('app.key')),
            'cast_bucket' => CarbonImmutable::now('UTC')->startOfHour(),
        ]);
    }

    /**
     * Mixes the waiting ballots of every open vote. A race or question is mixed when twice
     * SMALLEST_CROWD ballots wait, so that a group holds at least SMALLEST_CROWD ballots and as many
     * stay behind. There is no timer: a slow vote waits for the close, because a small group would
     * point at its voters. Nothing here runs in the request of a voter.
     *
     * @return array{groups: int, mixed: int, stuck: int}
     */
    public function mix(): array
    {
        $groups = 0;
        $mixed = 0;
        $stuck = 0;
        foreach (['race_id', 'referendum_question_id'] as $column) {
            $ready = DB::table(self::POOL)->whereNotNull($column)->groupBy($column)
                ->havingRaw('count(*) >= ? or count(seek) < count(*)', [2 * self::SMALLEST_CROWD])->pluck($column);
            foreach ($ready as $of) {
                $groups++;
                try {
                    $this->findable($column, (string) $of);
                    // On a demo box the acts of a visitor are taken back row by row, so a ballot stays where it was written.
                    while (! DemoMode::active() && ($n = $this->move($column, (string) $of, self::SMALLEST_CROWD)) > 0) {
                        $mixed += $n;
                    }
                } catch (RuntimeException $e) {
                    // The key of this vote is not on this box yet, or does not open its ballots. The other votes go on.
                    $stuck++;
                    Log::warning('A vote was not mixed: '.$e->getMessage());
                }
            }
        }

        return ['groups' => $groups, 'mixed' => $mixed, 'stuck' => $stuck];
    }

    /**
     * Empties the waiting room of one race or question whose vote is closed. The jobs that publish
     * and count call it first. While the vote is open it moves nothing. Returns how many moved.
     */
    public function drain(ElectionRace|ReferendumQuestion $of): int
    {
        $election = $of->election()->first();
        if ($election === null || $election->status === Election::STATUS_RANKED_OPEN) {
            return 0;
        }
        $moved = 0;
        while (($n = $this->move(self::columnOf($of), (string) $of->getKey(), 0)) > 0) {
            $moved += $n;
        }

        return $moved;
    }

    /** The fingerprints of every ballot of a race or question, mixed and waiting, in their own order. */
    public function hashesForCount(ElectionRace|ReferendumQuestion $of): array
    {
        $hashes = [];
        foreach ($this->waiting(self::columnOf($of), (string) $of->getKey()) as $parts) {
            $hashes[$parts['hash']] = true;
        }
        // The waiting ballots are read first: a ballot that is mixed between the two reads is then seen twice, never missed.
        foreach (Ballot::query()->where(self::columnOf($of), $of->getKey())->toBase()->select('ballot_hash')->cursor() as $row) {
            $hashes[(string) $row->ballot_hash] = true;
        }
        $hashes = array_map(strval(...), array_keys($hashes));
        sort($hashes, SORT_STRING);

        return $hashes;
    }

    /**
     * The public receipt check: is there a ballot with this fingerprint, mixed or waiting? It opens nothing.
     *
     * @return array{cast_bucket: ?CarbonImmutable, counted: bool}|null
     */
    public function receipt(string $hash): ?array
    {
        $waits = DB::table(self::POOL)->where('seek', BallotCrypto::seekValue($hash, (string) config('app.key')))->first(['cast_bucket']);
        if ($waits !== null) {
            return ['cast_bucket' => CarbonImmutable::parse($waits->cast_bucket, 'UTC'), 'counted' => false];
        }
        $ballot = Ballot::query()->where('ballot_hash', $hash)->first(['cast_bucket', 'counted']);

        return $ballot === null ? null
            : ['cast_bucket' => $ballot->cast_bucket !== null ? CarbonImmutable::instance($ballot->cast_bucket) : null, 'counted' => (bool) $ballot->counted];
    }

    private static function columnOf(ElectionRace|ReferendumQuestion $of): string
    {
        return $of instanceof ElectionRace ? 'race_id' : 'referendum_question_id';
    }

    /**
     * One step of the mixer: one transaction that takes waiting ballots by their random ids, writes
     * them into `ballots` in hash order under new ids and one hour, and removes them from the room.
     * $leave is how many stay behind, and also the smallest group. Zero is the closed vote.
     */
    private function move(string $column, string $of, int $leave): int
    {
        return DB::transaction(function () use ($column, $of, $leave): int {
            if (DB::getDriverName() === 'pgsql') {
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['cga.ballots.mix:'.$of]);
            }
            $query = fn () => DB::table(self::POOL)->where($column, $of)
                ->when($leave > 0 && $this->copyRuns(), fn ($q) => $q->whereNotExists(fn ($h) => $h->selectRaw('1')->from('mesh_copy_held')
                    ->where('mesh_copy_held.table_name', self::POOL)
                    ->whereRaw('mesh_copy_held.row_pk = '.(DB::getDriverName() === 'pgsql' ? self::POOL.'.id::text' : self::POOL.'.id'))));
            $take = min(self::MIX_STEP, $query()->count() - $leave);
            if ($take < max(1, $leave)) {
                return 0;
            }
            $rows = $query()->orderBy('id')->limit($take)->get(['id', 'sealed']);
            $key = $this->openingKey($column, $of);
            $new = [];
            foreach ($rows as $row) {
                $parts = BallotCrypto::openWaiting((string) $row->sealed, $key);
                $new[$parts['hash']] = $parts;
            }
            // A ballot that a copy from another box already brought is not new here.
            $known = Ballot::query()->whereIn('ballot_hash', array_map(strval(...), array_keys($new)))->pluck('ballot_hash')->all();
            $new = array_diff_key($new, array_flip($known));
            if ($known !== [] && count($new) < $leave) {
                // Too few new ones for a group. The known ones leave the room, the new ones wait on.
                $gone = $rows->filter(fn ($r) => ! isset($new[BallotCrypto::openWaiting((string) $r->sealed, $key)['hash']]));
                DB::table(self::POOL)->whereIn('id', $gone->pluck('id')->all())->delete();

                return $gone->count();
            }
            ksort($new, SORT_STRING);
            $hour = CarbonImmutable::now('UTC')->startOfHour();
            foreach (array_chunk(array_values($new), 100) as $chunk) {
                Ballot::query()->toBase()->insert(array_map(fn (array $p): array => [
                    'id' => (string) Str::uuid(),
                    'race_id' => $column === 'race_id' ? $of : null,
                    'kind' => $column === 'race_id' ? Ballot::KIND_RANKED : Ballot::KIND_REFERENDUM,
                    'referendum_question_id' => $column === 'race_id' ? null : $of,
                    'payload_encrypted' => $p['payload'],
                    'salt' => $p['salt'],
                    'ballot_hash' => $p['hash'],
                    'cast_bucket' => $hour,
                    'counted' => false,
                ], $chunk));
            }
            DB::table(self::POOL)->whereIn('id', $rows->pluck('id')->all())->delete();

            return $rows->count();
        });
    }

    /**
     * True while this box sends the copy of its communities to another box. A waiting ballot then
     * stays until its copy and the key of its copy batch have gone out (MeshCopyBatches::prune
     * removes its line), so the box that keeps the copy never misses it.
     */
    private function copyRuns(): bool
    {
        return MeshCopyBatches::ready() && DB::table('mesh_copy_peers')->where('active', true)->exists();
    }

    /** Gives the waiting ballots that came from another box their value for the receipt check. One bounded step. */
    private function findable(string $column, string $of): void
    {
        $rows = DB::table(self::POOL)->where($column, $of)->whereNull('seek')->orderBy('id')->limit(self::MIX_STEP)->get(['id', 'sealed']);
        if ($rows->isEmpty()) {
            return;
        }
        $key = $this->openingKey($column, $of);
        foreach ($rows as $row) {
            DB::table(self::POOL)->where('id', $row->id)->update(['seek' => BallotCrypto::seekValue(BallotCrypto::openWaiting((string) $row->sealed, $key)['hash'], (string) config('app.key'))]);
        }
    }

    /**
     * The waiting ballots of one race or question, opened, in bounded reads.
     *
     * @return Generator<int, array{payload: string, salt: string, hash: string}>
     */
    private function waiting(string $column, string $of): Generator
    {
        $after = null;
        $key = null;
        do {
            $rows = DB::table(self::POOL)->where($column, $of)->when($after !== null, fn ($q) => $q->where('id', '>', $after))
                ->orderBy('id')->limit(self::MIX_STEP)->get(['id', 'sealed']);
            if ($rows->isEmpty()) {
                return;
            }
            $key ??= $this->openingKey($column, $of);
            $step = [];
            foreach ($rows as $row) {
                $step[] = BallotCrypto::openWaiting((string) $row->sealed, $key);
            }
            usort($step, fn (array $a, array $b): int => strcmp($a['hash'], $b['hash']));
            yield from $step;
            $after = $rows->last()->id;
        } while ($rows->count() === self::MIX_STEP);
    }

    /**
     * Every ballot of one race or question, opened and checked against its fingerprint: the waiting
     * ones first, then the mixed ones, each part in hash order. A ballot is given once.
     *
     * @return Generator<int, array{0: string, 1: string}> the canonical text and a name for an error
     */
    private function opened(string $column, string $of): Generator
    {
        $key = null;
        $check = function (string $payload, string $salt, string $hash, string $what) use (&$key, $column, $of): string {
            $key ??= $this->openingKey($column, $of);
            $canonical = BallotCrypto::decryptToCanonical($payload, $key);

            if (! hash_equals($hash, BallotCrypto::commitmentHash($salt, $canonical))) {
                throw new RuntimeException(
                    "{$what} failed commitment re-verification. Tampering or key mismatch; aborting count."
                );
            }

            return $canonical;
        };
        $seen = [];
        foreach ($this->waiting($column, $of) as $p) {
            if (! isset($seen[$p['hash']])) {
                $seen[$p['hash']] = true;
                yield [$check($p['payload'], $p['salt'], $p['hash'], 'A waiting ballot'), 'A waiting ballot'];
            }
        }
        foreach (Ballot::query()->where($column, $of)->orderBy('ballot_hash')->cursor() as $ballot) {
            if (! isset($seen[$ballot->ballot_hash])) {
                yield [$check($ballot->payload_encrypted, $ballot->salt, $ballot->ballot_hash, "Ballot {$ballot->id}"), "Ballot {$ballot->id}"];
            }
        }
    }

    /** The key that opens the ballots of one race or question. A missing key stops the count. */
    private function openingKey(string $column, string $of): string
    {
        $unit = $column === 'race_id' ? ElectionRace::query()->findOrFail($of) : ReferendumQuestion::query()->findOrFail($of);
        $election = $unit->election()->firstOrFail();

        if ($election->ballot_key_wrapped === null) {
            throw new RuntimeException(
                ($column === 'race_id' ? 'Race' : 'Question')." {$of} has ballots but election {$election->id} has no wrapped ballot key. Key was lost or rows were written outside BallotBox."
            );
        }

        $key = BallotCrypto::unwrapDataKey($election->ballot_key_wrapped, self::kek());
        if ($election->ballot_public_key !== null && ! hash_equals(BallotCrypto::publicKeyOf($key), (string) $election->ballot_public_key)) {
            throw new RuntimeException("The two halves of the ballot key of election {$election->id} do not match. The public half was changed.");
        }

        return $key;
    }

    /**
     * What a cast closes a ballot with: the public half of the election key, and nothing else. An
     * election with no public half yet takes no ballot. The minute run (openVotes) makes the half.
     */
    private static function closingKey(Election $election): string
    {
        if ($election->ballot_public_key === null) {
            throw new ConstitutionalViolation(__('The ballot box of this election is not ready yet. Try again in one minute.'), 'Art. II §2 · as implemented');
        }

        return (string) $election->ballot_public_key;
    }

    /**
     * Gives an open election its key pair when it has none: an election that was open when this
     * change arrived on the box, or one whose opening step did not finish. The minute run calls it,
     * never a cast. One bounded step. Returns how many elections got their public half.
     */
    public function openVotes(int $limit = 200): int
    {
        $done = 0;
        foreach (Election::query()->where('status', Election::STATUS_RANKED_OPEN)->whereNull('ballot_public_key')->orderBy('id')->limit($limit)->get() as $election) {
            try {
                $this->ensureElectionKey($election);
                $done++;
            } catch (RuntimeException $e) {
                Log::warning("The ballot key of election {$election->id} is not ready: ".$e->getMessage());
            }
        }

        return $done;
    }

    /**
     * Ensure the election has its key pair, and return the PUBLIC half (W-0762).
     *
     * The elections.ballot_key_wrapped writer (the only one besides the re-wrap): the step that
     * opens the ranked window calls this (AdvanceElectionPhaseJob), and openVotes() for an election
     * that missed it. A cast never calls it. Generation runs under a row lock, so two calls at once
     * can never mint two pairs (which would leave earlier ballots undecryptable).
     *
     * Key generation is a state change → audited (no key material in the
     * payload, obviously).
     */
    public function ensureElectionKey(Election $election): string
    {
        if ($election->ballot_key_wrapped !== null && $election->ballot_public_key !== null) {
            return (string) $election->ballot_public_key;
        }

        return DB::transaction(function () use ($election): string {
            $fresh = Election::query()->whereKey($election->id)->lockForUpdate()->firstOrFail();
            $new = $fresh->ballot_key_wrapped === null;

            if ($new || $fresh->ballot_public_key === null) {
                $dataKey = $new ? BallotCrypto::generateDataKey() : BallotCrypto::unwrapDataKey($fresh->ballot_key_wrapped, self::kek());
                $fresh->forceFill([
                    'ballot_key_wrapped' => $new ? BallotCrypto::wrapDataKey($dataKey, self::kek()) : $fresh->ballot_key_wrapped,
                    'ballot_public_key' => BallotCrypto::publicKeyOf($dataKey),
                ])->save();
                sodium_memzero($dataKey);
            }

            $election->ballot_key_wrapped = $fresh->ballot_key_wrapped;
            $election->ballot_public_key = $fresh->ballot_public_key;
            $election->syncOriginalAttributes(['ballot_key_wrapped', 'ballot_public_key']);

            if ($new) {
                $this->audit->append(
                    module: 'elections',
                    event: 'election.ballot_key_generated',
                    payload: ['election_id' => $election->id],
                    ref: 'WF-CIV-04',
                    actorId: null,
                    jurisdictionId: $fresh->jurisdiction_id,
                );
            }

            return (string) $fresh->ballot_public_key;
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

    /** The secrecy tables, as the mesh copy names them. */
    public const MESH_COPY_TABLES = ['ballot_envelopes', self::POOL, 'ballots'];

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
            // The value for the receipt check is made with the application key of this box. The other box makes its own.
            self::POOL => DB::table(self::POOL)->whereIn('id', $ids)->orderBy('id')->get(['id', 'race_id', 'referendum_question_id', 'sealed', 'cast_bucket']),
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
            self::POOL => Ballot::query()->from(self::POOL),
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
            self::POOL => ['id', 'race_id', 'referendum_question_id', 'sealed', 'cast_bucket'],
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
            } elseif ($table === self::POOL) {
                $new += DB::table(self::POOL)->insertOrIgnore($clean);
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
            self::POOL => DB::table(self::POOL)->whereIn('id', $ids)->delete(),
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
