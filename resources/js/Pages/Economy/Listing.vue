<script setup>
/**
 * Economy/Listing — one offer on the market (design contract:
 * mockups/v3/economy/listing-detail.html).
 *
 * Ordering and settling are live (F-IND-022). Both file through the
 * ConstitutionalEngine, so the page cannot make a sale the constitution would
 * refuse: an empty wallet comes back as a rejection carrying its citation.
 *
 * ONLY THE SELLER SETTLES. Accepting an order is the seller's act — a buyer
 * settling their own purchase would simply take the goods. The handler
 * refuses it outright; hiding the control here is courtesy, not the boundary.
 *
 * PRIVACY: `orders` is a COUNT, and the public page cannot list buyers even
 * if a designer later wants it to. The seller sees pending orders because
 * they must choose which to accept — and even there a buyer is an ACCOUNT.
 * Knowing which order to settle is not the same as being told who bought it.
 */
import { computed } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import TradeTabs from '@/Components/Economy/TradeTabs.vue';
import { tradeState } from '@/lib/tradeStates.js';
import { formatMoney, formatCount, formatQuantity, formatWhen as formatWhenRaw, shortId } from '@/lib/money.js';

defineOptions({ layout: AppShellV2 });
const { t, locale } = useI18n();
const formatWhen = (iso) => formatWhenRaw(iso, locale.value);

const props = defineProps({
    currency: { type: Object, default: null },
    listing: { type: Object, default: null },
    orders: { type: Number, default: 0 },
    can_order: { type: Boolean, default: false },
    is_seller: { type: Boolean, default: false },
    /** Seller-only, and buyers appear as accounts. [] for everyone else. */
    pending_orders: { type: Array, default: () => [] },
    pending_order_pages: { type: Object, default: () => ({ previous: null, next: null }) },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

const buy = useForm({});
const accept = useForm({});

function placeOrder() {
    buy.post(`/economy/market/${props.listing.id}/order`, { preserveScroll: true });
}

function settle(orderId) {
    accept.post(`/economy/orders/${orderId}/settle`, { preserveScroll: true });
}
const st = (code) => tradeState(code, t);
</script>

<template>
    <div class="frame-page">
        <SpaceHead space="organizations" :title="listing?.title || t('c_economy.listing.a_listing', 'A listing')" :intro="listing?.description || ''">
            <Link href="/economy/market?tab=offers" class="btn btn--ghost btn--sm">{{ t('c_economy.listing.back_label', 'For sale') }}</Link>
        </SpaceHead>
        <TradeTabs active="market" />
        <EmptyState v-if="!listing" icon="box" :title="t('c_economy.listing.no_longer_available', 'This listing is no longer available.')">
            <Link href="/economy/market" class="btn btn--primary btn--sm">{{ t('c_economy.home.marketAction', 'Open the market') }}</Link>
        </EmptyState>

        <template v-else>
            <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
            <Banner v-if="constitutionError" tone="emergency">{{ constitutionError }}</Banner>

            <div class="frame-grid">
                <FrameCard :title="t('c_economy.listing.whats_on_offer', 'What\'s on offer')">
                    <dl class="lst-facts">
                        <div><dt>{{ t('c_economy.listing.price_label', 'Price') }}</dt><dd class="frame-big">{{ formatMoney(listing.price, currency) }}</dd></div>
                        <div><dt>{{ t('c_economy.listing.quantity_label', 'Quantity') }}</dt><dd>{{ formatQuantity(listing.quantity) }}</dd></div>
                        <div><dt>{{ t('c_economy.listing.orders_placed_label', 'Orders placed') }}</dt><dd>{{ formatCount(orders) }}</dd></div>
                        <div><dt>{{ t('c_economy.listing.kind_label', 'Kind') }}</dt><dd>{{ listing.kind === 'service' ? t('c_economy.listing.a_service', 'A service') : t('c_economy.listing.a_thing', 'A thing') }}</dd></div>
                        <div v-if="listing.status"><dt>{{ t('c_economy.listing.status_label', 'Status') }}</dt><dd><span class="frame-chip" :class="'frame-chip--' + st(listing.status).tone"><Icon :name="st(listing.status).icon" size="sm" aria-hidden="true" />{{ st(listing.status).word }}</span></dd></div>
                        <div v-if="listing.asset"><dt>{{ t('c_economy.listing.item_label', 'Item') }}</dt><dd>{{ listing.asset.name }} ({{ listing.asset.kind === 'virtual' ? t('c_economy.listing.digital', 'digital') : t('c_economy.listing.physical', 'physical') }})</dd></div>
                        <div v-if="listing.seller_org">
                            <dt>{{ t('c_economy.listing.seller_label', 'Seller') }}</dt>
                            <dd>
                                <Link :href="`/organizations/${listing.seller_org.id}`" v-if="listing.seller_org.id">{{ listing.seller_org.name }}</Link><template v-else>{{ listing.seller_org.name }}</template>
                                <span v-if="listing.seller_org.is_cgc" class="frame-chip frame-chip--info lst-cgc"><Icon name="shield" size="sm" aria-hidden="true" />{{ t('c_economy.listing.common_good_corp', 'Common-good corporation') }}</span>
                            </dd>
                        </div>
                        <div v-else><dt>{{ t('c_economy.listing.seller_account_label', 'Seller\'s account') }}</dt><dd class="mono">{{ shortId(listing.seller_account_id) }}</dd></div>
                    </dl>
                    <p v-if="listing.seller_org" class="econ-note">
                        {{ t('c_economy.listing.org_trades', 'An organization trades under its own name — its listing is its public act.') }}
                        <template v-if="listing.seller_org.is_cgc"> {{ t('c_orgspace_trade.cgc_badge_note') }}</template>
                    </p>
                    <p v-else class="econ-note">{{ t('c_economy.listing.person_account_note', 'A person selling is shown as an account, not a name. Linking an account to a person is deliberately not something this page can do.') }}</p>
                </FrameCard>

                <FrameCard :title="t('c_economy.listing.buying_it', 'Buying it')">
                    <template v-if="can_order">
                        <p class="econ-note">{{ t('c_economy.listing.ordering_note', 'Ordering doesn\'t move anything on its own. The seller accepts, and then money and thing move together — both, or neither.') }}</p>
                        <div class="frame-card-foot">
                            <Btn variant="primary" :disabled="buy.processing" @click="placeOrder">
                                {{ buy.processing ? t('c_economy.listing.ordering', 'Ordering…') : t('c_economy.listing.order_for', { price: formatMoney(listing.price, currency) }) }}
                            </Btn>
                        </div>
                    </template>
                    <template v-else-if="is_seller">
                        <span class="frame-chip frame-chip--info"><Icon name="user" size="sm" aria-hidden="true" />{{ t('c_economy.listing.your_listing', 'Your listing') }}</span>
                        <p class="econ-note">{{ t('c_economy.listing.cant_order_own', 'You can\'t order your own goods.') }}</p>
                    </template>
                    <template v-else>
                        <span class="frame-chip frame-chip--muted"><Icon name="lock" size="sm" aria-hidden="true" />{{ t('c_economy.listing.not_available', 'Not available to you') }}</span>
                        <p class="econ-note">{{ t('c_economy.listing.listing_closed', 'This listing is closed, or you don\'t have a wallet in this currency yet.') }}</p>
                        <div class="frame-card-foot"><Link href="/economy/wallet" class="btn btn--ghost btn--sm">{{ t('c_economy.home.walletAction', 'Open my wallet') }}</Link></div>
                    </template>
                </FrameCard>

                <FrameCard v-if="is_seller" :title="t('c_economy.listing.orders_waiting', 'Orders waiting on you')">
                    <template v-if="pending_orders.length">
                        <ul class="frame-list">
                            <li v-for="o in pending_orders" :key="o.id" class="frame-row">
                                <span class="frame-row-main">
                                    <span class="frame-row-t mono">{{ shortId(o.buyer_account_id) }}</span>
                                    <span class="frame-row-s">{{ t('c_economy.listing.ordered_line', { quantity: formatQuantity(o.quantity), when: formatWhen(o.at) }) }}</span>
                                </span>
                                <span class="frame-row-end">
                                    <Btn variant="primary" size="sm" :disabled="accept.processing" @click="settle(o.id)">
                                        {{ accept.processing ? t('c_economy.listing.settling', 'Settling…') : t('c_economy.listing.accept_settle', 'Accept and settle') }}
                                    </Btn>
                                </span>
                            </li>
                        </ul>
                        <p class="econ-note">{{ t('c_economy.listing.buyers_accounts_note', 'Buyers are shown as accounts. You are told which order to accept, not who placed it. Settling moves the money and the thing in one transaction.') }}</p>
                    </template>
                    <p v-else class="econ-note">{{ t('c_economy.listing.no_pending_orders', 'No pending orders on this page.') }}</p>
                    <nav v-if="pending_order_pages.previous || pending_order_pages.next" class="lst-pages" :aria-label="t('c_economy.listing.pending_order_pages', 'Pending order pages')">
                        <Link v-if="pending_order_pages.previous" :href="pending_order_pages.previous" preserve-scroll rel="prev">{{ t('c_economy.listing.previous_orders', 'Previous orders') }}</Link>
                        <Link v-if="pending_order_pages.next" :href="pending_order_pages.next" preserve-scroll rel="next">{{ t('c_economy.listing.next_orders', 'Next orders') }}</Link>
                        <Link :href="`/economy/market/${listing.id}`" preserve-scroll>{{ t('c_economy.listing.first_page', 'First page') }}</Link>
                    </nav>
                </FrameCard>
            </div>
        </template>
    </div>
</template>

<style scoped>
.lst-facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 10rem), 1fr)); gap: var(--space-3); margin: 0 0 var(--space-3); }
.lst-facts dt { font-size: var(--text-sm); color: var(--gov-fg-muted); }
.lst-facts dd { margin: 0; font-weight: 600; overflow-wrap: anywhere; }
.lst-facts dd.frame-big { font-size: var(--text-2xl); }
.lst-cgc { margin-inline-start: var(--space-2); }
.lst-pages { display: flex; flex-wrap: wrap; gap: var(--space-2) var(--space-4); margin-block-start: var(--space-3); }
.lst-pages a { display: inline-flex; align-items: center; min-block-size: var(--frame-target, 2.75rem); padding: var(--space-1) var(--space-3); }
a:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: 2px; }
.mono { font-family: var(--font-mono, ui-monospace, monospace); overflow-wrap: anywhere; }
.econ-note { margin: var(--space-2) 0 0; font-size: var(--text-sm); color: var(--gov-fg-muted); overflow-wrap: anywhere; }
</style>
