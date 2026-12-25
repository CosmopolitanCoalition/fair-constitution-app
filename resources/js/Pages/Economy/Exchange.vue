<script setup>
/** Share resale uses the existing constitutional engine; ordinary assets trade in Market. */
import { Link, useForm, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import TradeTabs from '@/Components/Economy/TradeTabs.vue';
import { formatMoney } from '@/lib/money.js';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    currency: { type: Object, default: null },
    instruments: { type: Array, default: () => [] },
    /** Issued-equity register per stock org (named plane). */
    shares: { type: Array, default: () => [] },
    /** Market-health KPIs, account-clean; null pre-currency. */
    kpis: { type: Object, default: null },
    /** Settled instrument trades, newest first — real history, no ticker. */
    tape: { type: Array, default: () => [] },
    /** Wave 4 ②: open share sell-offers a buyer can take (F-IND-021). */
    offers: { type: Array, default: () => [] },
    /** The viewer's own holdings per stock org — what they can offer. */
    my_holdings: { type: Array, default: () => [] },
    my_id: { type: String, default: null },
    order_book: { type: Boolean, default: false },
    pagination: { type: Object, default: () => ({}) },
});

// F-IND-021 secondary trading, all through the engine door.
const buy = (offerId) => router.post(`/economy/shares/${offerId}/buy`, {}, { preserveScroll: true });
const cancel = (offerId) => router.post(`/economy/shares/${offerId}/cancel`, {}, { preserveScroll: true });

const sell = useForm({ organization_id: '', units: '', price_per_unit: '' });
const submitOffer = () => sell.post('/economy/shares/offer', {
    preserveScroll: true,
    onSuccess: () => { sell.units = ''; sell.price_per_unit = ''; },
});
</script>

<template>
    <div class="frame-page">
        <SpaceHead space="organizations" :title="t('c_economy.exchange.title', 'Shares')" :intro="t('c_economy.exchange.intro', 'Buy shares offered by other holders, or offer some of your own at a fixed price.')">
            <Link href="/organizations" class="btn btn--ghost btn--sm">{{ t('c_economy.exchange.find_org', 'Find an organization') }}</Link>
        </SpaceHead>
        <TradeTabs active="shares" />
        <p class="econ-note">{{ t('c_orgspace_trade.exchange_pointer') }} <Link href="/economy/market">{{ t('c_economy.exchange.the_market', 'the market') }}</Link>.</p>
        <EmptyState v-if="!currency" icon="info" :title="t('c_economy.exchange.no_currency_title', 'No currency yet')" :body="t('c_economy.exchange.no_currency_body', 'This world\'s root legislature hasn\'t defined one, so nothing prices or trades.')" />

        <div class="frame-grid ex-grid">
            <!-- ------------------------------------------- shares for sale -->
            <FrameCard :title="t('c_economy.exchange.shares_for_sale', 'Shares for sale')">
                <EmptyState v-if="!offers.length" icon="bar-chart" :title="t('c_orgspace_trade.no_shares_title')" :body="t('c_economy.exchange.none_for_sale', 'No shares are offered for sale right now. A holder lists some below; a buyer takes the whole offer at its fixed price. Money and units move together or not at all.')" />
                <ul v-else class="frame-list">
                    <li v-for="o in offers" :key="o.id" class="frame-row">
                        <span class="frame-row-main">
                            <Link :href="`/organizations/${o.org_id}/economy`" class="frame-row-t">{{ o.org_name }}</Link>
                            <span class="frame-row-s">{{ t('c_economy.exchange.units_sold_by', { units: o.units, count: o.units, seller: o.seller }) }}</span>
                            <span v-if="o.is_cgc" class="frame-chip frame-chip--info ex-cgc"><Icon name="shield" size="sm" aria-hidden="true" />{{ t('c_orgspace_trade.cgc_same_terms') }}</span>
                        </span>
                        <span class="frame-row-end">
                            <span class="ex-price"><strong>{{ formatMoney(o.price_per_unit, currency) }}</strong> <span class="econ-note">{{ t('c_economy.exchange.per_unit', 'per unit') }}</span></span>
                            <button v-if="o.is_mine" type="button" class="btn btn--ghost btn--sm" @click="cancel(o.id)">{{ t('c_economy.exchange.withdraw', 'Withdraw') }}</button>
                            <button v-else-if="my_id" type="button" class="btn btn--primary btn--sm" @click="buy(o.id)">{{ t('c_economy.exchange.buy_all', { units: o.units }) }}</button>
                        </span>
                    </li>
                </ul>
                <nav v-if="pagination.previous || pagination.next" class="ex-pages" :aria-label="t('c_economy.exchange.offer_pages', 'Share offer pages')">
                    <Link v-if="pagination.previous" :href="pagination.previous">{{ t('c_economy.exchange.newer_offers', 'Newer offers') }}</Link>
                    <Link v-if="pagination.next" :href="pagination.next">{{ t('c_economy.exchange.older_offers', 'Older offers') }}</Link>
                </nav>
            </FrameCard>

            <!-- ------------------------------------------- offer your shares -->
            <FrameCard v-if="my_holdings.length" :title="t('c_economy.exchange.offer_your_shares', 'Offer your shares')">
                <p class="econ-note">{{ t('c_economy.exchange.offer_desc', 'You hold equity you can resell. List some at a fixed per-unit price; a buyer takes the whole offer. You cannot offer more than you hold.') }}</p>
                <form class="ex-offer" @submit.prevent="submitOffer">
                    <label>{{ t('c_economy.exchange.organization_label', 'Organization') }}
                        <select v-model="sell.organization_id" class="select" required>
                            <option value="" disabled>{{ t('c_economy.exchange.choose_holding', 'Choose a holding') }}</option>
                            <option v-for="h in my_holdings" :key="h.org_id" :value="h.org_id">
                                {{ t('c_economy.exchange.you_hold_option', { name: h.org_name, units: h.units }) }}
                            </option>
                        </select>
                    </label>
                    <label>{{ t('c_economy.exchange.units_label', 'Units') }}<input v-model="sell.units" class="field-input" type="text" inputmode="decimal" pattern="[0-9]{1,14}(\.[0-9]{1,6})?"
                        aria-describedby="share-quantity-hint share-quantity-error" :aria-invalid="sell.errors.units ? 'true' : undefined" required /></label>
                    <p id="share-quantity-hint" class="econ-note">{{ t('c_economy.exchange.quantity_hint', 'Enter a positive quantity with up to six decimal places.') }}</p>
                    <p id="share-quantity-error" class="ex-err">{{ sell.errors.units }}</p>
                    <label>{{ t('c_economy.exchange.price_per_unit_label', { symbol: currency?.symbol ?? t('c_economy.exchange.units_fallback', 'units') }) }}<input v-model="sell.price_per_unit" class="field-input" type="text" inputmode="decimal" pattern="[0-9]{1,18}(\.[0-9]{1,6})?"
                        aria-describedby="share-price-hint share-price-error" :aria-invalid="sell.errors.price_per_unit ? 'true' : undefined" required /></label>
                    <p id="share-price-hint" class="econ-note">{{ t('c_economy.exchange.price_hint', 'Enter a nonnegative price with up to six decimal places. Zero makes this a gift.') }}</p>
                    <p id="share-price-error" class="ex-err">{{ sell.errors.price_per_unit }}</p>
                    <div class="frame-card-foot"><button type="submit" class="btn btn--primary" :disabled="sell.processing || !sell.organization_id">{{ t('c_economy.exchange.offer_for_sale', 'Offer for sale') }}</button></div>
                    <p v-if="sell.errors.constitution" class="ex-err" role="alert">{{ sell.errors.constitution }}</p>
                </form>
            </FrameCard>
        </div>
    </div>
</template>

<style scoped>
.ex-grid { grid-template-columns: repeat(auto-fill, minmax(min(100%, 26rem), 1fr)); }
.econ-note { margin: 0; font-size: var(--text-sm); color: var(--gov-fg-muted); overflow-wrap: anywhere; }
.ex-cgc { align-self: flex-start; margin-block-start: var(--space-1); }
.ex-price { white-space: nowrap; }
.ex-pages { display: flex; flex-wrap: wrap; gap: var(--space-3); margin-block-start: var(--space-3); }
.ex-pages a { display: inline-flex; align-items: center; min-block-size: var(--frame-target, 2.75rem); padding: var(--space-1) var(--space-3); }
.ex-offer { display: flex; flex-direction: column; gap: var(--space-2); margin-block-start: var(--space-3); }
.ex-offer label { display: flex; flex-direction: column; gap: var(--space-1); }
.ex-err { margin: 0; color: var(--status-danger-fg, var(--gov-danger)); font-size: var(--text-sm); }
.ex-err:empty { display: none; }
a:focus-visible, button:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: 2px; }
</style>
