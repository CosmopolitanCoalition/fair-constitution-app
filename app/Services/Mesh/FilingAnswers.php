<?php

namespace App\Services\Mesh;

use App\Models\FederationPeer;
use App\Services\Federation\FederationClient;
use App\Services\Federation\ForwardedWriteRefused;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane node-block-receipts (W-0695) - the side of the node that holds the place.
 *
 * A filing carried here from another node arrives at /api/federation/write (WriteController).
 * When the write is settled, this class records the answer the other node is owed and sends it
 * as a signed message to /api/federation/filing-answer on that node, through FederationClient.
 * The answer is sent right after the request ends, again by the five-minute resend and by Retry
 * on the mesh health page, until the other node takes it. A repeated filing with the same
 * reference (a retry) makes the answer owed again, so the other node hears it once more.
 *
 * Only a filing whose reference is a uuid gets an answer. That is the shape CarriedFilings
 * gives. A write forwarded by older code with a content hash as its key is answered only in the
 * response of the request, as before.
 *
 * The answer names a code and the rule the engine cited, never free text from a person.
 */
class FilingAnswers
{
    public const WIRE_PATH = '/api/federation/filing-answer';

    /** The most owed answers one resend sends. */
    private const BATCH = 100;

    public function __construct(private readonly FederationClient $client) {}

    public static function ready(): bool
    {
        try {
            return Schema::hasTable('filing_answers');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Records the answer for a settled forwarded write. $outcome is what WriteRouterService
     * returned: status executed or rejected, with a citation for a rejection.
     *
     * @param  array<string, mixed>  $envelope
     * @param  array<string, mixed>  $outcome
     */
    public function oweOutcome(FederationPeer $origin, array $envelope, array $outcome): void
    {
        $status = (string) ($outcome['status'] ?? '');
        if ($status === 'executed') {
            $this->owe($origin, $envelope, 'accepted', null, null);
        } elseif ($status === 'rejected') {
            $this->owe($origin, $envelope, 'refused', 'rejected', isset($outcome['citation']) ? (string) $outcome['citation'] : null);
        }
    }

    /**
     * Records the answer for a forwarded write this node refused before it reached the engine.
     * A write that is still being filed (409) and a message that names another origin get none.
     *
     * @param  array<string, mixed>  $envelope
     */
    public function oweRefusal(FederationPeer $origin, array $envelope, ForwardedWriteRefused $refusal): void
    {
        if ($refusal->status === 409 || $refusal->reason === 'origin_is_not_the_sender') {
            return;
        }
        $code = match (true) {
            $refusal->status === 421 => 'misdirected',
            $refusal->status === 403 => 'actor_not_confirmed',
            default => 'malformed',
        };
        $this->owe($origin, $envelope, 'refused', $code, null);
    }

    /**
     * Sends every owed answer, or the owed answers of one node. Returns how many the other nodes
     * took. A node that does not take one in this run is not tried again in this run.
     */
    public function deliverOwed(?string $serverId = null, int $limit = self::BATCH): int
    {
        if (! self::ready()) {
            return 0;
        }
        $rows = DB::table('filing_answers')->where('owed', true)
            ->when($serverId !== null, fn ($q) => $q->where('origin_server_id', $serverId))
            ->orderBy('updated_at')->limit(max(1, min($limit, self::BATCH)))->get(['id', 'origin_server_id']);
        $sent = 0;
        $down = [];
        foreach ($rows as $r) {
            if (isset($down[(string) $r->origin_server_id])) {
                continue;
            }
            if ($this->deliver((string) $r->id)) {
                $sent++;
            } else {
                $down[(string) $r->origin_server_id] = true;
            }
        }

        return $sent;
    }

    /**
     * Sends one owed answer. True when the other node took it, or answered that it will never
     * take it (an unknown reference or a different answer already recorded): the answer is then
     * no longer owed. False when the node was not reached or is blocked: the answer stays owed.
     */
    public function deliver(string $id): bool
    {
        $row = DB::table('filing_answers')->where('id', $id)->where('owed', true)->first();
        if ($row === null) {
            return false;
        }
        $peer = FederationPeer::query()->where('server_id', (string) $row->origin_server_id)->first();
        if ($peer === null || ! $peer->isTrusted() || trim((string) $peer->url) === '') {
            return false;
        }
        DB::table('filing_answers')->where('id', $id)->update(['tries' => (int) $row->tries + 1, 'updated_at' => now()]);
        try {
            $response = $this->client->post((string) $peer->url, self::WIRE_PATH, [
                'reference' => (string) $row->reference, 'state' => (string) $row->state,
                'reason_code' => $row->reason_code, 'citation' => $row->citation,
            ]);
        } catch (\Throwable) {
            // A blocked node, or one that cannot be reached. The answer stays owed.
            return false;
        }
        $status = $response->status();
        // A 404, 409 or 422 ends the answer only when it is the answer of the filing-answer route
        // (its "state" word). A plain 404 from a node without this route, or with federation off,
        // keeps the answer owed, so it goes out once that node is updated.
        $state = $response->json('state');
        $final = [404 => 'unknown', 409 => 'conflict', 422 => 'invalid'];
        if ($status === 200 || (isset($final[$status]) && $state === $final[$status])) {
            DB::table('filing_answers')->where('id', $id)->update(['owed' => false, 'sent_at' => now(), 'updated_at' => now()]);

            return true;
        }

        return false;
    }

    /** Writes the answer once for each origin and reference, and makes it owed again on a repeat. */
    private function owe(FederationPeer $origin, array $envelope, string $state, ?string $code, ?string $citation): void
    {
        if (! self::ready()) {
            return;
        }
        $reference = is_string($envelope['idempotency_key'] ?? null) ? (string) $envelope['idempotency_key'] : '';
        if (! Str::isUuid($reference)) {
            return;
        }
        $server = (string) $origin->server_id;
        $citation = $citation !== null ? mb_substr(trim(strip_tags($citation)), 0, 300) : null;
        try {
            $existing = DB::table('filing_answers')->where('origin_server_id', $server)->where('reference', $reference)->first(['id', 'state']);
            if ($existing !== null) {
                // The first settled answer stands. A repeat only asks for it to be sent again.
                DB::table('filing_answers')->where('id', $existing->id)->update(['owed' => true, 'updated_at' => now()]);
                $id = (string) $existing->id;
            } else {
                $id = (string) Str::uuid();
                DB::table('filing_answers')->insert([
                    'id' => $id, 'origin_server_id' => $server, 'reference' => $reference, 'state' => $state,
                    'reason_code' => $code, 'citation' => $citation, 'owed' => true, 'tries' => 0,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        } catch (\Throwable $e) {
            // The write itself already stands. A missing answer is sent when the other node asks again.
            report($e);

            return;
        }
        // The answer goes out after this request has answered, so the other node is never called
        // while it waits for this response.
        app()->terminating(function () use ($id) {
            try {
                $this->deliver($id);
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }
}
