<?php

namespace App\Services\Economy\Mesh;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Consent\ConsentLedger;
use App\Services\Economy\LedgerService;
use App\Services\Federation\FederationClient;
use App\Services\Links\JoinLinks;
use App\Services\Notifications\AppNotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane shared-economy (W-0704) - a payment from a wallet on this node to an account on a linked
 * node, as ONE ledger entry that both nodes hold with the same id, amount, time and addresses.
 *
 * Statecraft takes no money. This is the in-world ledger of the community tools.
 *
 * The paying node (A):
 *   1. moves the amount from the wallet into the hold account for the other node (mesh_holds),
 *      in one balanced posting through LedgerService. The wallet balance drops at once, so a
 *      held amount cannot be spent twice;
 *   2. sends one signed transfer message over the peer channel (FederationClient);
 *   3. on "settled" moves the amount from the hold account to the settlement account with that
 *      node (mesh_peers); on a refusal it moves the amount back to the wallet in a posting linked
 *      to the same entry id, and tells the payer. With no answer the amount stays held, and
 *      `economy:linked-resend` sends the message again.
 *
 * The receiving node (B), on a message signed by a linked node:
 *   - an entry id it already holds gets the answer it gave before, and nothing is posted again;
 *   - a new entry needs an active link that allows "economy" and a live grant of this node to the
 *     sender for "economy" (ConsentLedger). Then the account rules of this node: the address is
 *     known and open, the currency is the same (the same id, or the same issuer and code when
 *     the ids of the two nodes differ), this node holds the account, and the amount is
 *     within the limit of this node;
 *   - an accepted entry posts one balanced posting: the settlement account with the sender
 *     (mesh_peers) to the account named. A refused entry is kept with its reason, so the same
 *     message gets the same answer.
 *
 * PRIVACY. Every row, message and record here names accounts by their address only. The person
 * who owns an account is read from economic_account_bindings on the node that holds it, and only
 * to tell that person something. No person id, name or e-mail is written to these tables, sent in
 * a message, or put in an audit payload. Audit entries carry no actor for the same reason: the
 * audit tail travels to other nodes.
 *
 * Methods that change something return [null, value] when they succeed, or [one plain sentence, null].
 */
class SharedLedger
{
    public const TABLE = 'shared_ledger_transfers';

    /** The path on the other node that takes a transfer message, and answers reads. */
    public const WIRE_PATH = '/api/federation/shared-ledger';

    /** The link scope and the consent kind this feature needs. */
    public const SCOPE = 'economy';

    public const REF_TYPE = 'shared_ledger_transfers';

    /** Answers of the other node that end a delivery: it did not post, and it will not. */
    private const FINAL_STATES = ['refused', 'no_link', 'no_grant', 'conflict', 'invalid'];

    private const TRUSTED = [
        FederationPeer::STATUS_TRUST_ESTABLISHED, FederationPeer::STATUS_SYNCING,
        FederationPeer::STATUS_CONFLICT_RESOLUTION, FederationPeer::STATUS_BORDER_SETTLED,
    ];

    /** The largest amount one message may carry, and the decimals it may have. */
    private const AMOUNT_PATTERN = '/^\d{1,15}(\.\d{1,6})?$/';

    private const TIME_PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/';

    /** A currency code as a message may carry it. */
    private const CODE_PATTERN = '/^[A-Za-z0-9]{1,12}$/';

    private const LIST_LIMIT = 100;

    /** The most rows one read of the shared entries answers. */
    public const READ_LIMIT = 200;

    /** Nodes that did not answer during this process. They are not tried again in it. */
    private array $unreachable = [];

    public function __construct(
        private readonly SharedAccounts $addresses,
        private readonly LedgerService $ledger,
        private readonly JoinLinks $links,
        private readonly ConsentLedger $consent,
        private readonly FederationClient $client,
        private readonly AuditService $audit,
    ) {}

    public function ready(): bool
    {
        try {
            return Schema::hasTable(self::TABLE) && $this->addresses->ready() && $this->links->ready();
        } catch (\Throwable) {
            return false;
        }
    }

    // ── This node pays ───────────────────────────────────────────────────────────────────────

    /**
     * A person pays from their wallet to an account on the node at the other end of a link.
     * Returns [null, entry id] when the amount is held and the message has gone out (it may still
     * wait for the answer), or [a plain sentence, null].
     */
    public function pay(User $by, string $linkId, string $toAddress, string $amount): array
    {
        if (! $this->ready()) {
            return [__('This node is not ready to share the economy yet.'), null];
        }
        $amount = self::amount($amount);
        if ($amount === null) {
            return [__('Enter an amount above zero, with at most six decimals.'), null];
        }
        $link = Str::isUuid($linkId) ? DB::table('peer_links')->where('id', $linkId)->first() : null;
        if ($link === null || $link->peer_server_id === null || ! $this->mayUseLink($by, $link)) {
            return [__('Choose a linked node.'), null];
        }
        $peer = strtolower((string) $link->peer_server_id);
        if (! $this->links->allows((string) $link->id, self::SCOPE)) {
            return [__('The link with that node does not include the economy. Ask for a link that includes it.'), null];
        }
        if (! $this->grantStands($peer)) {
            return [__('The owner of this node has not switched on the economy with that node.'), null];
        }
        $to = SharedAccounts::parse($toAddress);
        if ($to === null) {
            return [__('Enter the account address the other person gave you.'), null];
        }
        if ($to['node'] !== null && $to['node'] !== $peer) {
            return [__('This address is on another node than the one you chose.'), null];
        }
        $own = $this->addresses->ownServer();
        if ($own === null) {
            return [__('This node has no signing key yet.'), null];
        }
        $wallet = $this->addresses->walletOf($by);
        if ($wallet === null) {
            return [__('Open your wallet first.'), null];
        }
        if ((string) $wallet->status !== 'open') {
            return [__('This wallet is not open.'), null];
        }

        $id = (string) Str::uuid();
        try {
            // The address of the paying wallet. It is made outside the posting, so a retry of a
            // taken handle never aborts the posting.
            $from = $this->addresses->ensureAddress('economic_accounts', (string) $wallet->id, (string) $wallet->currency_id);
            $problem = DB::transaction(function () use ($id, $wallet, $amount, $link, $peer, $own, $to, $from) {
                // The ledger append lock comes first, then the wallet row. Every other writer of a
                // wallet balance takes the two in this order (LedgerService::post, then the
                // balance), so a payment and a local transfer of the same wallet never deadlock.
                if (DB::getDriverName() === 'pgsql') {
                    DB::statement('SELECT pg_advisory_xact_lock(?)', [LedgerService::APPEND_LOCK_KEY]);
                }
                // The wallet row is read under a lock, so two payments at once cannot both spend it.
                $locked = DB::table('economic_accounts')->where('id', $wallet->id)->lockForUpdate()->first();
                if ($locked === null || bccomp(self::dec($locked->balance), $amount, 6) === -1) {
                    return __('There is not enough in your wallet. A payment that waits for its answer is held and cannot be spent again.');
                }
                $hold = $this->settlementAccount('mesh_holds', $peer, (string) $wallet->currency_id);
                DB::table(self::TABLE)->insert([
                    'id' => $id, 'direction' => 'out', 'link_id' => $link->id, 'peer_server_id' => $peer,
                    'from_server_id' => $own, 'from_handle' => $from->handle, 'to_server_id' => $peer, 'to_handle' => $to['handle'],
                    'currency_id' => $wallet->currency_id, 'amount' => $amount, 'sent_at' => self::now(), 'status' => 'held',
                    'local_account_type' => 'economic_accounts', 'local_account_id' => $wallet->id, 'owed' => 'send',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $group = $this->ledger->post('mesh_hold', [
                    $this->leg('economic_accounts', (string) $wallet->id, (string) $wallet->currency_id, LedgerService::DIRECTION_DEBIT, $amount),
                    $this->leg('treasury_accounts', $hold, (string) $wallet->currency_id, LedgerService::DIRECTION_CREDIT, $amount),
                ], self::REF_TYPE, $id);
                $this->applyBalance((string) $wallet->id, '-'.$amount);
                DB::table(self::TABLE)->where('id', $id)->update(['hold_group' => $group]);
                $this->walletLine((string) $wallet->id, null, (string) $wallet->currency_id, $amount, $group,
                    'To '.SharedAccounts::addressText($to['handle'], $peer));
                $this->record('shared_transfer.held', $id);

                return null;
            });
        } catch (\Throwable $e) {
            report($e);

            return [__('The payment could not be recorded. Nothing was moved.'), null];
        }
        if ($problem !== null) {
            return [$problem, null];
        }
        $this->deliver($id);

        return [null, $id];
    }

    /** Sends every transfer another node has not answered yet. `economy:linked-resend` calls this. */
    public function resend(int $limit = 200): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $this->unreachable = [];
        $done = 0;
        $ids = DB::table(self::TABLE)->where('owed', 'send')->orderBy('last_tried_at')->orderBy('created_at')
            ->limit(max(1, min($limit, 1000)))->pluck('id');
        foreach ($ids as $id) {
            $done += $this->deliver((string) $id) ? 1 : 0;
        }

        return $done;
    }

    /** Delivers the message one held transfer owes. True when the other node gave a final answer. */
    public function deliver(string $id): bool
    {
        $row = DB::table(self::TABLE)->where('id', $id)->where('direction', 'out')->first();
        if ($row === null || $row->owed !== 'send' || $row->status !== 'held') {
            return false;
        }
        DB::table(self::TABLE)->where('id', $id)->update(['tries' => (int) $row->tries + 1, 'last_tried_at' => now(), 'updated_at' => now()]);
        $answer = $this->tell((string) $row->peer_server_id, 'POST', $this->message($row));
        if ($answer === null) {
            return false;
        }
        [$status, $body] = $answer;
        $state = is_string($body['state'] ?? null) ? $body['state'] : '';
        // A fault while settling or reversing keeps the amount held. The next resend asks again,
        // and the other node gives the same answer. The page and the resend run never stop on it.
        try {
            if ($status >= 200 && $status < 300 && $state === 'settled' && ($body['entry'] ?? null) === $id) {
                $this->settle($id);

                return true;
            }
            if ($status >= 400 && $status < 500 && in_array($state, self::FINAL_STATES, true)) {
                $reason = is_string($body['reason'] ?? null) && preg_match('/^[a-z_]{2,32}$/', $body['reason']) ? $body['reason'] : $state;
                $this->reverse($id, $reason);

                return true;
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return false;
    }

    /** The signed message for one transfer. Only fixed fields; no person, no local account id. */
    private function message(object $row): array
    {
        return [
            'type' => 'transfer',
            'entry' => (string) $row->id,
            'link' => (string) DB::table('peer_links')->where('id', $row->link_id)->value('wire_id'),
            'from' => (string) $row->from_handle,
            'to' => (string) $row->to_handle,
            'currency' => (string) $row->currency_id,
            'amount' => self::trim(self::dec($row->amount)),
            'sent_at' => (string) $row->sent_at,
        ] + self::currencyIdentity((string) $row->currency_id);
    }

    /**
     * The issuer and the code of a currency on this node, or nothing. Each node makes its own
     * currency ids. A currency is issued only by the root place (Art. V §5, CurrencyService), and
     * the map data, with its place ids, is the same on every node. So the root place and the code
     * name the same money on two nodes whose ids differ.
     *
     * @return array{issuer?: string, code?: string}
     */
    public static function currencyIdentity(string $currencyId): array
    {
        if (! Str::isUuid($currencyId)) {
            return [];
        }
        $c = DB::table('currencies')->where('id', $currencyId)->first(['jurisdiction_id', 'code']);
        if ($c === null || ! Str::isUuid((string) $c->jurisdiction_id) || ! preg_match(self::CODE_PATTERN, (string) $c->code)) {
            return [];
        }

        return ['issuer' => strtolower((string) $c->jurisdiction_id), 'code' => strtoupper((string) $c->code)];
    }

    /**
     * The currency of this node that a message names: the same id when this node holds it, else
     * the one currency with the same issuer and code. Null when this node has no such currency.
     */
    private function localCurrency(array $body): ?string
    {
        $id = strtolower((string) $body['currency']);
        if (DB::table('currencies')->where('id', $id)->exists()) {
            return $id;
        }
        $issuer = $body['issuer'] ?? null;
        $code = $body['code'] ?? null;
        if (! is_string($issuer) || ! is_string($code) || ! Str::isUuid($issuer) || ! preg_match(self::CODE_PATTERN, $code)) {
            return null;
        }
        $matches = DB::table('currencies')->where('jurisdiction_id', strtolower($issuer))->whereRaw('upper(code) = ?', [strtoupper($code)])->limit(2)->pluck('id');

        // Two currencies with the same issuer and code would be a guess. Only one match is taken.
        return $matches->count() === 1 ? strtolower((string) $matches->first()) : null;
    }

    /** The key of a currency that both nodes read the same: issuer and code, or the id when this node does not hold it. */
    public static function currencyKey(string $currencyId): string
    {
        $identity = self::currencyIdentity($currencyId);

        return isset($identity['issuer']) ? $identity['code'].'@'.$identity['issuer'] : strtolower($currencyId);
    }

    /** The other node confirmed: the held amount moves to the settlement account with that node. */
    private function settle(string $id): void
    {
        DB::transaction(function () use ($id) {
            $row = DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first();
            if ($row === null || $row->status !== 'held') {
                return;
            }
            $amount = self::trim(self::dec($row->amount));
            $currency = (string) $row->currency_id;
            $peer = (string) $row->peer_server_id;
            $group = $this->ledger->post('mesh_settle', [
                $this->leg('treasury_accounts', $this->settlementAccount('mesh_holds', $peer, $currency), $currency, LedgerService::DIRECTION_DEBIT, $amount),
                $this->leg('treasury_accounts', $this->settlementAccount('mesh_peers', $peer, $currency), $currency, LedgerService::DIRECTION_CREDIT, $amount),
            ], self::REF_TYPE, $id);
            DB::table(self::TABLE)->where('id', $id)->where('status', 'held')->update([
                'status' => 'settled', 'settle_group' => $group, 'owed' => null, 'closed_at' => now(), 'updated_at' => now(),
            ]);
            $this->record('shared_transfer.settled', $id);
        });
    }

    /**
     * The other node refused: the held amount goes back to the wallet in a posting linked to the
     * same entry id, and the payer is told.
     */
    private function reverse(string $id, string $reason): void
    {
        $done = DB::transaction(function () use ($id, $reason) {
            $row = DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first();
            if ($row === null || $row->status !== 'held') {
                return null;
            }
            $amount = self::trim(self::dec($row->amount));
            $currency = (string) $row->currency_id;
            $wallet = (string) $row->local_account_id;
            $group = $this->ledger->post('mesh_reverse', [
                $this->leg('treasury_accounts', $this->settlementAccount('mesh_holds', (string) $row->peer_server_id, $currency), $currency, LedgerService::DIRECTION_DEBIT, $amount),
                $this->leg('economic_accounts', $wallet, $currency, LedgerService::DIRECTION_CREDIT, $amount),
            ], self::REF_TYPE, $id);
            $this->applyBalance($wallet, $amount);
            DB::table(self::TABLE)->where('id', $id)->where('status', 'held')->update([
                'status' => 'reversed', 'reason' => mb_substr($reason, 0, 32), 'reverse_group' => $group, 'owed' => null,
                'closed_at' => now(), 'updated_at' => now(),
            ]);
            $this->walletLine(null, $wallet, $currency, $amount, $group,
                'Returned from '.SharedAccounts::addressText((string) $row->to_handle, (string) $row->to_server_id));
            $this->record('shared_transfer.reversed', $id, ['reason' => mb_substr($reason, 0, 32)]);

            return $wallet;
        });
        if ($done !== null) {
            $this->tellPayer($id, $done);
        }
    }

    /** Tells the owner of the wallet that a payment came back. The owner is read on this node only. */
    private function tellPayer(string $id, string $walletId): void
    {
        try {
            $owner = DB::table('economic_account_bindings')->where('account_id', $walletId)->where('owner_type', 'users')->value('owner_id');
            if ($owner !== null) {
                app(AppNotificationService::class)->toPerson((string) $owner, 'messages', 'shared-transfer-returned:'.$id, ['path' => '/economy/linked']);
            }
            DB::table(self::TABLE)->where('id', $id)->update(['notified_at' => now()]);
        } catch (\Throwable $e) {
            // A notice that cannot be queued never undoes the return of the money.
            report($e);
        }
    }

    // ── This node receives ───────────────────────────────────────────────────────────────────

    /**
     * Takes one transfer message from a linked node. The signature is already checked. The sender
     * is the node the signature names, never a value in the body.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function receive(FederationPeer $peer, array $body): array
    {
        if (! $this->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        foreach (['type', 'entry', 'link', 'from', 'to', 'currency', 'amount', 'sent_at'] as $field) {
            if (! isset($body[$field]) || ! is_string($body[$field])) {
                return [422, ['state' => 'invalid']];
            }
        }
        $sender = strtolower((string) $peer->server_id);
        $entry = strtolower($body['entry']);
        $amount = self::amount($body['amount']);
        if ($body['type'] !== 'transfer' || ! Str::isUuid($sender) || ! Str::isUuid($entry) || ! Str::isUuid($body['link'])
            || ! Str::isUuid($body['currency']) || ! preg_match(SharedAccounts::HANDLE_PATTERN, $body['from'])
            || ! preg_match(SharedAccounts::HANDLE_PATTERN, $body['to']) || $amount === null || ! preg_match(self::TIME_PATTERN, $body['sent_at'])) {
            return [422, ['state' => 'invalid']];
        }
        foreach (['issuer', 'code'] as $field) {
            if (isset($body[$field]) && ! is_string($body[$field])) {
                return [422, ['state' => 'invalid']];
            }
        }
        $own = $this->addresses->ownServer();
        if ($own === null) {
            return [503, ['state' => 'not_ready']];
        }
        // The currency as this node knows it. An unknown one keeps the id of the message and is refused below.
        $currency = $this->localCurrency($body) ?? strtolower($body['currency']);

        // An entry this node already holds gets the answer it gave before. Nothing is posted again.
        $known = DB::table(self::TABLE)->where('id', $entry)->first();
        if ($known !== null) {
            return $this->answerFor($known, $sender, $body, $amount, $currency);
        }

        $link = DB::table('peer_links')->where('wire_id', $body['link'])->where('peer_server_id', $sender)->first();
        if ($link === null || ! $this->links->allows((string) $link->id, self::SCOPE)) {
            return [403, ['state' => 'no_link']];
        }
        if (! $this->grantStands($sender)) {
            return [403, ['state' => 'no_grant']];
        }

        $row = [
            'id' => $entry, 'direction' => 'in', 'link_id' => $link->id, 'peer_server_id' => $sender,
            'from_server_id' => $sender, 'from_handle' => $body['from'], 'to_server_id' => $own, 'to_handle' => $body['to'],
            'currency_id' => $currency, 'amount' => $amount, 'sent_at' => $body['sent_at'],
            'created_at' => now(), 'updated_at' => now(),
        ];
        $address = DB::table(SharedAccounts::TABLE)->where('handle', $body['to'])->first();
        $reason = $this->refusalFor($address, $row['currency_id'], $amount);
        if ($reason !== null) {
            try {
                DB::table(self::TABLE)->insert($row + ['status' => 'refused', 'reason' => $reason, 'closed_at' => now()]);
                $this->record('shared_transfer.refused', $entry, ['reason' => $reason]);
            } catch (\Throwable) {
                // The same message arrived twice at the same moment. One row stands.
                $again = DB::table(self::TABLE)->where('id', $entry)->first();

                return $again !== null ? $this->answerFor($again, $sender, $body, $amount, $currency) : [409, ['state' => 'refused', 'reason' => $reason]];
            }

            return [409, ['state' => 'refused', 'reason' => $reason, 'entry' => $entry]];
        }

        try {
            DB::transaction(function () use ($row, $address, $amount, $sender, $entry) {
                // The row first: its key is the entry id, so a second delivery cannot post again.
                DB::table(self::TABLE)->insert($row + [
                    'status' => 'settled', 'local_account_type' => $address->account_type, 'local_account_id' => $address->account_id, 'closed_at' => now(),
                ]);
                $currency = $row['currency_id'];
                $group = $this->ledger->post('mesh_credit', [
                    $this->leg('treasury_accounts', $this->settlementAccount('mesh_peers', $sender, $currency), $currency, LedgerService::DIRECTION_DEBIT, $amount),
                    $this->leg((string) $address->account_type, (string) $address->account_id, $currency, LedgerService::DIRECTION_CREDIT, $amount),
                ], self::REF_TYPE, $entry);
                if ($address->account_type === 'economic_accounts') {
                    $this->applyBalance((string) $address->account_id, $amount);
                    $this->walletLine(null, (string) $address->account_id, $currency, $amount, $group,
                        'From '.SharedAccounts::addressText($row['from_handle'], $sender));
                }
                DB::table(self::TABLE)->where('id', $entry)->update(['credit_group' => $group]);
                $this->record('shared_transfer.received', $entry);
            });
        } catch (\Throwable $e) {
            $again = DB::table(self::TABLE)->where('id', $entry)->first();
            if ($again !== null) {
                return $this->answerFor($again, $sender, $body, $amount, $currency);
            }
            report($e);

            return [503, ['state' => 'not_ready']];
        }

        return [200, ['state' => 'settled', 'entry' => $entry]];
    }

    /** The answer for an entry this node already holds. A changed message for the same id is a conflict. */
    private function answerFor(object $known, string $sender, array $body, string $amount, string $currency): array
    {
        $same = $known->direction === 'in' && strtolower((string) $known->peer_server_id) === $sender
            && (string) $known->from_handle === $body['from'] && (string) $known->to_handle === $body['to']
            && strtolower((string) $known->currency_id) === $currency
            && bccomp(self::dec($known->amount), $amount, 6) === 0 && (string) $known->sent_at === $body['sent_at'];
        if (! $same) {
            return [409, ['state' => 'conflict']];
        }
        if ($known->status === 'settled') {
            return [200, ['state' => 'settled', 'entry' => (string) $known->id]];
        }

        return [409, ['state' => 'refused', 'reason' => (string) ($known->reason ?? 'refused'), 'entry' => (string) $known->id]];
    }

    /** The rule of this node for the account named. Null when the payment may be posted. */
    private function refusalFor(?object $address, string $currencyId, string $amount): ?string
    {
        if ($address === null) {
            return 'unknown_account';
        }
        if ($address->status !== 'open') {
            return 'closed_account';
        }
        if (DB::table('currencies')->where('id', $currencyId)->doesntExist()) {
            return 'unknown_currency';
        }
        if (strtolower((string) $address->currency_id) !== $currencyId) {
            return 'wrong_currency';
        }
        if (! $this->addresses->authoritativeFor($address)) {
            return 'not_authoritative';
        }
        if ($address->account_type === 'economic_accounts') {
            $status = DB::table('economic_accounts')->where('id', $address->account_id)->whereNull('deleted_at')->value('status');
            if ($status !== 'open') {
                return 'closed_account';
            }
        } elseif (DB::table('treasury_accounts')->where('id', $address->account_id)->whereNull('deleted_at')->doesntExist()) {
            return 'closed_account';
        }
        // The limit of this node for one payment from another node. Zero or empty means no limit.
        $limit = self::amount((string) config('cga.shared_economy_max_amount', ''));
        if ($limit !== null && bccomp($amount, $limit, 6) === 1) {
            return 'over_limit';
        }

        return null;
    }

    /**
     * A linked node reads the entries this node shares with it, or the balance of the account of
     * this node in one shared entry. GET only. Bounded. The sender is the node the signature names.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function read(FederationPeer $peer, array $query): array
    {
        if (! $this->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        foreach (['view', 'entry', 'from', 'to', 'after_at', 'after_id', 'limit'] as $field) {
            if (isset($query[$field]) && ! is_string($query[$field])) {
                return [422, ['state' => 'invalid']];
            }
        }
        $sender = strtolower((string) $peer->server_id);
        if (! $this->sharesWith($sender)) {
            return [403, ['state' => 'no_link']];
        }
        if (! $this->grantStands($sender)) {
            return [403, ['state' => 'no_grant']];
        }

        return match ((string) ($query['view'] ?? '')) {
            'account' => $this->readAccount($sender, (string) ($query['entry'] ?? '')),
            'entries' => $this->readEntries($sender, $query),
            default => [422, ['state' => 'invalid']],
        };
    }

    /** The balance now of the account of this node in one entry shared with the sender. */
    private function readAccount(string $sender, string $entry): array
    {
        if (! Str::isUuid($entry)) {
            return [422, ['state' => 'invalid']];
        }
        $row = DB::table(self::TABLE)->where('id', strtolower($entry))->where('peer_server_id', $sender)->first();
        if ($row === null || $row->local_account_id === null || ! in_array($row->local_account_type, ['economic_accounts', 'treasury_accounts'], true)) {
            return [404, ['state' => 'not_found']];
        }
        $handle = $row->direction === 'out' ? (string) $row->from_handle : (string) $row->to_handle;
        $balance = DB::table((string) $row->local_account_type)->where('id', $row->local_account_id)->value('balance');

        return [200, [
            'state' => 'ok', 'entry' => (string) $row->id,
            'address' => SharedAccounts::addressText($handle, (string) ($this->addresses->ownServer() ?? '')),
            'balance' => self::trim(self::dec($balance ?? '0')),
        ]];
    }

    /** One page of the entries shared with the sender, in a time range, in the order (sent_at, id). */
    private function readEntries(string $sender, array $query): array
    {
        $from = (string) ($query['from'] ?? '');
        $to = (string) ($query['to'] ?? '');
        $afterAt = (string) ($query['after_at'] ?? '');
        $afterId = strtolower((string) ($query['after_id'] ?? ''));
        if (! preg_match(self::TIME_PATTERN, $from) || ! preg_match(self::TIME_PATTERN, $to)
            || ($afterAt !== '' && ! preg_match(self::TIME_PATTERN, $afterAt)) || ($afterId !== '' && ! Str::isUuid($afterId))
            || (($afterAt === '') !== ($afterId === ''))) {
            // A cursor is a time and an id together. One without the other is refused: an empty
            // id would reach the uuid column and fail on Postgres.
            return [422, ['state' => 'invalid']];
        }
        $limit = max(1, min(self::READ_LIMIT, (int) ($query['limit'] ?? self::READ_LIMIT)));
        $rows = $this->entryPage($sender, $from, $to, $afterAt !== '' ? $afterAt : null, $afterId !== '' ? $afterId : null, $limit + 1);
        $more = count($rows) > $limit;

        return [200, ['state' => 'ok', 'rows' => array_slice($rows, 0, $limit), 'more' => $more]];
    }

    /**
     * The shared entries with one node in a range, after a cursor, in the order (sent_at, id), as
     * both nodes describe them. The reconciliation reads the same shape on both sides.
     *
     * @return list<array<string, string>>
     */
    public function entryPage(string $peer, string $from, string $to, ?string $afterAt, ?string $afterId, int $limit): array
    {
        $q = DB::table(self::TABLE)->where('peer_server_id', strtolower($peer))->where('sent_at', '>=', $from)->where('sent_at', '<=', $to);
        if ($afterAt !== null && $afterId !== null) {
            $q->where(fn ($w) => $w->where('sent_at', '>', $afterAt)
                ->orWhere(fn ($e) => $e->where('sent_at', $afterAt)->where('id', '>', $afterId)));
        } elseif ($afterAt !== null) {
            $q->where('sent_at', '>', $afterAt);
        }

        return $q->orderBy('sent_at')->orderBy('id')->limit(max(1, min($limit, self::READ_LIMIT + 1)))->get()
            ->map(fn ($r) => self::wireRow($r))->values()->all();
    }

    /** One entry as both nodes describe it. The outcome is the same word on both sides when they agree. */
    public static function wireRow(object $r): array
    {
        $outcome = match ((string) $r->status) {
            'settled' => 'settled',
            'held' => 'waiting',
            default => 'not_posted',
        };

        return [
            'entry' => strtolower((string) $r->id),
            'from' => SharedAccounts::addressText((string) $r->from_handle, (string) $r->from_server_id),
            'to' => SharedAccounts::addressText((string) $r->to_handle, (string) $r->to_server_id),
            'currency' => self::currencyKey((string) $r->currency_id),
            'amount' => self::trim(self::dec($r->amount)),
            'sent_at' => (string) $r->sent_at,
            'outcome' => $outcome,
        ];
    }

    // ── What a page shows ────────────────────────────────────────────────────────────────────

    /**
     * The wallet and its address, the linked nodes this person can pay, and this person's own
     * entries. The other side of an entry is shown as its account address only.
     */
    public function view(User $by): array
    {
        $out = ['ready' => $this->ready(), 'owner' => (bool) ($by->is_operator ?? false), 'wallet' => null, 'addresses' => [], 'nodes' => [], 'entries' => []];
        if (! $out['ready']) {
            return $out;
        }
        $wallet = $this->addresses->walletOf($by);
        if ($wallet !== null) {
            $out['wallet'] = ['balance' => self::trim(self::dec($wallet->balance)), 'status' => (string) $wallet->status];
            $out['entries'] = DB::table(self::TABLE)->where('local_account_id', $wallet->id)->orderByDesc('sent_at')->limit(self::LIST_LIMIT)->get()
                ->map(fn ($r) => $this->line($r))->values()->all();
        }
        $out['addresses'] = $this->addresses->addressesOf($by);
        $out['nodes'] = $this->nodesFor($by);

        return $out;
    }

    /** One entry for its owner: the other side is its address and its node name, never a person. */
    private function line(object $r): array
    {
        $out = $r->direction === 'out';
        $name = DB::table('federation_peers')->where('server_id', $r->peer_server_id)->value('name');

        return [
            'entry' => (string) $r->id,
            'direction' => (string) $r->direction,
            'other' => $out ? SharedAccounts::addressText((string) $r->to_handle, (string) $r->to_server_id)
                : SharedAccounts::addressText((string) $r->from_handle, (string) $r->from_server_id),
            'node' => $name !== null ? (string) $name : null,
            'amount' => self::trim(self::dec($r->amount)),
            'sent_at' => (string) $r->sent_at,
            'status' => (string) $r->status,
            'reason' => $r->reason !== null ? (string) $r->reason : null,
        ];
    }

    /** The linked nodes this person can pay over, each with whether the economy is on with it. */
    private function nodesFor(User $by): array
    {
        $rows = DB::table('peer_links')->where('status', 'active')->whereNotNull('peer_server_id')
            ->orderBy('created_at')->limit(self::LIST_LIMIT)->get();
        $out = [];
        foreach ($rows as $link) {
            if (! $this->mayUseLink($by, $link)) {
                continue;
            }
            $peer = strtolower((string) $link->peer_server_id);
            $scoped = $this->links->allows((string) $link->id, self::SCOPE);
            $out[] = [
                'link_id' => (string) $link->id,
                'node' => (string) ($link->peer_name ?? $peer),
                'server_id' => $peer,
                'scoped' => $scoped,
                'on' => $scoped && $this->grantStands($peer),
            ];
        }

        return $out;
    }

    /**
     * The balance now of both accounts of one entry: this node's own, and the other node's as
     * that node reports it. For the person whose account it is.
     */
    public function bothSides(User $by, string $entry): array
    {
        $wallet = $this->ready() ? $this->addresses->walletOf($by) : null;
        $row = $wallet !== null && Str::isUuid($entry)
            ? DB::table(self::TABLE)->where('id', strtolower($entry))->where('local_account_id', $wallet->id)->first() : null;
        if ($row === null) {
            return [__('This entry was not found.'), null];
        }
        $answer = $this->tell((string) $row->peer_server_id, 'GET', ['view' => 'account', 'entry' => (string) $row->id]);
        $other = null;
        if ($answer !== null && $answer[0] === 200 && ($answer[1]['state'] ?? null) === 'ok' && is_string($answer[1]['balance'] ?? null)) {
            $other = ['address' => is_string($answer[1]['address'] ?? null) ? $answer[1]['address'] : null, 'balance' => self::amountOrZero($answer[1]['balance'])];
        }

        return [null, [
            'entry' => (string) $row->id,
            'here' => ['address' => $row->direction === 'out'
                ? SharedAccounts::addressText((string) $row->from_handle, (string) $row->from_server_id)
                : SharedAccounts::addressText((string) $row->to_handle, (string) $row->to_server_id),
                'balance' => self::trim(self::dec($wallet->balance))],
            'there' => $other,
        ]];
    }

    // ── Shared parts ─────────────────────────────────────────────────────────────────────────

    /** Does this node have an active link with this node that allows the economy? */
    public function sharesWith(string $serverId): bool
    {
        $links = DB::table('peer_links')->where('peer_server_id', $serverId)->where('status', 'active')->limit(20)->pluck('id');
        foreach ($links as $id) {
            if ($this->links->allows((string) $id, self::SCOPE)) {
                return true;
            }
        }

        return false;
    }

    /** Has the owner of this node granted that node the economy? Read from the consent ledger. */
    public function grantStands(string $serverId): bool
    {
        try {
            return $this->consent->ready()
                && $this->consent->allowed(ConsentLedger::party('node', null, $serverId), self::SCOPE, 'sync', ConsentLedger::node());
        } catch (\Throwable) {
            return false;
        }
    }

    /** A resident pays over a link of this node to another node, or over a link of their own. */
    private function mayUseLink(User $by, object $link): bool
    {
        if ($link->status !== 'active' || $link->peer_server_id === null) {
            return false;
        }
        if (in_array((string) $link->kind, ['community', 'organization'], true)) {
            return true;
        }

        return $this->links->linksOf($by, (string) $link->id) !== [];
    }

    /**
     * The settlement account of this node with one linked node, or its hold account, in one
     * currency. A treasury row that is not public: it belongs to no place.
     */
    public function settlementAccount(string $kind, string $peer, string $currencyId): string
    {
        $find = fn () => DB::table('treasury_accounts')->where('owner_type', $kind)->where('owner_id', strtolower($peer))
            ->where('currency_id', $currencyId)->whereNull('deleted_at')->value('id');
        $id = $find();
        if ($id !== null) {
            return (string) $id;
        }
        DB::table('treasury_accounts')->insertOrIgnore([
            'id' => (string) Str::uuid(), 'owner_type' => $kind, 'owner_id' => strtolower($peer), 'currency_id' => $currencyId,
            'balance' => 0, 'public' => false, 'label' => $kind === 'mesh_holds' ? __('Held for a linked node') : __('Settlement with a linked node'),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return (string) $find();
    }

    /** One wallet line for the history of the wallet page. The memo is an address only. */
    private function walletLine(?string $from, ?string $to, string $currencyId, string $amount, string $group, string $memo): void
    {
        if (! Schema::hasTable('market_transactions')) {
            return;
        }
        DB::table('market_transactions')->insert([
            'id' => (string) Str::uuid(), 'from_account_id' => $from, 'to_account_id' => $to, 'currency_id' => $currencyId,
            'amount' => $amount, 'kind' => 'transfer', 'memo' => mb_substr($memo, 0, 240), 'entry_group' => $group, 'created_at' => now(),
        ]);
    }

    /** An audit record of a money step. It names the entry and never a person. */
    private function record(string $event, string $entry, array $extra = []): void
    {
        $row = DB::table(self::TABLE)->where('id', $entry)->first();
        if ($row === null) {
            return;
        }
        $this->audit->append('economy', $event, self::wireRow($row) + $extra, null, null, null);
    }

    /**
     * Posts one signed message to a trusted node, or reads from it. Returns the HTTP status and
     * the answer, or null when the node was not reached.
     *
     * @return array{0: int, 1: array<string, mixed>}|null
     */
    private function tell(string $serverId, string $method, array $payload): ?array
    {
        if (isset($this->unreachable[$serverId])) {
            return null;
        }
        try {
            $peer = FederationPeer::query()->where('server_id', $serverId)->first();
            if ($peer === null || ! in_array($peer->status, self::TRUSTED, true) || trim((string) $peer->url) === '') {
                $this->unreachable[$serverId] = true;

                return null;
            }
            $response = $method === 'GET'
                ? $this->client->get((string) $peer->url, self::WIRE_PATH, $payload)
                : $this->client->post((string) $peer->url, self::WIRE_PATH, $payload);
            $body = $response->json();

            return [$response->status(), is_array($body) ? $body : []];
        } catch (\Throwable) {
            $this->unreachable[$serverId] = true;

            return null;
        }
    }

    /** Reads entries from a linked node, for the reconciliation. Null when the node was not reached. */
    public function remotePage(string $serverId, array $query): ?array
    {
        unset($this->unreachable[$serverId]);

        return $this->tell($serverId, 'GET', $query);
    }

    /** @return array{account_type: string, account_id: string, currency_id: string, direction: string, amount: string} */
    private function leg(string $type, string $id, string $currency, string $direction, string $amount): array
    {
        return ['account_type' => $type, 'account_id' => $id, 'currency_id' => $currency, 'direction' => $direction, 'amount' => $amount];
    }

    /** Adds a signed amount to a wallet balance. Only a checked decimal reaches the statement. */
    private function applyBalance(string $accountId, string $delta): void
    {
        if (! preg_match('/^-?\d+(\.\d+)?$/', $delta)) {
            throw new \InvalidArgumentException(__('Illegal numeric [:delta].', ['delta' => $delta]));
        }
        DB::table('economic_accounts')->where('id', $accountId)->update(['balance' => DB::raw('balance + '.$delta), 'updated_at' => now()]);
    }

    /** The time of a new entry: UTC text with microseconds. Text sorts in time order on every database. */
    public static function now(): string
    {
        return now()->utc()->format('Y-m-d\TH:i:s.u\Z');
    }

    /** A checked positive amount with at most six decimals, trimmed, or null. */
    public static function amount(string $value): ?string
    {
        $value = trim($value);
        if (! preg_match(self::AMOUNT_PATTERN, $value) || bccomp($value, '0', 6) !== 1) {
            return null;
        }

        return self::trim($value);
    }

    private static function amountOrZero(string $value): string
    {
        return self::amount($value) ?? '0';
    }

    /** A stored decimal as text. A float from sqlite is written out with six decimals first. */
    public static function dec(mixed $value): string
    {
        if (is_float($value)) {
            return sprintf('%.6F', $value);
        }
        $text = trim((string) $value);

        return $text === '' ? '0' : $text;
    }

    /** Trailing zeros of the decimals off: "30.500000" is "30.5", "30.000000" is "30". */
    public static function trim(string $value): string
    {
        if (! str_contains($value, '.')) {
            return $value;
        }
        $value = rtrim(rtrim($value, '0'), '.');

        return $value === '' || $value === '-' ? '0' : $value;
    }
}
