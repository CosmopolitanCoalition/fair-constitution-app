<?php

namespace App\Services\Mesh;

use App\Support\ReaderLanguage;
use App\Domain\Forms\FormRegistry;
use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Federation\AuthorityResolver;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Notifier\Notifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane node-block-receipts (W-0695) - a receipt for a filing carried to another node.
 *
 * A person files a form for a place that another node holds (jurisdictions.authoritative_server_id).
 * This node keeps a carried_filings row and sends the filing to that node's /api/federation/write,
 * signed by FederationClient. The message has the same shape WriteRouterService::forward sends:
 * form, payload, the person's signed actor block, this node as the origin, and the reference as
 * the idempotency key. The other node records the key with the outcome, so the same reference
 * sent again never files twice: it returns the outcome it recorded.
 *
 * The state of the receipt:
 *
 *   waiting   sent, or being sent. The page shows "Filed, carried to <node>" with the reference
 *             once the other node took the message, and the time it waits since. After
 *             cga.carried_filing_wait_minutes with no answer it shows "no answer yet" and a retry.
 *   accepted  the other node answered in a signed message that it filed it.
 *   refused   the other node answered in a signed message that it refused it. The person gets a
 *             notice in the inbox of their workspace and through the notifier, with the reason
 *             in plain words.
 *
 * Only a signed answer message changes the state (FilingAnswerController, receiveAnswer). The
 * answer must come from the node the filing was carried to and name a reference this node gave.
 * A repeated answer changes nothing. A late answer is taken while the receipt waits, also after
 * "no answer yet". An answer that differs from one already taken is refused. Each refusal is kept
 * in peer_refusals and shows on the mesh health page.
 */
class CarriedFilings
{
    public const STATES = ['waiting', 'accepted', 'refused'];

    /** The codes the other node sends, in plain words for the person. */
    public const REASONS = [
        'rejected' => 'The rules of that place did not allow this filing.',
        'misdirected' => 'That node no longer holds this place.',
        'actor_not_confirmed' => 'That node could not confirm that you made this filing.',
        'malformed' => 'That node could not read the filing.',
    ];

    private const OTHER_REASON = 'That node refused this filing.';

    /** The most receipts the page lists. */
    private const LIST_LIMIT = 50;

    /** The most bytes of a filing this node carries. */
    private const MAX_ENVELOPE_BYTES = 65536;

    public function __construct(private readonly FederationClient $client) {}

    public static function ready(): bool
    {
        try {
            return Schema::hasTable('carried_filings');
        } catch (\Throwable) {
            return false;
        }
    }

    /** Minutes without an answer before the page says "no answer yet" and offers a retry. */
    public static function waitMinutes(): int
    {
        return max(1, (int) config('cga.carried_filing_wait_minutes', 30));
    }

    /**
     * Carries a person's filing to the node that holds the place. Returns ['filing' => receipt],
     * or ['error' => why nothing was carried].
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>|null  $actor  the actor block the person's device signed
     * @return array{filing?: array<string, mixed>, error?: string}
     */
    public function carry(User $by, string $formId, array $payload, ?array $actor): array
    {
        if (! self::ready()) {
            return ['error' => __('This node is not ready to carry filings yet.')];
        }
        if (! FormRegistry::exists($formId)) {
            return ['error' => __('This form is not known.')];
        }
        $jid = is_string($payload['jurisdiction_id'] ?? null) && Str::isUuid($payload['jurisdiction_id']) ? (string) $payload['jurisdiction_id'] : null;
        if ($jid === null) {
            return ['error' => __('Choose the place this filing is for.')];
        }
        $serverId = app(AuthorityResolver::class)->authoritativeServerIdFor($jid);
        if ($serverId === null) {
            return ['error' => __('This place is kept on this node. File it on the page of the place.')];
        }
        if (PeerBlocks::blocks($serverId)) {
            return ['error' => __('The node that holds this place is blocked here. Nothing can be carried to it.')];
        }
        $peer = FederationPeer::query()->where('server_id', $serverId)->first();
        if ($peer === null || ! $peer->isTrusted() || trim((string) $peer->url) === '') {
            return ['error' => __('The node that holds this place is not linked with this node.')];
        }
        // A person's filing carries the actor block their device signed. Without it the other node
        // would file it as the system, so it is not carried.
        if (! is_array($actor) || ! is_array($actor['attestation'] ?? null)) {
            return ['error' => __('Your device must sign this filing before it can be carried.')];
        }
        // The signed block must name the person who sends it. Another person's block is never
        // carried under this person's receipt.
        if (strtolower((string) ($actor['attestation']['subject_user_id'] ?? '')) !== strtolower((string) $by->id)) {
            return ['error' => __('This filing is signed for another person. It was not carried.')];
        }
        $reference = (string) Str::uuid();
        $envelope = [
            'form_id' => FormRegistry::canonical($formId),
            'payload' => $payload,
            'actor' => $actor,
            'origin_server_id' => app(InstanceIdentityService::class)->serverId(),
            'idempotency_key' => $reference,
        ];
        $json = json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (! is_string($json) || strlen($json) > self::MAX_ENVELOPE_BYTES) {
            return ['error' => __('This filing is too large to carry.')];
        }
        $id = (string) Str::uuid();
        DB::table('carried_filings')->insert([
            'id' => $id, 'reference' => $reference, 'user_id' => (string) $by->id, 'form_id' => $envelope['form_id'],
            'jurisdiction_id' => $jid, 'place_name' => $this->placeName($jid), 'peer_server_id' => $serverId,
            'peer_name' => mb_substr((string) ($peer->name ?: $peer->url ?: $serverId), 0, 160),
            'envelope' => $json, 'state' => 'waiting', 'tries' => 0, 'answers' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->send($id);

        return ['filing' => $this->shape(DB::table('carried_filings')->where('id', $id)->first())];
    }

    /**
     * The person asks again for a filing that has no answer. The same message is sent with the
     * same reference, so the other node never files it twice. Returns null, or why nothing was sent.
     */
    public function retry(User $by, string $id): ?string
    {
        $row = self::ready() && Str::isUuid($id) ? DB::table('carried_filings')->where('id', $id)->where('user_id', (string) $by->id)->first() : null;
        if ($row === null) {
            return __('This filing was not found.');
        }
        if ($row->state !== 'waiting') {
            return __('This filing already has its answer.');
        }
        if (! $this->mayRetry($row)) {
            return __('This filing waits for its answer. You can ask again when it shows "no answer yet".');
        }
        if (PeerBlocks::blocks((string) $row->peer_server_id)) {
            return __('The node that holds this place is blocked here. Nothing can be carried to it.');
        }
        $this->send((string) $row->id);

        return null;
    }

    /**
     * A signed answer from another node. Returns the HTTP status and the body of the reply.
     *
     * @param  array<string, mixed>  $body
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function receiveAnswer(FederationPeer $peer, array $body): array
    {
        $reference = is_string($body['reference'] ?? null) ? $body['reference'] : '';
        $state = is_string($body['state'] ?? null) ? $body['state'] : '';
        if (! Str::isUuid($reference) || ! in_array($state, ['accepted', 'refused'], true)) {
            return [422, ['state' => 'invalid']];
        }
        $code = is_string($body['reason_code'] ?? null) && preg_match('/^[a-z_]{1,64}$/', $body['reason_code']) ? $body['reason_code'] : null;
        $citation = is_string($body['citation'] ?? null) ? mb_substr(trim(strip_tags($body['citation'])), 0, 300) : null;
        $server = (string) $peer->server_id;

        $row = self::ready() ? DB::table('carried_filings')->where('reference', $reference)->first() : null;
        // An unknown reference, and a reference carried to another node, get the same answer, so
        // a node learns nothing about filings that are not its own.
        if ($row === null || strtolower((string) $row->peer_server_id) !== strtolower($server)) {
            PeerRefusals::record($server, 'refused_entry', ltrim(FilingAnswers::WIRE_PATH, '/'), 'answer for an unknown filing reference');

            return [404, ['state' => 'unknown']];
        }
        if ($row->state !== 'waiting') {
            DB::table('carried_filings')->where('id', $row->id)->update(['answers' => (int) $row->answers + 1, 'updated_at' => now()]);

            return $row->state === $state ? [200, ['state' => 'already']] : [409, ['state' => 'conflict']];
        }
        // The state check is part of the update, so two answers at the same moment make one change.
        $changed = DB::table('carried_filings')->where('id', $row->id)->where('state', 'waiting')->update([
            'state' => $state, 'reason_code' => $state === 'refused' ? ($code ?? 'other') : null,
            'citation' => $state === 'refused' ? $citation : null, 'answered_at' => now(),
            'carried_at' => $row->carried_at ?? now(), 'answers' => (int) $row->answers + 1, 'updated_at' => now(),
        ]);
        if ($changed !== 1) {
            return [200, ['state' => 'already']];
        }
        if ($state === 'refused') {
            $this->tellRefused(DB::table('carried_filings')->where('id', $row->id)->first());
        }

        return [200, ['state' => 'recorded']];
    }

    /**
     * The person's receipts, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function listFor(User $by): array
    {
        if (! self::ready()) {
            return [];
        }

        return DB::table('carried_filings')->where('user_id', (string) $by->id)->orderByDesc('created_at')
            ->limit(self::LIST_LIMIT)->get()->map(fn ($r) => $this->shape($r))->all();
    }

    /** The plain words for a refusal code. */
    public static function reasonText(?string $code): string
    {
        return isset(self::REASONS[(string) $code]) ? __(self::REASONS[(string) $code]) : __(self::OTHER_REASON);
    }

    /**
     * Sends the stored message of one receipt. The other node took it when it answered with a
     * status that it gives to a message it read: filed (200), refused (403, 421, 422) or being
     * filed (409). Its signed answer then follows. Any other result leaves the receipt not
     * carried yet, with the reason in a few words.
     */
    private function send(string $id): void
    {
        $row = DB::table('carried_filings')->where('id', $id)->first();
        if ($row === null) {
            return;
        }
        $error = null;
        $carried = false;
        $peer = FederationPeer::query()->where('server_id', (string) $row->peer_server_id)->first();
        if ($peer === null || ! $peer->isTrusted() || trim((string) $peer->url) === '') {
            $error = 'not_linked';
        } else {
            try {
                $response = $this->client->post((string) $peer->url, '/api/federation/write', (array) json_decode((string) $row->envelope, true));
                $carried = in_array($response->status(), [200, 403, 409, 421, 422], true);
                $error = $carried ? null : 'answer_'.$response->status();
            } catch (PeerBlocked) {
                $error = 'blocked';
            } catch (\Throwable) {
                $error = 'unreachable';
            }
        }
        DB::table('carried_filings')->where('id', $id)->update([
            'tries' => (int) $row->tries + 1, 'last_try_at' => now(), 'last_error' => $error,
            'carried_at' => $row->carried_at ?? ($carried ? now() : null), 'updated_at' => now(),
        ]);
    }

    /** True when the person may ask again: never carried, or no answer within the wait. */
    private function mayRetry(object $row): bool
    {
        if ($row->state !== 'waiting') {
            return false;
        }
        if ($row->carried_at === null) {
            return true;
        }
        $last = $row->last_try_at ?? $row->created_at;

        return $last === null || Carbon::parse($last)->lt(now()->subMinutes(self::waitMinutes()));
    }

    /** One receipt as the page shows it. */
    private function shape(object $r): array
    {
        $shown = match (true) {
            $r->state === 'accepted' => 'accepted',
            $r->state === 'refused' => 'refused',
            $r->carried_at === null => 'not_carried',
            $this->mayRetry($r) => 'no_answer',
            default => 'waiting',
        };

        return [
            'id' => (string) $r->id, 'reference' => (string) $r->reference, 'form_id' => (string) $r->form_id,
            'place' => $r->place_name, 'node' => (string) ($r->peer_name ?: $r->peer_server_id),
            'state' => (string) $r->state, 'shown' => $shown,
            'reason' => $r->state === 'refused' ? self::reasonText($r->reason_code) : null,
            'citation' => $r->state === 'refused' ? $r->citation : null,
            'last_error' => $r->last_error,
            'filed_at' => WaitingDeliveries::iso($r->created_at), 'carried_at' => WaitingDeliveries::iso($r->carried_at),
            'last_try_at' => WaitingDeliveries::iso($r->last_try_at), 'answered_at' => WaitingDeliveries::iso($r->answered_at),
            'can_retry' => in_array($shown, ['not_carried', 'no_answer'], true),
        ];
    }

    /** The notice to the person: a message in the inbox of their workspace, and a notifier signal. */
    private function tellRefused(object $row): void
    {
        // Lane reader-language: the answer of the other node comes in outside a request of the person.
        // The notice is written in the language of the person who filed.
        ReaderLanguage::as((string) $row->user_id, fn () => $this->tellRefusedIn($row));
    }

    private function tellRefusedIn(object $row): void
    {
        $node = (string) ($row->peer_name ?: $row->peer_server_id);
        $place = (string) ($row->place_name ?: __('the place'));
        $reason = self::reasonText($row->reason_code);
        $subject = mb_substr(__('Your filing was refused by :node', ['node' => $node]), 0, 400);
        $text = __('Your filing :form_id for :place was carried to :node. That node refused it. The reason: :reason:value Your reference: :reference.', ['form_id' => $row->form_id, 'place' => $place, 'node' => $node, 'reason' => $reason, 'value' => ($row->citation ? ' '.__('The rule it named: :citation.', ['citation' => $row->citation]) : ''), 'reference' => $row->reference]);
        if (Schema::hasTable('mail_messages')) {
            try {
                // The reference makes the notice one message, even when the answer comes twice.
                DB::table('mail_messages')->insertOrIgnore([
                    'id' => (string) Str::uuid(), 'user_id' => (string) $row->user_id, 'account' => 'node',
                    'external_id' => 'carried-filing:'.$row->reference, 'from_name' => __('This node'), 'from_email' => null,
                    'subject' => $subject, 'preview' => mb_substr($text, 0, 200), 'body' => $text,
                    'received_at' => now(), 'is_read' => false, 'is_flagged' => false, 'created_at' => now(), 'updated_at' => now(),
                ]);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        try {
            app(Notifier::class)->toPerson((string) $row->user_id, 'filings', 2, $subject, $reason, 'carried-filing:'.$row->reference);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function placeName(string $jurisdictionId): ?string
    {
        try {
            $name = DB::table('jurisdictions')->where('id', $jurisdictionId)->value('name');

            return $name !== null ? mb_substr((string) $name, 0, 200) : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
