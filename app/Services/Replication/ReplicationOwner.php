<?php

namespace App\Services\Replication;

use App\Models\User;
use App\Services\Links\JoinLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The owner's side of replication (W-0505): copies of a person's or a household's data on boxes
 * that agreed to hold them.
 *
 * The owner chooses a store and a linked box. The link is the permission: it must be an approved
 * link the person asked for, to another box, that allows storage (JoinLinks::allows). Nothing is
 * copied before that choice.
 *
 * Sending walks the store in bounded parts. A part the holder already has, unchanged, is not sent
 * again, so a stopped run continues with what is missing and a repair sends the bad parts only.
 * Each part is sealed with the key of the copy, which stays on this box. The owner keeps, for
 * each part, the hash of the sealed bytes and a few proof questions with their answers.
 *
 * A round of proofs asks the holder one question for each of the parts checked longest ago. A
 * wrong answer or a missing part marks the part bad. A holder that does not answer is counted
 * and shown, and its parts are left as they are.
 *
 * A revoke stops sending, replaces the key of the copy, and asks the holder to delete. The old
 * key is gone, so parts that a holder did not delete cannot be opened by anyone.
 *
 * A holder that fails is flagged: it did not answer for several rounds, or a part failed its
 * proof again after it was repaired. The upkeep then repairs the copy elsewhere: it starts the
 * copy on another box the owner asked to hold copies, and stops the copy on the failing box.
 *
 * Methods that change something return null when they succeed, or one plain sentence.
 */
class ReplicationOwner
{
    /** How many rows each list on the page holds. */
    private const LIST_LIMIT = 100;

    /** Part rows marked or deleted in one statement. */
    private const ROW_BATCH = 200;

    public function __construct(
        private readonly JoinLinks $links,
        private readonly ReplicationStores $stores,
        private readonly CopySeal $seal,
    ) {}

    /** True when this box holds the tables. A box before its database update has none. */
    public function ready(): bool
    {
        return Schema::hasTable('replication_copies') && Schema::hasTable('replication_parts') && $this->seal->ready() && $this->links->ready();
    }

    // ── Choosing ─────────────────────────────────────────────────────────────────────────────

    /** Starts a copy of one store on one linked box. A copy that was stopped is started again with its new key. */
    public function choose(User $by, string $ownerType, string $ownerId, string $store, string $linkId, string $sealing = 'sealed'): ?string
    {
        if (! $this->ready()) {
            return __('Copies are not ready on this box yet.');
        }
        // Work row W-1093: the owner chooses closed or open. A box before its database update makes closed copies only.
        $sealing = CopyTerms::ready() && in_array($sealing, CopyTerms::MODES, true) ? $sealing : 'sealed';
        if (! in_array($ownerType, ReplicationStores::OWNER_TYPES, true) || ! Str::isUuid($ownerId) || ! $this->owns($by, $ownerType, $ownerId)) {
            return $ownerType === 'household'
                ? __('Only a head of the household chooses where its data is copied.')
                : __('You choose copies of your own data only.');
        }
        if (! in_array($store, $this->stores->available($ownerType), true)) {
            return __('This box does not keep that kind of data.');
        }
        $link = $this->storageLink($by, $linkId);
        if ($link === null) {
            return __('That box has not agreed to hold copies for you. Ask it for storage on the Sharing page first.');
        }

        $where = ['owner_type' => $ownerType, 'owner_id' => $ownerId, 'store' => $store, 'link_id' => (string) $link->id];
        $existing = DB::table('replication_copies')->where($where)->first();
        if ($existing !== null) {
            return $this->startAgain($existing);
        }
        $id = (string) Str::uuid();
        try {
            DB::table('replication_copies')->insert($where + [
                'id' => $id, 'created_by_user_id' => (string) $by->id, 'link_wire_id' => (string) $link->wire_id,
                'holder_server_id' => (string) $link->peer_server_id, 'holder_name' => $link->peer_name,
                'status' => 'active', 'key_version' => 1, 'created_at' => now(), 'updated_at' => now(),
            ] + (CopyTerms::ready() ? ['sealing' => $sealing] : []));
        } catch (\Throwable) {
            // The same choice was made a moment ago. One row stands.
            return null;
        }
        $this->seal->newKey($id);
        if (CopyTerms::ready()) {
            $this->links->writeEvent((string) $link->wire_id, 'copy_sealing', $by, null, ['store' => $store, 'sealing' => $sealing]);
        }

        return null;
    }

    /**
     * Work row W-1093: the owner changes a copy between closed and open. A copy that was open
     * gets a new key when it is closed, because the other box had the old one. Each part is then
     * sealed again and sent again by the next run.
     */
    public function setSealing(User $by, string $copyId, string $sealing): ?string
    {
        $copy = $this->ready() && CopyTerms::ready() ? $this->copy($copyId) : null;
        if ($copy === null || ! $this->mayManage($by, $copy)) {
            return __('This copy was not found.');
        }
        if (! in_array($sealing, CopyTerms::MODES, true)) {
            return __('Choose closed or open.');
        }
        if ((string) $copy->sealing === $sealing) {
            return null;
        }
        $seal = $this->seal;
        DB::transaction(function () use ($copy, $sealing, $seal) {
            $values = ['sealing' => $sealing, 'holder_accepts' => null, 'last_error' => null, 'synced_at' => null, 'updated_at' => now()];
            if ($sealing === 'sealed') {
                $values['key_version'] = (int) $copy->key_version + 1;
                $seal->newKey((string) $copy->id);
            }
            DB::table('replication_copies')->where('id', $copy->id)->update($values);
        });
        $this->links->writeEvent((string) $copy->link_wire_id, 'copy_sealing', $by, null, ['store' => (string) $copy->store, 'sealing' => $sealing]);

        return null;
    }

    /**
     * Work row W-1093: asks the other box whether it keeps this copy the way the owner chose it.
     * Null when it does, or the sentence that says why nothing is sent.
     */
    private function askTerms(object $copy, string $key, int $version): ?string
    {
        $mode = (string) ($copy->sealing ?? 'sealed');
        $message = ['type' => 'terms', 'copy' => (string) $copy->id, 'link' => (string) $copy->link_wire_id, 'sealing' => $mode, 'version' => $version];
        if ($mode === 'open') {
            $public = DB::table('federation_peers')->where('server_id', (string) $copy->holder_server_id)->whereNull('deleted_at')->value('public_key');
            if ($public === null) {
                return __('This box does not know the key of that box, so it cannot make an open copy.');
            }
            $message['key'] = \App\Services\Federation\InstanceIdentityService::sealTo((string) $public, base64_encode($key));
        }
        $answer = $this->transport()->send((string) $copy->holder_server_id, $message);
        if ($answer === null) {
            return __('The other box did not answer.');
        }
        $state = (string) ($answer['state'] ?? '');
        if ($state === 'invalid' && $mode === 'sealed') {
            return null; // a box before this change keeps closed copies as before
        }
        if ($state === 'invalid') {
            return __('The other box cannot keep open copies yet.');
        }
        $accepts = CopyTerms::clean($answer['accepts'] ?? null);
        if ($accepts !== null) {
            DB::table('replication_copies')->where('id', $copy->id)->update(['holder_accepts' => $accepts]);
        }
        if ($state === 'not_accepted') {
            return CopyTerms::whyNotSent($mode, $accepts);
        }

        return $state === 'accepted' ? null : $this->why($answer);
    }

    private function startAgain(object $copy): ?string
    {
        if ($copy->status === 'active') {
            return null;
        }
        if ($copy->owed !== null) {
            return __('The other box has not confirmed that it deleted the old copy. Try again later.');
        }
        if ($this->seal->key((string) $copy->id) === null) {
            $this->seal->newKey((string) $copy->id);
        }
        DB::table('replication_copies')->where('id', $copy->id)->update([
            'status' => 'active', 'revoked_at' => null, 'last_error' => null, 'no_answer' => 0, 'synced_at' => null, 'updated_at' => now(),
        ]);

        return null;
    }

    // ── Sending and repairing ────────────────────────────────────────────────────────────────

    /**
     * Sends the parts of a copy that the holder does not have. A repair is the same call: it
     * sends the parts that are bad or missing and nothing else. The run stops after $maxParts
     * parts or $maxSeconds seconds when either is above zero. Each part is saved as soon as the
     * holder confirms it, so a run that is stopped loses one part of work.
     *
     * @param  callable(array<string, mixed>): void|null  $progress  called after each part sent
     * @return array{sent: int, kept: int, bytes: int, complete: bool, error: ?string, seconds: float}
     */
    public function send(string $copyId, int $maxParts = 0, float $maxSeconds = 0.0, ?callable $progress = null): array
    {
        $started = microtime(true);
        $out = ['sent' => 0, 'kept' => 0, 'bytes' => 0, 'complete' => false, 'error' => null, 'seconds' => 0.0];
        $copy = $this->ready() ? $this->copy($copyId) : null;
        if ($copy === null || $copy->status !== 'active') {
            $out['error'] = __('This copy is not active.');

            return $out;
        }
        if (! $this->links->allows((string) $copy->link_id, 'storage')) {
            return $this->finish($copy, $out, __('The link to that box no longer allows storage.'), $started);
        }
        // Lane copies-restore: a copy brought here with a key file is not sent before it was read
        // back. The parts have the same ids on every box, so the rows of this box would replace
        // the parts the holder keeps for the person.
        if (($copy->origin ?? null) === 'imported' && Schema::hasTable('replication_restores')
            && ! DB::table('replication_restores')->where('copy_id', $copyId)->where('kind', 'restore')->where('status', 'done')->exists()) {
            return $this->finish($copy, $out, __('Read this copy back first. Until then this box sends nothing to it.'), $started);
        }
        $key = $this->seal->key($copyId);
        if ($key === null) {
            return $this->finish($copy, $out, __('This box cannot open the key of this copy.'), $started);
        }

        $version = (int) $copy->key_version;
        $mode = 'sealed';
        $termsReady = CopyTerms::ready();
        if ($termsReady) {
            // A copy the other box does not accept is not sent. The reason is kept on the copy.
            $mode = (string) ($copy->sealing ?? 'sealed');
            $refusal = $this->askTerms($copy, $key, $version);
            if ($refusal !== null) {
                return $this->finish($copy, $out, $refusal, $started);
            }
        }
        $walk = (int) $copy->walk + 1;
        DB::table('replication_copies')->where('id', $copyId)->update(['walk' => $walk, 'updated_at' => now()]);
        $seen = [];
        $stopped = false;
        $error = null;

        foreach ($this->stores->units((string) $copy->owner_type, (string) $copy->owner_id, (string) $copy->store, $this->seal->partBytes(), $this->seal->batchRows()) as $unit) {
            $plainSha = hash('sha256', $unit['plain']);
            $row = DB::table('replication_parts')->where('copy_id', $copyId)->where('unit', $unit['unit'])->where('seq', $unit['seq'])->first();
            if ($row !== null && $row->state === 'held' && (int) $row->key_version === $version && hash_equals((string) $row->plain_sha, $plainSha)) {
                $out['kept']++;
                $seen[] = (string) $row->id;
                if (count($seen) >= self::ROW_BATCH) {
                    $this->markSeen($seen, $walk);
                    $seen = [];
                }

                continue;
            }
            if (($maxParts > 0 && $out['sent'] >= $maxParts) || ($maxSeconds > 0 && microtime(true) - $started >= $maxSeconds)) {
                $stopped = true;
                break;
            }

            $partId = $row !== null ? (string) $row->id : $this->seal->partId($key, $unit['unit'], $unit['seq']);
            $sealed = $this->seal->seal($key, $copyId, $partId, $version, $unit['plain']);
            $cipherSha = hash('sha256', $sealed);
            $answer = $this->transport()->send((string) $copy->holder_server_id, [
                'type' => 'put', 'copy' => $copyId, 'link' => (string) $copy->link_wire_id, 'part' => $partId,
                'sha256' => $cipherSha, 'data' => base64_encode($sealed),
            ] + ($termsReady ? ['sealing' => $mode] : []));
            $held = is_array($answer) && ($answer['state'] ?? null) === 'held';
            $fields = [
                'plain_sha' => $plainSha, 'cipher_sha' => $cipherSha, 'bytes' => strlen($sealed), 'key_version' => $version,
                'state' => $held ? 'held' : 'pending', 'proofs' => $held ? json_encode($this->seal->mintProofs($sealed)) : null,
                'walk' => $walk, 'updated_at' => now(),
            ];
            if ($held) {
                $fields['sent_at'] = now();
                $fields['proved_at'] = now();
            }
            $place = ['copy_id' => $copyId, 'unit' => $unit['unit'], 'seq' => $unit['seq']];
            if ($row !== null) {
                DB::table('replication_parts')->where('id', $partId)->update($fields);
            } else {
                try {
                    DB::table('replication_parts')->insert($fields + $place + ['id' => $partId, 'created_at' => now()]);
                } catch (\Throwable) {
                    // Another run saved this part a moment ago. The id is the same, so one row stands.
                    DB::table('replication_parts')->where($place)->update($fields);
                }
            }
            if (! $held) {
                $error = $this->why($answer);
                $stopped = true;
                break;
            }
            $out['sent']++;
            $out['bytes'] += strlen($sealed);
            if ($progress !== null) {
                $progress(['unit' => $unit['unit'], 'seq' => $unit['seq'], 'sent' => $out['sent'], 'kept' => $out['kept'], 'bytes' => $out['bytes'], 'seconds' => microtime(true) - $started]);
            }
        }
        $this->markSeen($seen, $walk);

        // A full walk saw every part the store has now. Parts it did not see belong to data that is gone.
        if (! $stopped && ! $this->dropUnseen($copy, $walk)) {
            $error = __('The other box did not answer.');
            $stopped = true;
        }
        $out['complete'] = ! $stopped;
        // Lane copies-restore: after a full walk the sealed list of parts goes to the holder, once
        // the person has taken a key file. It lets a new box of the person check every part.
        if ($out['complete']) {
            app(CopyIndex::class)->refresh($copyId);
        }

        return $this->finish($copy, $out, $error, $started);
    }

    /** The same as send(): it sends only the parts that are bad or missing. */
    public function repair(string $copyId, int $maxParts = 0, float $maxSeconds = 0.0, ?callable $progress = null): array
    {
        return $this->send($copyId, $maxParts, $maxSeconds, $progress);
    }

    /** Marks parts as seen by this walk. */
    private function markSeen(array $ids, int $walk): void
    {
        if ($ids !== []) {
            DB::table('replication_parts')->whereIn('id', $ids)->update(['walk' => $walk]);
        }
    }

    /** Asks the holder to delete the parts the walk did not see, then forgets them. False when the holder did not confirm. */
    private function dropUnseen(object $copy, int $walk): bool
    {
        while (true) {
            $ids = DB::table('replication_parts')->where('copy_id', $copy->id)->where('walk', '<', $walk)->orderBy('id')->limit(self::ROW_BATCH)->pluck('id')->map(fn ($v) => (string) $v)->all();
            if ($ids === []) {
                return true;
            }
            $answer = $this->transport()->send((string) $copy->holder_server_id, ['type' => 'drop', 'copy' => (string) $copy->id, 'parts' => $ids]);
            if (! is_array($answer) || ! in_array($answer['state'] ?? null, ['dropped', 'not_found'], true)) {
                return false;
            }
            DB::table('replication_parts')->whereIn('id', $ids)->delete();
        }
    }

    /** Saves the counts of the copy and the result of the run. */
    private function finish(object $copy, array $out, ?string $error, float $started): array
    {
        $out['error'] = $error;
        $out['seconds'] = microtime(true) - $started;
        $also = ['last_error' => $error];
        if ($out['complete']) {
            $also['synced_at'] = now();
        }
        $this->recount((string) $copy->id, $also);

        return $out;
    }

    private function recount(string $copyId, array $also = []): void
    {
        $n = DB::table('replication_parts')->where('copy_id', $copyId)->selectRaw(
            "count(*) as total, sum(case when state = 'held' then 1 else 0 end) as held, sum(case when state = 'bad' then 1 else 0 end) as bad, sum(case when state = 'held' then bytes else 0 end) as bytes"
        )->first();
        DB::table('replication_copies')->where('id', $copyId)->update($also + [
            'parts_total' => (int) ($n->total ?? 0), 'parts_held' => (int) ($n->held ?? 0), 'parts_bad' => (int) ($n->bad ?? 0),
            'bytes_held' => (int) ($n->bytes ?? 0), 'updated_at' => now(),
        ]);
    }

    /** One sentence for an answer that is not "held". */
    private function why(?array $answer): string
    {
        if ($answer === null) {
            return __('The other box did not answer.');
        }

        return match ($answer['state'] ?? '') {
            'refused' => __('The other box refused. It has no approved link that allows storage.'),
            // resource-offers lane (W-0506): a known reason code adds this box's own sentence. Text from the other box is never shown.
            'full' => __('The other box has no room left for this copy.:value', ['value' => match ($answer['reason'] ?? null) {
                'no_offer' => ' '.__('It has no accepted offer of storage for this link.'),
                'no_grant' => ' '.__('Its grant of storage for this link has ended.'),
                'offer_used' => ' '.__('The accepted offer of storage is used up.'),
                'host_full' => ' '.__('Its disk has no spare room.'),
                default => '',
            }]),
            'not_ready' => __('The other box is not ready to hold copies yet.'),
            'not_accepted' => CopyTerms::whyNotSent('', CopyTerms::clean($answer['accepts'] ?? null)),
            default => __('The other box could not store the part.'),
        };
    }

    // ── Proofs ───────────────────────────────────────────────────────────────────────────────

    /**
     * Asks the holder to prove that it holds the parts checked longest ago, one question each.
     * A part with no questions left is read back whole, checked against its hash, and given new
     * questions. A wrong answer or a missing part marks the part bad.
     *
     * @param  callable(array<string, mixed>): void|null  $progress  called after each part
     * @return array{asked: int, good: int, bad: int, error: ?string, seconds: float}
     */
    public function prove(string $copyId, int $limit = 20, ?callable $progress = null): array
    {
        $started = microtime(true);
        $out = ['asked' => 0, 'good' => 0, 'bad' => 0, 'error' => null, 'seconds' => 0.0];
        $copy = $this->ready() ? $this->copy($copyId) : null;
        if ($copy === null || $copy->status !== 'active') {
            $out['error'] = __('This copy is not active.');

            return $out;
        }
        $parts = DB::table('replication_parts')->where('copy_id', $copyId)->where('state', 'held')
            ->orderBy('proved_at')->orderBy('id')->limit(max(1, $limit))->get();
        $silent = false;

        foreach ($parts as $part) {
            $questions = json_decode((string) ($part->proofs ?? ''), true);
            $questions = is_array($questions) ? array_values($questions) : [];
            $good = false;
            if ($questions === []) {
                // No question is left. The part is read back whole and checked against its hash.
                $answer = $this->transport()->send((string) $copy->holder_server_id, ['type' => 'fetch', 'copy' => $copyId, 'part' => (string) $part->id]);
                if (! $this->answered($answer)) {
                    $silent = true;
                    break;
                }
                $data = ($answer['state'] ?? null) === 'part' ? base64_decode((string) ($answer['data'] ?? ''), true) : false;
                $good = is_string($data) && hash_equals((string) $part->cipher_sha, hash('sha256', $data));
                $questions = $good ? $this->seal->mintProofs($data) : [];
            } else {
                $question = array_shift($questions);
                $answer = $this->transport()->send((string) $copy->holder_server_id, [
                    'type' => 'prove', 'copy' => $copyId, 'part' => (string) $part->id,
                    'nonce' => (string) ($question[0] ?? ''), 'offset' => (int) ($question[1] ?? 0), 'length' => (int) ($question[2] ?? 0),
                ]);
                // A question that was sent is never asked again, answered or not.
                DB::table('replication_parts')->where('id', $part->id)->update(['proofs' => json_encode($questions)]);
                if (! $this->answered($answer)) {
                    $silent = true;
                    break;
                }
                $good = ($answer['state'] ?? null) === 'proof' && is_string($answer['hash'] ?? null) && hash_equals((string) ($question[3] ?? ''), $answer['hash']);
            }
            $out['asked']++;
            if ($good) {
                $out['good']++;
                DB::table('replication_parts')->where('id', $part->id)->update(['proofs' => json_encode($questions), 'proved_at' => now(), 'updated_at' => now()]);
            } else {
                $out['bad']++;
                DB::table('replication_parts')->where('id', $part->id)->update(['state' => 'bad', 'failures' => (int) $part->failures + 1, 'proved_at' => now(), 'updated_at' => now()]);
                // Lane sec-hostile-node (W-0658): an answer that is wrong (not a part reported missing) shows on the mesh health page.
                if (($answer['state'] ?? null) !== 'missing') {
                    \App\Services\Mesh\PeerRefusals::record((string) $copy->holder_server_id, 'false_proof', null, __('A copy part failed its proof.'));
                }
            }
            if ($progress !== null) {
                $progress(['asked' => $out['asked'], 'of' => $parts->count(), 'good' => $out['good'], 'bad' => $out['bad'], 'seconds' => microtime(true) - $started]);
            }
        }

        $out['error'] = $silent ? __('The other box did not answer.') : null;
        $out['seconds'] = microtime(true) - $started;
        if ($silent) {
            $this->recount($copyId, ['no_answer' => (int) $copy->no_answer + 1, 'last_error' => $out['error']]);
        } elseif ($out['asked'] > 0) {
            $this->recount($copyId, ['no_answer' => 0, 'proved_at' => now()]);
        } else {
            $this->recount($copyId, ['no_answer' => 0]);
        }

        return $out;
    }

    /** True when the holder gave an answer that speaks about the part. No answer, or a box that is not ready, is not one. */
    private function answered(?array $answer): bool
    {
        return is_array($answer) && in_array($answer['state'] ?? null, ['proof', 'part', 'missing'], true);
    }

    // ── Revoking ─────────────────────────────────────────────────────────────────────────────

    /**
     * Stops a copy. Sending stops at once. The key of the copy is replaced, so the old parts
     * cannot be opened again. The holder is asked to delete, and asked again later when it did
     * not answer. With no person given, the box itself stops the copy (the link has ended).
     */
    public function revoke(?User $by, string $copyId): ?string
    {
        $copy = $this->ready() ? $this->copy($copyId) : null;
        if ($copy === null || ($by !== null && ! $this->mayManage($by, $copy))) {
            return __('This copy was not found.');
        }
        if ($copy->status === 'revoked') {
            return null;
        }
        $seal = $this->seal;
        DB::transaction(function () use ($copy, $seal) {
            DB::table('replication_copies')->where('id', $copy->id)->update([
                'status' => 'revoked', 'owed' => 'revoke', 'revoked_at' => now(), 'key_version' => (int) $copy->key_version + 1,
                'parts_total' => 0, 'parts_held' => 0, 'parts_bad' => 0, 'bytes_held' => 0, 'last_error' => null, 'updated_at' => now(),
            ]);
            $seal->newKey((string) $copy->id);
        });
        // The record of the parts goes in batches, so no single statement grows with the copy.
        do {
            $ids = DB::table('replication_parts')->where('copy_id', $copy->id)->limit(self::ROW_BATCH)->pluck('id')->all();
            if ($ids !== []) {
                DB::table('replication_parts')->whereIn('id', $ids)->delete();
            }
        } while (count($ids) === self::ROW_BATCH);
        $this->tellRevoke((string) $copy->id);

        return null;
    }

    /** Moves a copy to another linked box: starts the new copy, then stops the old one. */
    public function replace(User $by, string $copyId, string $linkId): ?string
    {
        $copy = $this->ready() ? $this->copy($copyId) : null;
        if ($copy === null || ! $this->mayManage($by, $copy)) {
            return __('This copy was not found.');
        }
        if ((string) $copy->link_id === $linkId) {
            return __('Choose a different box.');
        }
        $error = $this->choose($by, (string) $copy->owner_type, (string) $copy->owner_id, (string) $copy->store, $linkId);

        return $error ?? $this->revoke($by, $copyId);
    }

    /**
     * True when the holder of an active copy fails: it did not answer for several rounds in a
     * row, or a part failed its proof again after a repair.
     */
    public function failing(object $copy): bool
    {
        if ($copy->status !== 'active') {
            return false;
        }
        if ((int) $copy->no_answer >= max(1, (int) config('replication.no_answer_rounds', 3))) {
            return true;
        }

        return DB::table('replication_parts')->where('copy_id', $copy->id)
            ->where('failures', '>=', max(2, (int) config('replication.failing_part_failures', 2)))->exists();
    }

    /**
     * Repairs the copy of a failing holder elsewhere: the copy starts on another box that agreed
     * to hold copies for the person who chose it, and the copy on the failing box is stopped (its
     * key is replaced and the box is asked to delete). With no other box the copy stays, flagged.
     */
    public function repairElsewhere(string $copyId): ?string
    {
        $copy = $this->ready() ? $this->copy($copyId) : null;
        if ($copy === null || ! $this->failing($copy)) {
            return __('This copy is not failing.');
        }
        $by = User::query()->find((string) $copy->created_by_user_id);
        if ($by === null || ! $this->mayManage($by, $copy)) {
            return __('Nobody who may move this copy is left.');
        }
        // The boxes this person asked to hold copies, oldest link first, other than the failing one,
        // and not already holding this store for this owner.
        $taken = DB::table('replication_copies')->where('owner_type', $copy->owner_type)->where('owner_id', $copy->owner_id)
            ->where('store', $copy->store)->where('status', 'active')->pluck('holder_server_id')->map(fn ($v) => (string) $v)->all();
        $next = null;
        foreach (DB::table('peer_links')->where('direction', 'outgoing')->where('requester_user_id', (string) $by->id)->where('status', 'active')
            ->whereNotNull('peer_server_id')->orderBy('created_at')->orderBy('id')->limit(self::LIST_LIMIT)->get() as $link) {
            if ((string) $link->peer_server_id !== (string) $copy->holder_server_id && ! in_array((string) $link->peer_server_id, $taken, true)
                && $this->storageLink($by, (string) $link->id) !== null) {
                $next = $link;
                break;
            }
        }
        if ($next === null) {
            $problem = __('The box that holds this copy fails. No other box holds copies for you yet. Ask another box for storage on the Sharing page.');
            DB::table('replication_copies')->where('id', $copy->id)->update(['last_error' => $problem, 'updated_at' => now()]);

            return $problem;
        }
        $error = $this->choose($by, (string) $copy->owner_type, (string) $copy->owner_id, (string) $copy->store, (string) $next->id);
        if ($error !== null) {
            return $error;
        }
        $error = $this->revoke($by, (string) $copy->id);
        DB::table('replication_copies')->where('id', $copy->id)->update([
            'last_error' => mb_substr(__('The box failed. The copy was repaired on :value.', ['value' => $next->peer_name ?: __('another box')]), 0, 300), 'updated_at' => now(),
        ]);

        return $error;
    }

    /** Asks the holder of a stopped copy to delete it. True when the holder confirmed. */
    private function tellRevoke(string $copyId): bool
    {
        $copy = $this->copy($copyId);
        if ($copy === null || $copy->owed !== 'revoke') {
            return true;
        }
        $answer = $this->transport()->send((string) $copy->holder_server_id, ['type' => 'revoke', 'copy' => $copyId]);
        if (is_array($answer) && in_array($answer['state'] ?? null, ['deleted', 'not_found'], true)) {
            DB::table('replication_copies')->where('id', $copyId)->update(['owed' => null, 'updated_at' => now()]);

            return true;
        }
        // The request goes to the back of the line, so the oldest one is tried first on the next run.
        DB::table('replication_copies')->where('id', $copyId)->update(['updated_at' => now()]);

        return false;
    }

    /**
     * The upkeep of the owner's side, run by the scheduler: copies on links that have ended are
     * stopped, copies on a failing box are repaired elsewhere, and delete requests a holder has
     * not confirmed are sent again.
     *
     * @return array{stopped: int, told: int, failing: int, moved: int}
     */
    public function upkeep(int $limit = 200): array
    {
        $out = ['stopped' => 0, 'told' => 0, 'failing' => 0, 'moved' => 0];
        if (! $this->ready()) {
            return $out;
        }
        foreach ($this->activeIds() as $id) {
            $copy = $this->copy($id);
            if ($copy !== null && ! $this->links->allows((string) $copy->link_id, 'storage') && $this->revoke(null, $id) === null) {
                $out['stopped']++;

                continue;
            }
            if ($copy !== null && $this->failing($copy)) {
                $out['failing']++;
                if ($this->repairElsewhere($id) === null) {
                    $out['moved']++;
                }
            }
        }
        $owed = DB::table('replication_copies')->where('owed', 'revoke')->orderBy('updated_at')->limit(max(1, $limit))->pluck('id')->all();
        foreach ($owed as $id) {
            if ($this->tellRevoke((string) $id)) {
                $out['told']++;
            }
        }

        return $out;
    }

    /**
     * The ids of the active copies, read by key in batches.
     *
     * @return \Generator<int, string>
     */
    public function activeIds(): \Generator
    {
        $after = null;
        do {
            $ids = DB::table('replication_copies')->where('status', 'active')
                ->when($after !== null, fn ($q) => $q->where('id', '>', $after))->orderBy('id')->limit(self::ROW_BATCH)->pluck('id')->map(fn ($v) => (string) $v)->all();
            foreach ($ids as $id) {
                $after = $id;
                yield $id;
            }
        } while (count($ids) === self::ROW_BATCH);
    }

    // ── Reading a copy back ──────────────────────────────────────────────────────────────────

    /**
     * Reads a whole copy back from its holder into a folder on this box, opened. Each part is
     * checked against its hash before it is opened. Table data arrives as JSON lines, one file
     * for each table. File data arrives as one file for each stored file.
     *
     * @param  callable(array<string, mixed>): void|null  $progress
     * @return array{parts: int, bytes: int, error: ?string, seconds: float}
     */
    public function retrieve(string $copyId, string $dir, ?callable $progress = null): array
    {
        $started = microtime(true);
        $out = ['parts' => 0, 'bytes' => 0, 'error' => null, 'seconds' => 0.0];
        $copy = $this->ready() ? $this->copy($copyId) : null;
        $key = $copy !== null ? $this->seal->key($copyId) : null;
        if ($copy === null || $copy->status !== 'active' || $key === null) {
            $out['error'] = __('This copy cannot be read on this box.');

            return $out;
        }
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            $out['error'] = __('The folder could not be made.');

            return $out;
        }
        $afterUnit = '';
        $afterSeq = -1;
        do {
            $parts = DB::table('replication_parts')->where('copy_id', $copyId)->where('state', 'held')
                ->where(function ($q) use ($afterUnit, $afterSeq) {
                    $q->where('unit', '>', $afterUnit)->orWhere(fn ($w) => $w->where('unit', $afterUnit)->where('seq', '>', $afterSeq));
                })
                ->orderBy('unit')->orderBy('seq')->limit(self::ROW_BATCH)->get();
            foreach ($parts as $part) {
                $afterUnit = (string) $part->unit;
                $afterSeq = (int) $part->seq;
                $answer = $this->transport()->send((string) $copy->holder_server_id, ['type' => 'fetch', 'copy' => $copyId, 'part' => (string) $part->id]);
                $data = is_array($answer) && ($answer['state'] ?? null) === 'part' ? base64_decode((string) ($answer['data'] ?? ''), true) : false;
                $plain = is_string($data) && hash_equals((string) $part->cipher_sha, hash('sha256', $data))
                    ? $this->seal->open($key, $copyId, (string) $part->id, (int) $part->key_version, $data)
                    : null;
                if ($plain === null) {
                    $out['error'] = __('A part could not be read back. Check the copy and repair it, then try again.');
                    $out['seconds'] = microtime(true) - $started;

                    return $out;
                }
                $name = preg_replace('/[^A-Za-z0-9_.-]/', '_', (string) $part->unit).(str_starts_with((string) $part->unit, 'file:') ? '.bin' : '.jsonl');
                file_put_contents($dir.'/'.$name, $plain, (int) $part->seq === 0 ? 0 : FILE_APPEND);
                $out['parts']++;
                $out['bytes'] += strlen($plain);
                if ($progress !== null) {
                    $progress(['parts' => $out['parts'], 'of' => (int) $copy->parts_held, 'bytes' => $out['bytes'], 'seconds' => microtime(true) - $started]);
                }
            }
        } while ($parts->count() === self::ROW_BATCH);
        $out['seconds'] = microtime(true) - $started;

        return $out;
    }

    // ── What the Copies page shows ───────────────────────────────────────────────────────────

    /** The stores the person can copy, the boxes that agreed to hold copies, and the copies. */
    public function view(User $by): array
    {
        $out = ['ready' => $this->ready(), 'owners' => [], 'boxes' => [], 'copies' => []];
        if (! $out['ready']) {
            return $out;
        }
        $me = (string) $by->id;
        $out['owners'][] = ['type' => 'person', 'id' => $me, 'name' => null, 'stores' => $this->stores->available('person')];
        $households = $this->headed($me);
        $householdStores = $this->stores->available('household');
        foreach ($households as $id => $name) {
            $out['owners'][] = ['type' => 'household', 'id' => (string) $id, 'name' => $name, 'stores' => $householdStores];
        }

        $out['boxes'] = DB::table('peer_links')->where('direction', 'outgoing')->where('requester_user_id', $me)->where('status', 'active')
            ->whereNotNull('peer_server_id')->orderByDesc('created_at')->limit(self::LIST_LIMIT)->get()
            ->filter(fn ($l) => in_array('storage', $this->listOf($l->scopes), true))
            ->map(fn ($l) => ['link_id' => (string) $l->id, 'node' => $l->peer_name, 'kind' => $l->kind, 'target' => $l->target_label])->values()->all();

        $silentAfter = max(1, (int) config('replication.no_answer_rounds', 3));
        $householdIds = array_map('strval', array_keys($households));
        $out['copies'] = DB::table('replication_copies')->where(function ($q) use ($me, $householdIds) {
            $q->where(fn ($w) => $w->where('owner_type', 'person')->where('owner_id', $me));
            if ($householdIds !== []) {
                $q->orWhere(fn ($w) => $w->where('owner_type', 'household')->whereIn('owner_id', $householdIds));
            }
        })->orderBy('status')->orderByDesc('created_at')->limit(self::LIST_LIMIT)->get()->map(fn ($c) => [
            'id' => (string) $c->id, 'owner_type' => $c->owner_type, 'owner_id' => (string) $c->owner_id,
            'owner_name' => $c->owner_type === 'household' ? ($households[(string) $c->owner_id] ?? null) : null,
            'store' => $c->store, 'link_id' => (string) $c->link_id, 'node' => $c->holder_name,
            'health' => $this->health($c, $silentAfter),
            'parts_total' => (int) $c->parts_total, 'parts_held' => (int) $c->parts_held, 'parts_bad' => (int) $c->parts_bad,
            'bytes' => (int) $c->bytes_held, 'synced_at' => $c->synced_at, 'proved_at' => $c->proved_at,
            'problem' => $c->last_error, 'since' => $c->created_at, 'stopped_at' => $c->revoked_at,
            // Work row W-1093: the owner's choice and what the other box said it accepts.
            'sealing' => (string) ($c->sealing ?? 'sealed'), 'holder_accepts' => $c->holder_accepts ?? null,
            'not_accepted' => ($c->holder_accepts ?? null) !== null && ! in_array((string) ($c->sealing ?? 'sealed'), explode(',', (string) $c->holder_accepts), true),
        ])->values()->all();
        $out['sealing_choice'] = CopyTerms::ready();

        return $out;
    }

    /** One word for the state of a copy, as the page shows it. */
    private function health(object $copy, int $silentAfter): string
    {
        if ($copy->status !== 'active') {
            return $copy->owed !== null ? 'stopping' : 'stopped';
        }
        if ($this->failing($copy)) {
            return 'failing';
        }
        if ((int) $copy->parts_bad > 0) {
            return 'bad';
        }
        if ((int) $copy->no_answer >= $silentAfter) {
            return 'silent';
        }

        return $copy->synced_at === null || (int) $copy->parts_held < (int) $copy->parts_total ? 'sending' : 'good';
    }

    // ── Who may do what ──────────────────────────────────────────────────────────────────────

    /** May this person send, check, stop or move this copy? */
    public function mayManage(User $by, object $copy): bool
    {
        return $this->owns($by, (string) $copy->owner_type, (string) $copy->owner_id);
    }

    public function copy(string $copyId): ?object
    {
        return Str::isUuid($copyId) ? DB::table('replication_copies')->where('id', $copyId)->first() : null;
    }

    /** A person owns their own data. A household's data is owned by its heads. */
    private function owns(User $by, string $ownerType, string $ownerId): bool
    {
        $me = (string) $by->id;
        if ($ownerType === 'person') {
            return $ownerId === $me;
        }

        return $ownerType === 'household' && isset($this->headed($me)[$ownerId]);
    }

    /** @return array<string, string> the households this person heads: id => name */
    private function headed(string $userId): array
    {
        if (! Schema::hasTable('household_members') || ! Schema::hasTable('households')) {
            return [];
        }
        $out = [];
        $rows = DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
            ->where('m.user_id', $userId)->where('m.role', 'head')->where('m.status', 'active')->limit(self::LIST_LIMIT)
            ->get(['h.id as household_id', 'h.name as household_name']);
        foreach ($rows as $row) {
            $out[(string) $row->household_id] = (string) $row->household_name;
        }

        return $out;
    }

    /** The approved link this person asked for, to another box, that allows storage. */
    private function storageLink(User $by, string $linkId): ?object
    {
        if (! Str::isUuid($linkId)) {
            return null;
        }
        $link = DB::table('peer_links')->where('id', $linkId)->where('direction', 'outgoing')->where('requester_user_id', (string) $by->id)->first();

        return $link !== null && $link->peer_server_id !== null && $this->links->allows($linkId, 'storage') ? $link : null;
    }

    private function listOf(mixed $value): array
    {
        $list = is_string($value) ? json_decode($value, true) : $value;

        return is_array($list) ? array_values($list) : [];
    }

    private function transport(): ReplicationTransport
    {
        return app()->bound(ReplicationTransport::class) ? app(ReplicationTransport::class) : app(PeerChannelTransport::class);
    }
}
