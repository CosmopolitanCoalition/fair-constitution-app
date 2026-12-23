<?php

namespace App\Jobs;

use App\Domain\Ballots\BallotBox;
use App\Models\ElectionRace;
use App\Models\ReferendumQuestion;
use App\Services\AuditService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * WF-CIV-04 step 3 — voter self-audit publication (design §B.5.4/§B.5.5).
 *
 * At `voting_closed`, per race:
 *
 *  1. CLUSTER the ballots heap on the ballot_hash unique index — the
 *     second guard for the physical insertion-order channel. The first is
 *     the mixer (W-0757, BallotBox::mix): during the vote no ballot row is
 *     written at the cast. After CLUSTER, heap order is hash order. Single-table
 *     CLUSTER is transaction-safe and takes a brief ACCESS EXCLUSIVE lock
 *     (fine post-close: the window is shut, nothing writes ballots).
 *  2. Append the SORTED hash list + its root hash to the audit chain
 *     (module 'elections', event 'ballot_hashes.published') — this entry
 *     is what makes receipts verifiable: a voter checks their receipt's
 *     ballot_hash for inclusion; the tamper-evident chain pins the list.
 *
 * Publishing hashes here does NOT breach the commit-time audit discipline
 * (§B.5.6 — never hash at commit): the list is published once, sorted,
 * after the window closes, so no chain adjacency links any hash to any
 * envelope entry.
 *
 * Root hash = sha256 of the ascending-sorted hashes concatenated — a
 * compact integrity anchor, not a Merkle tree (at Phase B scale the full
 * list IS the inclusion proof; the read endpoint serves it verbatim).
 *
 * W-0761: a referendum ballot has no race. Each referendum question gets its own
 * publication (publishQuestion), the same event with `referendum_question_id`
 * in place of `race_id`, written by the tally just before it counts the question.
 * checkReceipt() checks a receipt against one published entry alone: the hash
 * is in the list and the list gives the published root.
 *
 * Idempotent per race (one publication entry, ever) — re-dispatch and
 * retry-after-CLUSTER both converge. Queued on `long-running` alongside
 * TabulateElectionJob (Earth-scale races publish six-figure lists).
 */
class PublishBallotHashesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const EVENT = 'ballot_hashes.published';

    public int $tries = 1;

    public function __construct(
        public readonly string $raceId,
    ) {
        $this->onQueue('long-running');
    }

    public function handle(AuditService $audit): void
    {
        $race = ElectionRace::query()->findOrFail($this->raceId);

        // Idempotency: exactly one publication per race, ever.
        $published = DB::table('audit_log')
            ->where('module', 'elections')
            ->where('event', self::EVENT)
            ->where('payload->race_id', $race->id)
            ->exists();

        if ($published) {
            return;
        }

        // 0. W-0757: the ballots that still wait go into the ballot table, in hash order.
        $box = app(BallotBox::class);
        $box->drain($race);

        // 1. Physical re-order mitigation (whole table — hash order carries
        //    no race grouping information either).
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('CLUSTER ballots USING ballots_ballot_hash_unique');
        }

        // 2. Sorted list + root → chain.
        $hashes = $box->hashesForCount($race);

        $audit->append(
            module: 'elections',
            event: self::EVENT,
            payload: [
                'election_id'   => $race->election_id,
                'race_id'       => $race->id,
                'ballot_count'  => count($hashes),
                'root_hash'     => self::rootHash($hashes),
                'ballot_hashes' => $hashes,
            ],
            ref: 'WF-CIV-04',
            actorId: null,
            jurisdictionId: $race->jurisdiction_id,
        );
    }

    /**
     * W-0761: publishes the sorted hash list and root of one referendum question.
     * Called by ReferendumService::tallyForElection before the question is counted.
     * Idempotent per question (one publication entry, ever).
     */
    public static function publishQuestion(ReferendumQuestion $question, AuditService $audit): void
    {
        $published = DB::table('audit_log')
            ->where('module', 'elections')
            ->where('event', self::EVENT)
            ->where('payload->referendum_question_id', (string) $question->id)
            ->exists();

        if ($published) {
            return;
        }

        $box = app(BallotBox::class);
        $box->drain($question);

        // The same physical re-order as a race. PostgreSQL only: the statement exists nowhere else.
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('CLUSTER ballots USING ballots_ballot_hash_unique');
        }

        $hashes = $box->hashesForCount($question);

        $audit->append(
            module: 'elections',
            event: self::EVENT,
            payload: [
                'election_id'            => $question->election_id,
                'referendum_question_id' => (string) $question->id,
                'ballot_count'           => count($hashes),
                'root_hash'              => self::rootHash($hashes),
                'ballot_hashes'          => $hashes,
            ],
            ref: 'WF-CIV-04',
            actorId: null,
            jurisdictionId: $question->jurisdiction_id !== null ? (string) $question->jurisdiction_id : null,
        );
    }

    /**
     * W-0761: does this receipt hash stand in this published entry? Reads the
     * public payload alone: the hash is in the list, and the list gives the
     * root the entry states (a changed list fails).
     *
     * @param  array<string, mixed>  $payload  the payload of one ballot_hashes.published entry
     */
    public static function checkReceipt(string $ballotHash, array $payload): bool
    {
        $hashes = $payload['ballot_hashes'] ?? null;
        $root = $payload['root_hash'] ?? null;
        if (! is_array($hashes) || ! is_string($root)) {
            return false;
        }

        return in_array($ballotHash, $hashes, true) && hash_equals($root, self::rootHash($hashes));
    }

    /**
     * Canonical root over a hash list: sha256 of the ascending-sorted
     * concatenation. Pure — pinned by BallotSecrecyTest.
     *
     * @param  list<string>  $hashes
     */
    public static function rootHash(array $hashes): string
    {
        sort($hashes, SORT_STRING);

        return hash('sha256', implode('', $hashes));
    }
}
