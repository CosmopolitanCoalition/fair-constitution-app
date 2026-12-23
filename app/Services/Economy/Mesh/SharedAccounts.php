<?php

namespace App\Services\Economy\Mesh;

use App\Models\User;
use App\Services\Economy\AccountService;
use App\Services\Economy\ResidentWalletService;
use App\Services\Federation\AuthorityResolver;
use App\Services\Federation\InstanceIdentityService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane shared-economy (W-0704) - the addresses of accounts that another node can name.
 *
 * An account address is a random handle and the server id of the node that holds the account:
 * "a1b2c3d4e5f6a7b8@<server id>". It is read from the right: first the node, then the account on
 * it. The handle is made at random and is never derived from the account id or from its owner.
 * The owner of the account stays in economic_account_bindings on this node. Nothing here writes
 * that binding or sends it anywhere.
 *
 * The node that holds an account is authoritative for it. A wallet is held where its owner
 * lives. The treasury of a place follows the node that is authoritative for the place: this
 * node gives an address to a place treasury only when it holds the place (AuthorityResolver).
 *
 * Methods that change something return [null, value] when they succeed, or [one plain sentence, null].
 */
class SharedAccounts
{
    public const TABLE = 'economy_account_addresses';

    /** The text form of a handle: lower-case letters and digits. */
    public const HANDLE_PATTERN = '/^[a-z0-9]{8,40}$/';

    private const LIST_LIMIT = 100;

    public function __construct(
        private readonly AccountService $accounts,
        private readonly ResidentWalletService $wallets,
        private readonly AuthorityResolver $authority,
        private readonly InstanceIdentityService $identity,
    ) {}

    public function ready(): bool
    {
        try {
            return Schema::hasTable(self::TABLE) && Schema::hasTable('economic_accounts') && Schema::hasTable('treasury_accounts');
        } catch (\Throwable) {
            return false;
        }
    }

    /** The server id of this node, or null when it has no identity yet. */
    public function ownServer(): ?string
    {
        try {
            $id = $this->identity->serverId();
        } catch (\Throwable) {
            return null;
        }

        return $id !== '' ? strtolower($id) : null;
    }

    /** The full address of a handle on a node. */
    public static function addressText(string $handle, string $serverId): string
    {
        return $handle.'@'.strtolower($serverId);
    }

    /**
     * Reads an address text. The part after the last "@" names the node, the part before it the
     * account. A handle with no node part is accepted; the caller then names the node.
     *
     * @return array{handle: string, node: ?string}|null
     */
    public static function parse(string $text): ?array
    {
        $text = strtolower(trim($text));
        if ($text === '' || strlen($text) > 120) {
            return null;
        }
        $at = strrpos($text, '@');
        $handle = $at === false ? $text : substr($text, 0, $at);
        $node = $at === false ? null : substr($text, $at + 1);
        if (! preg_match(self::HANDLE_PATTERN, $handle) || ($node !== null && $node === '')) {
            return null;
        }

        return ['handle' => $handle, 'node' => $node];
    }

    /** The wallet of this person in the currency of the place, or null. */
    public function walletOf(User $by): ?object
    {
        $currency = $this->wallets->currency();
        if ($currency === null) {
            return null;
        }
        $id = $this->accounts->accountIdFor('users', (string) $by->id, (string) $currency->id);

        return $id === null ? null : DB::table('economic_accounts')->where('id', $id)->first();
    }

    /** The open address of one account, or null. */
    public function addressOf(string $accountType, string $accountId): ?object
    {
        return DB::table(self::TABLE)->where('account_type', $accountType)->where('account_id', $accountId)
            ->where('status', 'open')->orderByDesc('created_at')->first();
    }

    /** The open address of one account. It is made when the account has none. */
    public function ensureAddress(string $accountType, string $accountId, string $currencyId): object
    {
        $found = $this->addressOf($accountType, $accountId);
        if ($found !== null) {
            return $found;
        }
        for ($try = 0; $try < 5; $try++) {
            $id = (string) Str::uuid();
            try {
                DB::table(self::TABLE)->insert([
                    'id' => $id, 'handle' => self::newHandle(), 'account_type' => $accountType, 'account_id' => $accountId,
                    'currency_id' => $currencyId, 'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
                ]);

                return DB::table(self::TABLE)->where('id', $id)->first();
            } catch (\Throwable) {
                // A handle that is already taken. Another one is drawn.
                $found = $this->addressOf($accountType, $accountId);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        throw new \RuntimeException(__('No free account address was found.'));
    }

    /** A person gets the address of their own wallet. */
    public function openForPerson(User $by): array
    {
        if (! $this->ready()) {
            return [__('This node is not ready to share the economy yet.'), null];
        }
        $wallet = $this->walletOf($by);
        if ($wallet === null) {
            return [__('Open your wallet first.'), null];
        }
        if ((string) $wallet->status !== 'open') {
            return [__('This wallet is not open.'), null];
        }
        $row = $this->ensureAddress('economic_accounts', (string) $wallet->id, (string) $wallet->currency_id);

        return [null, $this->shape($row)];
    }

    /**
     * The owner of this node gives the treasury of a place an address. Only the node that holds
     * the place may do this, because a place treasury follows the authoritative node of the place.
     */
    public function openForPlace(User $by, string $placeSlug): array
    {
        if (! $this->ready()) {
            return [__('This node is not ready to share the economy yet.'), null];
        }
        if (! ($by->is_operator ?? false)) {
            return [__('Only the owner of this node can give a place treasury an address.'), null];
        }
        $place = DB::table('jurisdictions')->where('slug', $placeSlug)->whereNull('deleted_at')->first(['id']);
        if ($place === null) {
            return [__('This place was not found.'), null];
        }
        if (! $this->holdsPlace((string) $place->id)) {
            return [__('Another node holds this place. Its treasury is named on that node.'), null];
        }
        $currency = $this->wallets->currency();
        $treasury = $currency === null ? null : DB::table('treasury_accounts')->where('owner_type', 'jurisdictions')->where('owner_id', $place->id)
            ->where('currency_id', $currency->id)->whereNull('deleted_at')->first(['id', 'currency_id']);
        if ($treasury === null) {
            return [__('This place has no treasury yet.'), null];
        }
        $row = $this->ensureAddress('treasury_accounts', (string) $treasury->id, (string) $treasury->currency_id);

        return [null, $this->shape($row)];
    }

    /** Closes one address. A payment to a closed address is refused. */
    public function close(User $by, string $handle): ?string
    {
        if (! $this->ready() || ! preg_match(self::HANDLE_PATTERN, $handle)) {
            return __('This address was not found.');
        }
        $row = DB::table(self::TABLE)->where('handle', $handle)->first();
        if ($row === null || ! $this->mayManage($by, $row)) {
            return __('This address was not found.');
        }
        if ($row->status === 'closed') {
            return __('This address is already closed.');
        }
        DB::table(self::TABLE)->where('id', $row->id)->update(['status' => 'closed', 'closed_at' => now(), 'updated_at' => now()]);

        return null;
    }

    /** Does this node hold this place? A place with no authority row elsewhere is held here. */
    public function holdsPlace(string $jurisdictionId): bool
    {
        return $this->authority->authorityFor($jurisdictionId) === AuthorityResolver::OURS;
    }

    /**
     * Is this node authoritative for the account behind an address? A wallet: always, because it
     * is held here. A place treasury: only while this node holds the place.
     */
    public function authoritativeFor(object $address): bool
    {
        if ($address->account_type === 'economic_accounts') {
            return true;
        }
        if ($address->account_type !== 'treasury_accounts') {
            return false;
        }
        $treasury = DB::table('treasury_accounts')->where('id', $address->account_id)->first(['owner_type', 'owner_id']);

        return $treasury !== null && $treasury->owner_type === 'jurisdictions' && $this->holdsPlace((string) $treasury->owner_id);
    }

    /** The addresses this person may manage: their wallet, and for the owner of the node the place treasuries. */
    public function addressesOf(User $by): array
    {
        if (! $this->ready()) {
            return [];
        }
        $out = [];
        $wallet = $this->walletOf($by);
        if ($wallet !== null) {
            foreach (DB::table(self::TABLE)->where('account_type', 'economic_accounts')->where('account_id', $wallet->id)
                ->orderByDesc('created_at')->limit(20)->get() as $row) {
                $out[] = $this->shape($row) + ['kind' => 'wallet', 'place' => null];
            }
        }
        if ($by->is_operator ?? false) {
            $rows = DB::table(self::TABLE.' as a')->join('treasury_accounts as t', 't.id', '=', 'a.account_id')
                ->where('a.account_type', 'treasury_accounts')->orderByDesc('a.created_at')->limit(self::LIST_LIMIT)
                ->get(['a.*', 't.owner_id as place_id']);
            foreach ($rows as $row) {
                $name = DB::table('jurisdictions')->where('id', $row->place_id)->value('name');
                $out[] = $this->shape($row) + ['kind' => 'treasury', 'place' => $name !== null ? (string) $name : null];
            }
        }

        return $out;
    }

    /** One address as a page shows it. The account id and the owner are never part of it. */
    public function shape(object $row): array
    {
        $own = $this->ownServer() ?? '';

        return [
            'handle' => (string) $row->handle,
            'address' => self::addressText((string) $row->handle, $own),
            'status' => (string) $row->status,
        ];
    }

    private function mayManage(User $by, object $row): bool
    {
        if ($row->account_type === 'treasury_accounts') {
            return (bool) ($by->is_operator ?? false);
        }
        $wallet = $this->walletOf($by);

        return $wallet !== null && (string) $wallet->id === (string) $row->account_id;
    }

    /** Sixteen characters of random letters and digits. */
    private static function newHandle(): string
    {
        return strtolower(bin2hex(random_bytes(8)));
    }
}
