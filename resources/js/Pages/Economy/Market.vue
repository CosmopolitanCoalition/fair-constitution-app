<script setup>
/**
 * Economy/Market — the open market (design contract:
 * mockups/v3/economy/marketplace.html, which absorbed requests.html as its
 * second tab).
 *
 * BOTH SIDES OF THE BOARD, deliberately: a market with only sellers is a
 * catalogue. Offers, work being sought, and neighbours asking for help all
 * live here.
 *
 * PRIVACY: the assistance list is filtered server-side — requests marked
 * private never cross the boundary, so this page cannot leak one by accident.
 *
 * OFFERING IS LIVE (F-IND-022). Listing files through the
 * ConstitutionalEngine — there is no market API — and a CGC trades here on
 * identical terms to private enterprise (Art. III §5). The badge is
 * informational; it is never a different rule.
 */
import { tail } from '@/lib/joinText.js';
import { computed, reactive, ref, watch } from 'vue';
import { Link, router, useForm, usePage, useRemember } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import TradeTabs from '@/Components/Economy/TradeTabs.vue';
import { tradeState } from '@/lib/tradeStates.js';
import { formatMoney, formatCount, formatQuantity } from '@/lib/money.js';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();

const props = defineProps({
    tab: { type: String, default: 'offers' },
    pagination: { type: Object, default: () => ({}) },
    currency: { type: Object, default: null },
    offers: { type: Array, default: () => [] },
    work: { type: Array, default: () => [] },
    assistance: { type: Array, default: () => [] },
    /** Things you hold that aren't already listed. [] for a guest. */
    my_assets: { type: Array, default: () => [] },
    asset_directory: { type: Object, default: () => ({ query: '', previous: null, next: null, available: false }) },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

// F-IND-022 (list). A service needs no asset; a good may point at something
// you registered. Either way the engine decides whether it is lawful.
const draftKey = `market-offer:${page.props.auth?.user?.id ?? 'guest'}:${props.currency?.id ?? 'none'}`;
const offer = useForm(draftKey, { title: '', kind: 'service', price: '', asset_id: '', description: '' });
const selectedAsset = useRemember(reactive({ id: '', name: '', kind: '', quantity: '' }), `${draftKey}:asset`);
const composer = useRemember(reactive({ open: new URLSearchParams((page.url ?? '').split('?')[1] ?? '').has('asset_picker') }), `${draftKey}:composer`);
const assetSearch = ref(props.asset_directory.query ?? '');
const assetSearching = ref(false);
const assetSearchError = ref('');
watch(() => props.asset_directory.query, query => { assetSearch.value = query ?? ''; });
watch(() => props.my_assets, assets => {
    const selected = assets.find(asset => asset.id === offer.asset_id);
    if (selected) Object.assign(selectedAsset, selected);
}, { immediate: true });

function chooseAsset(asset) {
    offer.asset_id = asset.id;
    Object.assign(selectedAsset, asset);
}
function clearAsset() {
    offer.asset_id = '';
    Object.assign(selectedAsset, { id: '', name: '', kind: '', quantity: '' });
}
const assetVisitOptions = () => ({
    only: ['my_assets', 'asset_directory'],
    preserveState: true,
    preserveScroll: true,
    onStart: () => { assetSearching.value = true; assetSearchError.value = ''; },
    onFinish: () => { assetSearching.value = false; },
    onError: errors => { assetSearchError.value = errors.asset_q ?? errors.asset_cursor ?? t('c_economy.market.search_failed', 'The item search could not be completed. Try again.'); },
});
function searchAssets() {
    const marketCursor = new URLSearchParams((page.url ?? '').split('?')[1] ?? '').get('cursor');
    router.get('/economy/market', {
        tab: 'offers', asset_picker: 1, asset_q: assetSearch.value.trim(),
        ...(marketCursor ? { cursor: marketCursor } : {}),
    }, assetVisitOptions());
}

function submitOffer() {
    offer.transform((d) => ({ ...d, asset_id: d.kind === 'good' && d.asset_id ? d.asset_id : null }))
        .post('/economy/market', {
            preserveScroll: true,
            onSuccess: () => { offer.reset(); clearAsset(); },
        });
}

/* Deep-linkable, matching the mockup's ?tab= contract. */
const TABS = computed(() => [
    { key: 'offers', label: t('c_economy.market.tab_offers', 'For sale') },
    { key: 'work', label: t('c_economy.market.tab_work', 'Work') },
    { key: 'assistance', label: t('c_economy.market.tab_assistance', 'Requests for help') },
]);

const tab = computed(() => props.tab);
const pageCount = computed(() => (props[tab.value] ?? []).length);
const st = (code) => tradeState(code, t);
/* The word of a state follows the thing it is about: a language with gender writes "Open" one way for an offer and
   another way for a job posting or a request for help. Each list reads the words of its own page. */
const workWord = (code) => (['open', 'filled', 'closed'].includes(code) ? t('c_economy.work.posting_' + code, st(code).word) : st(code).word);
const helpWord = (code) => (['open', 'matched', 'resolved', 'recorded', 'withdrawn', 'closed'].includes(code) ? t('c_economy.help.status_' + code, st(code).word) : st(code).word);
</script>

<template>
    <div class="frame-page">
        <SpaceHead space="organizations" :title="t('c_economy.market.title', 'Market & work')" :intro="t('c_economy.market.intro', 'Things and services for sale, work on offer, and neighbours asking for help: one board, open to everyone who lives here.')" />
        <TradeTabs active="market" />

        <EmptyState v-if="!currency" icon="info" :title="t('c_economy.market.no_currency_title', 'No currency yet')" :body="t('c_economy.market.no_currency_body', 'Nothing can be priced until this world\'s root legislature defines a currency.')" />

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency">{{ constitutionError }}</Banner>

        <details v-if="currency && tab === 'offers'" class="mkt-compose frame-card" :open="composer.open" @toggle="composer.open = $event.target.open">
            <summary>{{ t('c_economy.market.sell_summary', 'Sell a good or offer a service') }}</summary>
            <form class="mkt-form" @submit.prevent="submitOffer">
                <h2 class="mkt-form-title">{{ t('c_economy.market.offer_something', 'Offer something') }}</h2>
                <Field :label="t('c_economy.market.what_offering_label', 'What are you offering')" :error="offer.errors.title" required>
                    <template #control="{ id, invalid, describedBy }">
                        <input :id="id" v-model="offer.title" class="field-input" type="text"
                            :placeholder="t('c_economy.market.what_offering_placeholder', 'Two hours of carpentry')"
                            :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                    </template>
                </Field>

                <Field :label="t('c_economy.market.thing_or_service_label', 'A thing or a service')" :error="offer.errors.kind" required>
                    <template #control="{ id }">
                        <select :id="id" v-model="offer.kind" class="select">
                            <option value="service">{{ t('c_economy.market.opt_service', 'A service: my time or work') }}</option>
                            <option value="good">{{ t('c_economy.market.opt_good', 'A thing I hold') }}</option>
                        </select>
                    </template>
                </Field>

                <fieldset v-if="offer.kind === 'good'" class="mkt-asset-picker">
                    <legend>{{ t('c_economy.market.choose_item_legend', 'Choose a registered item') }}</legend>
                    <p v-if="offer.asset_id" class="mkt-selected-asset">
                        <span><strong>{{ t('c_economy.market.selected_prefix', { name: selectedAsset.name || t('c_economy.market.previously_selected_item', 'Previously selected item') }) }}</strong>
                            <span v-if="selectedAsset.quantity"> {{ t('c_economy.market.qty_held', { qty: formatQuantity(selectedAsset.quantity) }) }}</span>
                        </span>
                        <button type="button" class="btn btn--ghost btn--sm" @click="clearAsset">{{ t('c_economy.market.clear_selection', 'Clear selection') }}</button>
                    </p>
                    <p class="econ-note">{{ t('c_economy.market.goods_note', 'Goods must use an item you hold. Items with an open listing are excluded.') }}</p>
                    <p v-if="!asset_directory.available" class="econ-note">{{ t('c_economy.market.check_prefix', 'Check') }} <Link href="/economy/wallet">{{ t('c_economy.market.my_wallet', 'My wallet') }}</Link>{{ tail(t('c_economy.market.wallet_see_register', 'to see or register your items.')) }}</p>
                    <template v-else>
                        <label for="market-asset-search">{{ t('c_economy.market.find_item_label', 'Find an item by the beginning of its name') }}</label>
                        <div class="mkt-asset-search">
                            <input id="market-asset-search" v-model="assetSearch" class="field-input" type="search" maxlength="120" @keydown.enter.prevent="searchAssets" />
                            <button type="button" class="btn btn--ghost btn--sm" :disabled="assetSearching" @click="searchAssets">{{ assetSearching ? t('c_economy.market.searching', 'Searching…') : t('c_economy.market.search_items', 'Search items') }}</button>
                        </div>
                        <p v-if="assetSearchError" class="mkt-asset-error" role="alert">{{ assetSearchError }}</p>
                        <div :aria-busy="assetSearching">
                            <p v-if="!my_assets.length" class="econ-note" role="status">
                                {{ asset_directory.query ? t('c_economy.market.no_items_start', { query: asset_directory.query }) : t('c_economy.market.no_unlisted_items', 'No unlisted items are available.') }}
                                {{ t('c_economy.market.register_item_in', 'You can register an item in') }} <Link href="/economy/wallet">{{ t('c_economy.market.my_wallet', 'My wallet') }}</Link>.
                            </p>
                            <p v-else class="econ-note" role="status">{{ t('c_economy.market.available_items', { count: my_assets.length }) }}</p>
                            <label v-for="asset in my_assets" :key="asset.id" class="mkt-asset-option">
                                <input type="radio" name="market-asset" :value="asset.id" :checked="offer.asset_id === asset.id" @change="chooseAsset(asset)" />
                                <span>{{ asset.name }} · {{ asset.kind === 'virtual' ? t('c_economy.market.digital', 'Digital') : t('c_economy.market.physical', 'Physical') }} · {{ t('c_economy.market.held_suffix', { qty: formatQuantity(asset.quantity) }) }}</span>
                            </label>
                        </div>
                        <nav v-if="asset_directory.previous || asset_directory.next" class="mkt-pages" :aria-label="t('c_economy.market.available_item_pages', 'Available item pages')">
                            <Link v-if="asset_directory.previous" :href="asset_directory.previous" v-bind="assetVisitOptions()">{{ t('c_economy.market.previous_items', 'Previous items') }}</Link>
                            <Link v-if="asset_directory.next" :href="asset_directory.next" v-bind="assetVisitOptions()">{{ t('c_economy.market.more_items', 'More items') }}</Link>
                        </nav>
                    </template>
                    <p v-if="offer.errors.asset_id" class="mkt-asset-error" role="alert">{{ offer.errors.asset_id }}</p>
                </fieldset>

                <Field :label="t('c_economy.market.price_label', 'Price')" :error="offer.errors.price" required>
                    <template #control="{ id, invalid, describedBy }">
                        <input :id="id" v-model="offer.price" class="field-input" type="text"
                            inputmode="decimal" placeholder="0.00"
                            :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                    </template>
                </Field>

                <Field :label="t('c_economy.market.describe_label', 'Describe it (optional)')" :error="offer.errors.description">
                    <template #control="{ id, invalid, describedBy }">
                        <textarea :id="id" v-model="offer.description" class="field-input" rows="2"
                            :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                    </template>
                </Field>

                <div class="frame-card-foot">
                    <Btn type="submit" variant="primary" :disabled="offer.processing || (offer.kind === 'good' && !offer.asset_id)">
                        {{ offer.processing ? t('c_economy.market.listing_progress', 'Listing…') : t('c_economy.market.put_on_market', 'Put it on the market') }}
                    </Btn>
                </div>
            </form>
        </details>

        <nav class="frame-filters" :aria-label="t('c_economy.market.sections_nav', 'Market sections')">
            <Link
                v-for="mt in TABS"
                :key="mt.key"
                :href="`/economy/market?tab=${mt.key}`"
                :only="['offers', 'work', 'assistance', 'tab', 'pagination', 'my_assets', 'asset_directory']"
                preserve-state
                class="frame-fchip mkt-fchip"
                :aria-current="tab === mt.key ? 'page' : undefined"
            >
                <Icon v-if="tab === mt.key" name="check" size="sm" aria-hidden="true" />{{ mt.label }}
            </Link>
        </nav>
        <p class="econ-note" role="status" aria-live="polite">{{ t('c_economy.market.entries_on_page', { count: formatCount(pageCount) }) }}</p>

        <!-- ------------------------------------------------------ for sale -->
        <section v-if="tab === 'offers'" class="frame-card" :aria-label="t('c_economy.market.for_sale_section', 'Things and services for sale')">
            <EmptyState v-if="!offers.length" icon="box" :title="t('c_economy.market.nothing_for_sale', 'Nothing is for sale right now.')">
                <button v-if="currency" type="button" class="btn btn--primary btn--sm" @click="composer.open = true">{{ t('c_economy.market.sell_summary', 'Sell a good or offer a service') }}</button>
            </EmptyState>
            <ul v-else class="frame-list">
                <li v-for="o in offers" :key="o.id" class="frame-row">
                    <span class="frame-row-main">
                        <Link :href="`/economy/market/${o.id}`" class="frame-row-t">{{ o.title }}</Link>
                        <span v-if="o.description" class="frame-row-s">{{ o.description }}</span>
                        <span class="frame-row-s">
                            {{ o.kind === 'service' ? t('c_economy.market.kind_service', 'A service') : t('c_economy.market.kind_thing', 'A thing') }}
                            · {{ t('c_economy.market.quantity_meta', { qty: formatQuantity(o.quantity) }) }}
                            <template v-if="o.asset"> · {{ o.asset.kind === 'virtual' ? t('c_economy.market.digital_item', 'Digital item') : t('c_economy.market.physical_item', 'Physical item') }}</template>
                            <template v-if="o.seller_org"> · {{ t('c_economy.market.by_seller', { name: o.seller_org.name }) }}<template v-if="o.seller_org.is_cgc">{{ t('c_economy.market.common_good_suffix', ' · common-good') }}</template></template>
                        </span>
                    </span>
                    <span class="frame-row-end">
                        <strong class="mkt-price">{{ formatMoney(o.price, currency) }}</strong>
                        <span v-if="o.status" class="frame-chip" :class="'frame-chip--' + st(o.status).tone"><Icon :name="st(o.status).icon" size="sm" aria-hidden="true" />{{ st(o.status).word }}</span>
                        <Link :href="`/economy/market/${o.id}`" class="btn btn--ghost btn--sm">{{ t('c_orgspace_trade.open') }}</Link>
                    </span>
                </li>
            </ul>
        </section>

        <!-- ---------------------------------------------------------- work -->
        <section v-if="tab === 'work'" class="frame-card" :aria-label="t('c_economy.market.work_section', 'Work on offer')">
            <div class="frame-card-foot mkt-top-actions">
                <Link href="/economy/work" class="btn btn--ghost btn--sm">{{ t('c_economy.market.my_applications', 'My applications') }}</Link>
                <Link href="/economy/work?tab=hiring" class="btn btn--ghost btn--sm">{{ t('c_economy.market.hire_for_org', 'Hire for an organization') }}</Link>
            </div>
            <EmptyState v-if="!work.length" icon="briefcase" :title="t('c_economy.market.no_work', 'No work is being offered right now.')" :body="t('c_orgspace_trade.no_work_body')">
                <Link href="/economy/work?tab=hiring" class="btn btn--primary btn--sm">{{ t('c_economy.market.hire_for_org', 'Hire for an organization') }}</Link>
            </EmptyState>
            <ul v-else class="frame-list">
                <li v-for="w in work" :key="w.id" class="frame-row">
                    <span class="frame-row-main">
                        <Link :href="`/economy/requests/${w.id}`" class="frame-row-t">{{ w.title }}</Link>
                        <span v-if="w.terms" class="frame-row-s">{{ w.terms }}</span>
                        <span class="frame-row-s">{{ t('c_economy.market.applied_meta', { count: formatCount(w.applications) }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <strong v-if="w.rate" class="mkt-price">{{ formatMoney(w.rate, currency) }}</strong>
                        <span v-if="w.status" class="frame-chip" :class="'frame-chip--' + st(w.status).tone"><Icon :name="st(w.status).icon" size="sm" aria-hidden="true" />{{ workWord(w.status) }}</span>
                        <Link :href="`/economy/requests/${w.id}`" class="btn btn--ghost btn--sm">{{ t('c_economy.market.view_apply', 'View & apply') }}</Link>
                    </span>
                </li>
            </ul>
        </section>

        <!-- ---------------------------------------------------- assistance -->
        <section v-if="tab === 'assistance'" class="frame-card" :aria-label="t('c_economy.market.assistance_section', 'Requests for help')">
            <div class="frame-card-foot mkt-top-actions">
                <Link href="/economy/help" class="btn btn--ghost btn--sm">{{ t('c_economy.market.give_find_help', 'Give & find help') }}</Link>
                <Link href="/economy/help?tab=mine" class="btn btn--ghost btn--sm">{{ t('c_economy.market.my_requests', 'My requests') }}</Link>
            </div>
            <EmptyState v-if="!assistance.length" icon="users" :title="t('c_economy.market.nobody_asking', 'Nobody is asking for help right now.')">
                <Link href="/economy/help" class="btn btn--primary btn--sm">{{ t('c_economy.market.give_find_help', 'Give & find help') }}</Link>
            </EmptyState>
            <ul v-else class="frame-list">
                <li v-for="a in assistance" :key="a.id" class="frame-row">
                    <span class="frame-row-main">
                        <Link :href="`/economy/help/${a.id}`" class="frame-row-t">{{ a.title }}</Link>
                        <span v-if="a.need" class="frame-row-s">{{ a.need }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span v-if="a.status" class="frame-chip" :class="'frame-chip--' + st(a.status).tone"><Icon :name="st(a.status).icon" size="sm" aria-hidden="true" />{{ helpWord(a.status) }}</span>
                        <Link :href="`/economy/help/${a.id}`" class="btn btn--ghost btn--sm">{{ t('c_orgspace_trade.open') }}</Link>
                    </span>
                </li>
            </ul>
        </section>
        <nav v-if="pagination.previous || pagination.next" class="mkt-pages" :aria-label="t('c_economy.market.market_pages', 'Market pages')">
            <Link v-if="pagination.previous" :href="pagination.previous" :only="['offers', 'work', 'assistance', 'tab', 'pagination']" preserve-state rel="prev">{{ t('c_economy.market.previous_entries', 'Previous entries') }}</Link>
            <Link v-if="pagination.next" :href="pagination.next" :only="['offers', 'work', 'assistance', 'tab', 'pagination']" preserve-state rel="next">{{ t('c_economy.market.next_entries', 'Next entries') }}</Link>
        </nav>
    </div>
</template>

<style scoped>
.mkt-compose > summary { cursor: pointer; display: flex; align-items: center; min-block-size: var(--frame-target, 2.75rem); font-weight: 600; }
.mkt-compose > summary:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: 2px; }
.mkt-form { display: flex; flex-direction: column; gap: var(--space-3); margin-block-start: var(--space-3); }
.mkt-form-title { margin: 0; font-size: var(--text-lg); }
.mkt-asset-picker { min-inline-size: 0; margin: 0; border: 1px solid var(--gov-border); border-radius: var(--radius-lg); padding: var(--space-3); display: flex; flex-direction: column; gap: var(--space-2); }
.mkt-selected-asset, .mkt-asset-search { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2) var(--space-3); margin: 0; }
.mkt-selected-asset { padding: var(--space-3); border-radius: var(--radius-md); background: var(--gov-surface-2, var(--gov-surface)); overflow-wrap: anywhere; }
.mkt-asset-search .field-input { flex: 1; min-inline-size: min(100%, 12rem); }
.mkt-asset-option { display: flex; align-items: center; gap: var(--space-2); min-block-size: var(--frame-target, 2.75rem); overflow-wrap: anywhere; }
.mkt-asset-error { color: var(--status-danger-fg, var(--gov-danger)); font-size: var(--text-sm); margin: 0; }
.mkt-fchip { text-decoration: none; padding-inline-start: var(--space-3); }
.mkt-fchip[aria-current="page"] { background: color-mix(in oklch, var(--gov-primary) 35%, var(--gov-surface)); border-color: var(--gov-fg-muted); }
.mkt-fchip:focus-visible, .mkt-pages a:focus-visible, .frame-row a:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: 2px; }
.mkt-top-actions { margin-block: 0 var(--space-3); }
.mkt-price { white-space: nowrap; font-variant-numeric: tabular-nums; }
.mkt-pages { display: flex; flex-wrap: wrap; gap: var(--space-3); }
.mkt-pages a { display: inline-flex; align-items: center; min-block-size: var(--frame-target, 2.75rem); padding: var(--space-1) var(--space-4); border: 1px solid var(--gov-border-strong); border-radius: var(--radius-md); }
.frame-row-s { overflow-wrap: anywhere; }
.econ-note { margin: 0; font-size: var(--text-sm); color: var(--gov-fg-muted); overflow-wrap: anywhere; }
</style>
