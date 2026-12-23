<?php

namespace App\Services\Economy;

use App\Models\Economy\Currency;
use App\Models\Organization;
use App\Models\OrgMembership;
use App\Models\OrgOwnershipStake;
use App\Models\User;
use App\Services\Organizations\OrgOwnershipService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Wave 4 ② — secondary share trading: holder-to-holder equity RESALE on the
 * exchange (operator ruled IN, A; migration slot granted 2026-07-29).
 *
 * TWO PLANES, held apart the same way the whole economy holds them apart:
 *   - OWNERSHIP (who owns): a stake is a NAMED holder (Ruling B). A sale MOVES
 *     units from the seller's cap-table position to the buyer's, VIA_TRANSFER.
 *   - MONEY (what was paid): the cash leg is an ordinary account-scoped transfer
 *     (AccountService), pseudonymous, with no overdraft. The two are linked only
 *     by money_transfer_id on the offer row — the money never joins the named
 *     ownership record.
 *
 * A share is equity, never currency (Art. V §5); only a STOCK org has shares.
 * A REFUSAL IS AN ANSWER: selling more than you hold, or buying without funds,
 * comes back as a ConstitutionalViolation carrying its citation, and BOTH legs
 * roll back together (one DB transaction — underfunded means nothing moved).
 *
 * This service is the write core; F-IND-021 "Share Trade" is the engine door.
 * There is no second write API.
 */
class ShareTradeService
{
    public function __construct(
        private readonly AccountService $accounts,
        private readonly OrgOwnershipService $ownership,
    ) {}

    /**
     * Offer some of the seller's OWN equity in an org for sale at a fixed
     * per-unit price. The seller must be a STOCK org's shareholder and hold at
     * least the units offered right now (re-checked again at buy time).
     *
     * @return array{offer_id: string, units: string, price_per_unit: string}
     */
    public function offer(User $seller, string $organizationId, string|int|float $units, string $pricePerUnit): array
    {
        $units = OrgOwnershipService::normalizeUnits($units);
        if (bccomp($pricePerUnit, '0', 6) < 0) {
            throw new RuntimeException(__('A share price cannot be negative.'));
        }

        return DB::transaction(function () use ($seller, $organizationId, $units, $pricePerUnit) {
            // Reservation reads and insertion share the cap-table mutation lock.
            // Two offers must never both spend the same currently-unoffered units.
            $org = Organization::query()->whereKey($organizationId)->lockForUpdate()->first();
            if ($org === null) {
                throw new RuntimeException(__('Unknown organization.'));
            }
            if ($org->status === Organization::STATUS_DISSOLVED) {
                throw new RuntimeException(__('A dissolved organization has no shares to offer.'));
            }
            if (! Organization::hasShares($org->structure)) {
                throw new \App\Domain\Engine\ConstitutionalViolation(
                    __('Only a stock organization has shares to trade. Ownership elsewhere is by membership.'),
                    'Art. III §5'
                );
            }

            $held = $this->heldUnits($organizationId, (string) $seller->id);

            // Count the seller's OTHER open offers for this org: a holding backs a
            // sum of offers, not each one independently — otherwise a 100-unit
            // holder could list two 100-unit offers and, filled concurrently, mint
            // phantom equity. The buy path also locks + re-guards; this refuses the
            // over-listing at the source.
            $alreadyOffered = (string) DB::table('share_offers')
                ->where('organization_id', $organizationId)
                ->where('seller_holder_type', OrgOwnershipStake::HOLDER_USERS)
                ->where('seller_holder_id', (string) $seller->id)
                ->where('status', 'open')
                ->whereNull('deleted_at')
                ->sum('units');

            if (bccomp(bcadd($alreadyOffered, $units, 6), $held, 6) > 0) {
                throw new \App\Domain\Engine\ConstitutionalViolation(
                    __('You cannot offer more shares than you hold. Your open offers already cover them.'),
                    'Art. III §5'
                );
            }

            $currency = $this->rootCurrency();

            $id = (string) Str::uuid();
            DB::table('share_offers')->insert([
                'id'                 => $id,
                'organization_id'    => $organizationId,
                'seller_holder_type' => OrgOwnershipStake::HOLDER_USERS,
                'seller_holder_id'   => (string) $seller->id,
                'units'              => $units,
                'price_per_unit'     => $pricePerUnit,
                'currency_id'        => (string) $currency->id,
                'status'             => 'open',
                'created_at'         => now(),
                'updated_at'         => now(),
            ]);

            return [
                'offer_id'       => $id,
                'units'          => (string) $units,
                'price_per_unit' => (string) $pricePerUnit,
            ];
        });
    }

    /**
     * Buy an open offer. ONE transaction: pay the seller (no overdraft), move
     * the units (seller down, buyer up), settle the offer. Any failure rolls
     * back both legs — an underfunded buy moves nothing.
     *
     * @return array{offer_id: string, units: string, total: string, money_transfer_id: string}
     */
    public function buy(User $buyer, string $offerId): array
    {
        return DB::transaction(function () use ($buyer, $offerId) {
            // Lock the offer for the length of the settlement so two buyers
            // cannot both take the same shares.
            $offer = DB::table('share_offers')->where('id', $offerId)->lockForUpdate()->first();

            if ($offer === null) {
                throw new RuntimeException(__('Unknown share offer.'));
            }
            if ($offer->status !== 'open') {
                throw new \App\Domain\Engine\ConstitutionalViolation(
                    __('This share offer is no longer open.'),
                    'CGA Forms Catalog (F-IND-021)'
                );
            }
            if ((string) $offer->seller_holder_id === (string) $buyer->id) {
                throw new RuntimeException(__('You cannot buy your own share offer.'));
            }

            $sellerId   = (string) $offer->seller_holder_id;
            $orgId      = (string) $offer->organization_id;
            $units      = (string) $offer->units;
            $currencyId = (string) $offer->currency_id;
            $total      = bcmul((string) $offer->units, (string) $offer->price_per_unit, 6);

            // Ensure both wallets, then LOCK the contended rows BEFORE any guard,
            // in a consistent order (accounts before stakes) so concurrent buys
            // serialize without deadlock. Two races the offer-row lock does NOT
            // cover: the same buyer draining one wallet across two offers
            // (overdraft), and the same seller's units filling two offers at once
            // (phantom equity). Locking here makes both the sufficiency and the
            // holdings checks act on a state no concurrent buy can change under us.
            $buyerAccount  = (string) $this->accounts->open('users', (string) $buyer->id, $currencyId)->id;
            $sellerAccount = (string) $this->accounts->open('users', $sellerId, $currencyId)->id;
            DB::table('economic_accounts')->where('id', $buyerAccount)->lockForUpdate()->first();
            // Every cap-table writer takes the organization before its stake
            // rows. Taking it afterward would deadlock a trade against issuance.
            $org = Organization::query()->whereKey($orgId)->lockForUpdate()->firstOrFail();
            DB::table('org_ownership_stakes')
                ->where('organization_id', $orgId)
                ->where('holder_type', OrgOwnershipStake::HOLDER_USERS)
                ->where('holder_id', $sellerId)
                ->whereNull('ended_at')
                ->lockForUpdate()->get();

            // Re-check the org is STILL a stock enterprise — a restructure between
            // offer and buy must not let equity settle on an org that no longer
            // has shares.
            if (! Organization::hasShares($org->structure)) {
                throw new \App\Domain\Engine\ConstitutionalViolation(
                    __('Only a stock organization has shares to trade. This organization no longer does.'),
                    'Art. III §5'
                );
            }

            // With the seller's stakes now LOCKED, this read is authoritative: a
            // losing concurrent buy sees the reduced holding HERE and the whole
            // transaction (money leg included) rolls back. A HARD guard — never a
            // silent fall-through into an unconditional buyer stake.
            $held = $this->heldUnits($orgId, $sellerId);
            if (bccomp($held, $units, 6) < 0) {
                throw new \App\Domain\Engine\ConstitutionalViolation(
                    __('The seller no longer holds enough shares to honor this offer.'),
                    'Art. III §5'
                );
            }

            // MONEY leg (account plane). assertSufficient inside transfer()
            // refuses an overdraft; the buyer-account lock above makes that check
            // race-safe against the buyer's other concurrent buys.
            $entryGroup = bccomp($total, '0', 6) > 0
                ? $this->accounts->transfer(
                    $buyerAccount,
                    $sellerAccount,
                    $currencyId,
                    $total,
                    'share_trade',
                    'Secondary share purchase',
                )
                : null; // a zero-price gift still moves ownership, no money leg

            // OWNERSHIP leg (named plane, Ruling B). Consolidate the seller's open
            // stakes, reopen the remainder, open the buyer's — all VIA_TRANSFER.
            // NB: source_transfer_id on a stake FK-references org_transfers (the
            // restructuring instrument), NOT a money entry, so the stake carries
            // null; the money↔ownership link lives on share_offers.money_transfer_id.
            OrgOwnershipStake::query()
                ->where('organization_id', $orgId)
                ->where('holder_type', OrgOwnershipStake::HOLDER_USERS)
                ->where('holder_id', $sellerId)
                ->open()
                ->update(['ended_at' => now(), 'updated_at' => now()]);

            $remainder = bcsub($held, $units, 6);
            if (bccomp($remainder, '0', 6) > 0) {
                $this->ownership->openStake($org, OrgOwnershipStake::HOLDER_USERS, $sellerId, $remainder, OrgOwnershipStake::VIA_TRANSFER, null);
            } else {
                // Seller fully divested — recompute so the cap table drops them,
                // AND end their owner-class membership: a stake and its ownership
                // membership open together (OrgOwnershipService::openStake), so
                // they must close together, or a zero-share "owner" keeps a vote.
                $this->endOwnerMembership($org, $sellerId);
                $this->ownership->recomputePct((string) $org->id);
            }

            $this->ownership->openStake($org, OrgOwnershipStake::HOLDER_USERS, (string) $buyer->id, $units, OrgOwnershipStake::VIA_TRANSFER, null);

            DB::table('share_offers')->where('id', $offerId)->update([
                'status'            => 'filled',
                'buyer_holder_type' => OrgOwnershipStake::HOLDER_USERS,
                'buyer_holder_id'   => (string) $buyer->id,
                'money_transfer_id' => $entryGroup,
                'settled_at'        => now(),
                'updated_at'        => now(),
            ]);

            return [
                'offer_id'          => $offerId,
                'units'             => (string) $offer->units,
                'total'             => $total,
                'money_transfer_id' => (string) ($entryGroup ?? ''),
            ];
        });
    }

    /** Withdraw an open offer. Only its seller, only while open. */
    public function cancel(User $seller, string $offerId): array
    {
        return DB::transaction(function () use ($seller, $offerId) {
            // Lock the row: a cancel racing a concurrent buy must not stamp
            // 'cancelled' over an offer that just filled. The status-guarded
            // UPDATE is the backstop — it touches nothing unless still open.
            $offer = DB::table('share_offers')->where('id', $offerId)->lockForUpdate()->first();
            if ($offer === null) {
                throw new RuntimeException(__('Unknown share offer.'));
            }
            if ((string) $offer->seller_holder_id !== (string) $seller->id) {
                throw new \App\Domain\Engine\ConstitutionalViolation(
                    __('Only the seller may withdraw their own share offer.'),
                    'CGA Forms Catalog (F-IND-021)'
                );
            }
            if ($offer->status !== 'open') {
                throw new RuntimeException(__('Only an open offer can be withdrawn.'));
            }

            DB::table('share_offers')->where('id', $offerId)->where('status', 'open')->update([
                'status'     => 'cancelled',
                'updated_at' => now(),
            ]);

            return ['offer_id' => $offerId, 'status' => 'cancelled'];
        });
    }

    /**
     * End a fully-divested holder's owner-class membership. openStake opens the
     * membership together with the stake; selling every unit must close it too,
     * or a zero-share "owner" keeps a vote in the ownership class.
     */
    private function endOwnerMembership(Organization $org, string $holderId): void
    {
        $class = $org->membershipKind();
        if ($class === null) {
            return;
        }

        OrgMembership::query()
            ->where('organization_id', $org->id)
            ->where('user_id', $holderId)
            ->where('kind', $class)
            ->whereIn('status', [OrgMembership::STATUS_APPLIED, OrgMembership::STATUS_ACTIVE])
            ->whereNull('deleted_at')
            ->update([
                'status'     => OrgMembership::STATUS_ENDED,
                'ended_at'   => now(),
                'end_reason' => 'transferred', // ownership passed to the buyer
                'updated_at' => now(),
            ]);
    }

    /** The seller's total OPEN units in an org (stakes are fungible, summed). */
    private function heldUnits(string $organizationId, string $holderId): string
    {
        return (string) OrgOwnershipStake::query()
            ->where('organization_id', $organizationId)
            ->where('holder_type', OrgOwnershipStake::HOLDER_USERS)
            ->where('holder_id', $holderId)
            ->open()
            ->sum('units');
    }

    private function rootCurrency(): Currency
    {
        $rootId = DB::table('jurisdictions')->whereNull('parent_id')->whereNull('deleted_at')->value('id');

        $currency = $rootId === null
            ? null
            : Currency::query()->where('jurisdiction_id', $rootId)->whereNull('deleted_at')->first();

        if ($currency === null) {
            throw new RuntimeException(__('No currency exists to price a share trade.'));
        }

        return $currency;
    }
}
