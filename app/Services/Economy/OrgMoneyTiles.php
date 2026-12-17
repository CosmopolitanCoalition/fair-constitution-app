<?php

namespace App\Services\Economy;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Setup flow S2.7 and S8.4a (W-0787): what an organization will do with money, and its Finish
 * card.
 *
 * 'Start an organization' asks 'What will this organization do with money?' with six tiles. The
 * choice is one row of organization_money_tiles. The Finish card of the organization reads the
 * chosen tiles: each one opens the page where that work is done, and the card shows whether the
 * organization has a community wallet. Only a person who manages the organization reads or
 * changes it (the caller checks AssetOwners::manages). This is the game economy inside the app.
 * Nothing here moves real money.
 */
class OrgMoneyTiles
{
    /** The tiles, in the order the card shows them. 'none' is the answer 'none yet'. */
    public const TILES = ['dues', 'jobs', 'sell', 'shares', 'outside', 'none'];

    public const TABLE = 'organization_money_tiles';

    public function __construct(
        private readonly ResidentWalletService $wallets,
        private readonly AccountService $accounts,
    ) {}

    public function ready(): bool
    {
        return (bool) rescue(fn () => Schema::hasTable(self::TABLE), false, false);
    }

    /** The tiles an organization chose. 'none' alone clears the others. */
    public function chosen(string $organizationId): array
    {
        if (! $this->ready()) {
            return [];
        }
        $raw = DB::table(self::TABLE)->where('organization_id', $organizationId)->value('tiles');
        $list = is_string($raw) ? json_decode($raw, true) : null;

        return array_values(array_intersect(self::TILES, array_map('strval', (array) ($list ?? []))));
    }

    /** Saves the choice. Returns false when the box cannot store it yet. */
    public function choose(string $organizationId, array $tiles, ?string $by): bool
    {
        if (! $this->ready()) {
            return false;
        }
        $tiles = array_values(array_intersect(self::TILES, array_map('strval', $tiles)));
        if (in_array('none', $tiles, true)) {
            $tiles = ['none'];
        }
        $values = ['tiles' => json_encode($tiles), 'chosen_by' => $by, 'updated_at' => now()];
        if (DB::table(self::TABLE)->where('organization_id', $organizationId)->exists()) {
            DB::table(self::TABLE)->where('organization_id', $organizationId)->update($values);
        } else {
            DB::table(self::TABLE)->insert($values + ['organization_id' => $organizationId, 'created_at' => now()]);
        }

        return true;
    }

    /**
     * The Finish card of one organization: each money tile with whether it was chosen and the page
     * that opens it, and the state of the organization's community wallet.
     *
     * @return array{organization: string, tiles: list<array{id: string, chosen: bool, href: string}>, chosen_any: bool, none_yet: bool, wallet: string}
     */
    public function card(string $organizationId): array
    {
        $chosen = $this->chosen($organizationId);
        $tiles = [];
        foreach (self::TILES as $id) {
            if ($id === 'none') {
                continue;
            }
            $tiles[] = ['id' => $id, 'chosen' => in_array($id, $chosen, true), 'href' => $this->href($id, $organizationId)];
        }

        return [
            'organization' => $organizationId,
            'tiles' => $tiles,
            'chosen_any' => array_diff($chosen, ['none']) !== [],
            'none_yet' => $chosen === ['none'],
            'wallet' => $this->wallet($organizationId),
        ];
    }

    /** 'open', 'not_open' or 'no_money'. */
    private function wallet(string $organizationId): string
    {
        $currency = rescue(fn () => Schema::hasTable('currencies') ? $this->wallets->currency() : null, null, false);
        if ($currency === null) {
            return WalletState::NO_MONEY;
        }
        $open = rescue(fn () => $this->accounts->accountIdFor('organizations', $organizationId, (string) $currency->id) !== null, false, false);

        return $open ? 'open' : 'not_open';
    }

    private function href(string $tile, string $organizationId): string
    {
        return match ($tile) {
            'jobs' => '/economy/work',
            'sell' => '/economy/market',
            'outside' => '/connections/payments',
            default => '/organizations/'.$organizationId.'/economy',
        };
    }
}
