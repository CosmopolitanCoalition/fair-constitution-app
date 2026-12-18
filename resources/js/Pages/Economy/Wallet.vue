<script setup>
/**
 * Economy/Wallet — your own money. Lane R1b drew it in the frame pattern of the Me space: cards,
 * rows with the amount at the row end, and chips with an icon and a word.
 *
 * PRIVATE BY CONSTRUCTION. This is the one economy surface that is nobody
 * else's business: the aggregate is public, an individual's balance is not.
 * Nothing here names a counterparty as a person — the contract carries account
 * ids only, and resolving an account back to a human is deliberately not
 * something any page can do.
 *
 * WRITABLE since F-IND-023 / F-IND-024. Both controls file through the
 * ConstitutionalEngine — there is no economy write API — so what the page can
 * do is exactly what the constitution permits, no more.
 *
 * A REFUSAL IS AN ANSWER, NOT AN ERROR. Sending more than you hold comes back
 * as a constitutional rejection carrying its citation, because the individual
 * economy has no overdraft. The page renders that message rather than
 * treating it as a failed request.
 */
import { computed, ref, watch } from 'vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import MePage from '@/Components/Me/MePage.vue';
import WorkTradeNav from '@/Components/Economy/WorkTradeNav.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import HistoryPager from '@/Components/Ui/HistoryPager.vue';
import { formatMoney, formatQuantity, formatWhen as formatWhenRaw, shortId } from '@/lib/money.js';

defineOptions({ layout: AppShellV2 });
const { t, locale } = useI18n();
const formatWhen = (iso) => formatWhenRaw(iso, locale.value);

const props = defineProps({
    currency: { type: Object, default: null },
    /** null when they have no wallet yet — a normal state, not an error. */
    account: { type: Object, default: null },
    can_open_wallet: { type: Boolean, default: false },
    transactions: { type: Array, default: () => [] },
    transaction_pages: { type: Object, default: () => ({ previous: null, next: null }) },
    receipts: { type: Array, default: () => [] },
    receipt_pages: { type: Object, default: () => ({ previous: null, next: null }) },
    /** Things you hold — physical and virtual alike, one flag apart. */
    assets: { type: Array, default: () => [] },
    asset_directory: { type: Object, default: () => ({ query: '', previous: null, next: null, available: false }) },
});

const page = usePage();
const openWallet = useForm({});
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);
const assetSearch = ref(props.asset_directory.query ?? '');
const assetSearching = ref(false);
const assetSearchError = ref('');
watch(() => props.asset_directory.query, query => { assetSearch.value = query ?? ''; });
const assetVisitOptions = () => ({
    only: ['assets', 'asset_directory'],
    preserveState: true,
    preserveScroll: true,
    onStart: () => { assetSearching.value = true; assetSearchError.value = ''; },
    onFinish: () => { assetSearching.value = false; },
    onError: errors => { assetSearchError.value = errors.asset_q ?? errors.asset_cursor ?? t('c_economy.wallet.search_failed', 'The item search could not be completed. Try again.'); },
});
function searchAssets() {
    router.get('/economy/wallet', { asset_q: assetSearch.value.trim() }, assetVisitOptions());
}

// F-IND-023. The recipient is an ACCOUNT — there is no person picker here and
// there must not be one: resolving an account to a human is deliberately
// outside what any page can do.
const send = useForm({ to_account_id: '', amount: '', memo: '' });

function submitSend() {
    send.post('/economy/transfer', {
        preserveScroll: true,
        onSuccess: () => send.reset(),
    });
}

// F-IND-024. `kind` is one flag: a hand-woven blanket and a map-maker's
// compass are the same kind of record, which is what lets one market carry
// both — and what the fantasy-map worlds are built on.
const make = useForm({ name: '', kind: 'physical', description: '', quantity: '1' });

function submitMake() {
    make.post('/economy/assets', {
        preserveScroll: true,
        onSuccess: () => make.reset(),
    });
}

// Lane R1b: words for the kind of a payment, the origin of an item and the state of the account.
// A value the page does not know reads as "Other", never as a raw code.
const TX_KINDS = ['transfer', 'order', 'stipend', 'levy', 'dues', 'grant', 'donation'];
const txKind = (kind) => t('c_me.wal_kind_' + (TX_KINDS.includes(kind) ? kind : 'other'));
const ORIGINS = ['local', 'imported', 'peer', 'union', 'border', 'split', 'catalogue'];
const originWord = (origin) => t('c_me.wal_origin_' + (ORIGINS.includes(origin) ? origin : 'other'));
const ACCOUNT_STATES = {
    open: ['frame-chip--ok', 'check', 'wal_state_open'],
    frozen: ['frame-chip--warn', 'lock', 'wal_state_frozen'],
    closed: ['frame-chip--muted', 'x', 'wal_state_closed'],
};
const accountState = computed(() => ACCOUNT_STATES[props.account?.status] ?? null);
const signed = (tx) => (tx.direction === 'out' ? '−' : '+') + formatMoney(tx.amount, props.currency);

// The full account number goes to the clipboard: the number someone else needs to send you money.
const copied = ref(false);
async function copyAccount() {
    try { await navigator.clipboard.writeText(String(props.account.id)); copied.value = true; setTimeout(() => { copied.value = false; }, 2500); } catch { copied.value = false; }
}
</script>

<template>
    <MePage :title="t('c_economy.wallet.title', 'My wallet')">
        <template #tabs><WorkTradeNav active="wallet" /></template>
        <template #intro>{{ t('c_me.wal_intro') }}</template>
        <template #actions v-if="account">
            <a href="#wal-send" class="btn btn--primary btn--sm"><Icon name="arrow-right" size="sm" />{{ t('c_economy.wallet.send_money', 'Send money') }}</a>
            <a href="#wal-make" class="btn btn--ghost btn--sm"><Icon name="plus" size="sm" />{{ t('c_economy.wallet.make_something', 'Make something') }}</a>
        </template>

        <p v-if="flashStatus" role="status" class="settings-notice">{{ flashStatus }}</p>
        <p v-if="constitutionError || openWallet.errors.wallet" role="alert" class="field-error"><Icon name="alert-triangle" size="sm" /> {{ constitutionError || openWallet.errors.wallet }}</p>

        <EmptyState v-if="!currency" icon="lock" :title="t('c_economy.wallet.no_currency_title', 'No currency yet')" :body="t('c_me.wal_no_currency_body')" />

        <EmptyState v-else-if="!account" icon="lock" :title="t('c_economy.wallet.no_wallet_title', 'You don\'t have a wallet yet')"
            :body="can_open_wallet ? t('c_economy.wallet.open_copy', 'Your residency is confirmed. Open your wallet to register things you own and offer them for sale.') : t('c_economy.wallet.confirm_copy', 'Confirm where you live to receive your wallet. No starting balance is needed to register an item.')">
            <Btn v-if="can_open_wallet" variant="primary" size="sm" :disabled="openWallet.processing" @click="openWallet.post('/economy/wallet/open', { preserveScroll: true })">
                {{ openWallet.processing ? t('c_economy.wallet.opening', 'Opening…') : t('c_economy.wallet.open', 'Open my wallet') }}
            </Btn>
            <Link v-else href="/civic/residency" class="btn btn--primary btn--sm"><Icon name="home" size="sm" />{{ t('c_economy.wallet.confirm_link', 'Confirm my residency') }}</Link>
        </EmptyState>

        <template v-else>
            <section class="frame-card" aria-labelledby="wal-balance">
                <div class="frame-card-head">
                    <span class="frame-mk sp-me" aria-hidden="true"><Icon name="lock" size="sm" /></span>
                    <h2 id="wal-balance">{{ t('c_economy.wallet.balance_title', 'Balance') }}</h2>
                    <span v-if="accountState" class="frame-chip" :class="accountState[0]"><Icon :name="accountState[1]" size="sm" />{{ t('c_me.' + accountState[2]) }}</span>
                </div>
                <p class="frame-big">{{ formatMoney(account.balance, currency) }}</p>
                <p class="frame-row-s">{{ t('c_economy.wallet.stat_available', 'Available') }}</p>
                <ul class="frame-list">
                    <li class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ t('c_me.wal_number_t') }}</span>
                            <span class="frame-row-s">{{ t('c_me.wal_number_s') }}</span>
                        </span>
                        <span class="frame-row-end">
                            <span class="wal-mono">{{ shortId(account.id) }}</span>
                            <Btn variant="ghost" size="sm" @click="copyAccount"><Icon :name="copied ? 'check' : 'copy'" size="sm" />{{ copied ? t('c_boxspace.copied') : t('c_me.wal_copy_number') }}</Btn>
                        </span>
                    </li>
                    <li class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ currency.name }} <template v-if="currency.symbol">({{ currency.symbol }})</template></span>
                            <span v-if="currency.subdivisions?.length" class="frame-row-s">{{ t('c_me.wal_divides', { parts: currency.subdivisions.map(s => s.name ?? s).join(' · ') }) }}</span>
                            <span v-else class="frame-row-s">{{ t('c_me.wal_no_parts') }}</span>
                            <span v-if="currency.worth_basis" class="frame-row-s">{{ t('c_economy.wallet.worth_basis', { name: currency.name, basis: currency.worth_basis }) }}</span>
                        </span>
                    </li>
                </ul>
            </section>

            <div class="frame-grid">
                <section class="frame-card" aria-labelledby="wal-send">
                    <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="arrow-right" size="sm" /></span><h2 id="wal-send">{{ t('c_economy.wallet.send_money', 'Send money') }}</h2></div>
                    <form class="me-form" @submit.prevent="submitSend">
                        <Field :label="t('c_me.wal_to_number')" :hint="t('c_me.wal_to_number_hint')" :error="send.errors.to_account_id" required>
                            <template #control="{ id, invalid, describedBy }">
                                <input :id="id" v-model="send.to_account_id" class="field-input wal-mono" type="text" autocomplete="off" autocapitalize="off" spellcheck="false"
                                    :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                            </template>
                        </Field>
                        <div class="me-form-pair">
                            <Field :label="t('c_economy.wallet.how_much_label', 'How much')" :error="send.errors.amount" required>
                                <template #control="{ id, invalid, describedBy }">
                                    <input :id="id" v-model="send.amount" class="field-input" type="text" inputmode="decimal" placeholder="0.00"
                                        :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                                </template>
                            </Field>
                            <Field :label="t('c_economy.wallet.note_label', 'Note (optional)')" :error="send.errors.memo">
                                <template #control="{ id, invalid, describedBy }">
                                    <input :id="id" v-model="send.memo" class="field-input" type="text"
                                        :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                                </template>
                            </Field>
                        </div>
                        <p class="frame-row-s">{{ t('c_me.wal_send_note') }}</p>
                        <div>
                            <Btn type="submit" variant="primary" :disabled="send.processing">
                                {{ send.processing ? t('c_economy.wallet.sending', 'Sending…') : t('c_economy.wallet.send', 'Send') }}
                            </Btn>
                        </div>
                    </form>
                </section>

                <section class="frame-card" aria-labelledby="wal-make">
                    <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="wal-make">{{ t('c_economy.wallet.make_something', 'Make something') }}</h2></div>
                    <form class="me-form" @submit.prevent="submitMake">
                        <Field :label="t('c_economy.wallet.what_is_it_label', 'What is it')" :error="make.errors.name" required>
                            <template #control="{ id, invalid, describedBy }">
                                <input :id="id" v-model="make.name" class="field-input" type="text"
                                    :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                            </template>
                        </Field>
                        <div class="me-form-pair">
                            <Field :label="t('c_economy.wallet.physical_or_digital_label', 'Physical or digital')" :error="make.errors.kind" required>
                                <template #control="{ id }">
                                    <select :id="id" v-model="make.kind" class="select">
                                        <option value="physical">{{ t('c_economy.wallet.opt_physical', 'A physical thing') }}</option>
                                        <option value="virtual">{{ t('c_economy.wallet.opt_digital', 'A digital thing') }}</option>
                                    </select>
                                </template>
                            </Field>
                            <Field :label="t('c_economy.wallet.how_many_label', 'How many')" :error="make.errors.quantity">
                                <template #control="{ id }">
                                    <input :id="id" v-model="make.quantity" class="field-input" type="text" inputmode="decimal" />
                                </template>
                            </Field>
                        </div>
                        <Field :label="t('c_economy.wallet.describe_label', 'Describe it (optional)')" :error="make.errors.description">
                            <template #control="{ id, invalid, describedBy }">
                                <textarea :id="id" v-model="make.description" class="field-input" rows="2"
                                    :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                            </template>
                        </Field>
                        <p class="frame-row-s">{{ t('c_me.wal_make_note') }}</p>
                        <div>
                            <Btn type="submit" variant="primary" :disabled="make.processing">
                                {{ make.processing ? t('c_economy.wallet.registering', 'Registering…') : t('c_economy.wallet.register_it', 'Register it') }}
                            </Btn>
                        </div>
                    </form>
                </section>
            </div>

            <section class="frame-card" aria-labelledby="wal-items">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="box" size="sm" /></span><h2 id="wal-items">{{ t('c_economy.wallet.things_you_hold', 'Things you hold') }}</h2></div>
                <form class="wal-search" role="search" @submit.prevent="searchAssets">
                    <Field :label="t('c_economy.wallet.find_item_label', 'Find an item by the beginning of its name')" :error="assetSearchError || null">
                        <template #control="{ id, describedBy }"><input :id="id" v-model="assetSearch" class="field-input" type="search" maxlength="120" :aria-describedby="describedBy" /></template>
                    </Field>
                    <Btn type="submit" variant="secondary" :disabled="assetSearching"><Icon name="search" size="sm" />{{ assetSearching ? t('c_economy.wallet.searching', 'Searching…') : t('c_economy.wallet.search_items', 'Search items') }}</Btn>
                </form>
                <template v-if="assets.length">
                    <p class="frame-row-s" role="status">{{ t('c_economy.wallet.items_on_page', { count: assets.length }) }}</p>
                    <ul class="frame-list" :aria-busy="assetSearching ? 'true' : 'false'" :aria-label="t('c_economy.wallet.caption_assets', 'Items in your account on this page, in name order')">
                        <li v-for="a in assets" :key="a.id" class="frame-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ a.name }}</span>
                                <span class="frame-row-s">{{ originWord(a.origin) }} · {{ t('c_economy.wallet.col_registered', 'Registered') }} {{ formatWhen(a.at) }}</span>
                            </span>
                            <span class="frame-row-end">
                                <span class="frame-chip"><Icon :name="a.kind === 'virtual' ? 'sparkles' : 'box'" size="sm" />{{ a.kind === 'virtual' ? t('c_economy.wallet.row_digital', 'Digital') : t('c_economy.wallet.row_physical', 'Physical') }}</span>
                                <span class="frame-chip frame-chip--muted">{{ t('c_me.wal_count', { n: formatQuantity(a.quantity) }) }}</span>
                            </span>
                        </li>
                    </ul>
                </template>
                <EmptyState v-else icon="box" :title="asset_directory.query ? t('c_economy.wallet.no_items_start', { query: asset_directory.query }) : t('c_economy.wallet.no_items_held', 'You are not holding any registered items.')" :body="asset_directory.query ? '' : t('c_me.wal_items_none_body')">
                    <a v-if="!asset_directory.query" href="#wal-make" class="btn btn--ghost btn--sm"><Icon name="plus" size="sm" />{{ t('c_economy.wallet.make_something', 'Make something') }}</a>
                </EmptyState>
                <nav v-if="asset_directory.previous || asset_directory.next" class="frame-card-foot" :aria-label="t('c_economy.wallet.item_pages', 'Your item pages')">
                    <Link v-if="asset_directory.previous" :href="asset_directory.previous" class="btn btn--ghost btn--sm" v-bind="assetVisitOptions()"><Icon name="chevron-left" size="sm" />{{ t('c_economy.wallet.previous_items', 'Previous items') }}</Link>
                    <Link v-if="asset_directory.next" :href="asset_directory.next" class="btn btn--ghost btn--sm" v-bind="assetVisitOptions()">{{ t('c_economy.wallet.more_items', 'More items') }}<Icon name="chevron-right" size="sm" /></Link>
                </nav>
            </section>

            <section class="frame-card" aria-labelledby="wal-activity">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="refresh-cw" size="sm" /></span><h2 id="wal-activity">{{ t('c_economy.wallet.activity_title', 'Activity') }}</h2></div>
                <ul v-if="transactions.length" class="frame-list" :aria-label="t('c_economy.wallet.caption_tx', 'Your transactions, newest first — 20 per page')">
                    <li v-for="tx in transactions" :key="tx.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ tx.memo || txKind(tx.kind) }}</span>
                            <span class="frame-row-s">{{ formatWhen(tx.at) }} · {{ txKind(tx.kind) }} · {{ t('c_me.wal_other_account', { n: shortId(tx.counterparty_account_id) }) }}</span>
                        </span>
                        <span class="frame-row-end">
                            <span class="frame-chip" :class="tx.direction === 'in' ? 'frame-chip--ok' : 'frame-chip--muted'"><Icon :name="tx.direction === 'in' ? 'arrow-down' : 'arrow-up'" size="sm" />{{ tx.direction === 'in' ? t('c_economy.wallet.row_in', 'In') : t('c_economy.wallet.row_out', 'Out') }}</span>
                            <strong class="wal-amount">{{ signed(tx) }}</strong>
                        </span>
                    </li>
                </ul>
                <EmptyState v-else icon="refresh-cw" :title="t('c_economy.wallet.no_transactions', 'No transactions on this page.')" :body="t('c_me.wal_tx_none_body')" />
                <HistoryPager cursor-key="transactions_cursor" :pages="transaction_pages" :only="['transactions', 'transaction_pages']" first="/economy/wallet" :label="t('c_economy.wallet.tx_history_label', 'Transaction history pages')" />
            </section>

            <section class="frame-card" aria-labelledby="wal-receipts">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="file-text" size="sm" /></span><h2 id="wal-receipts">{{ t('c_economy.wallet.receipts_title', 'Stipend receipts') }}</h2></div>
                <ul v-if="receipts.length" class="frame-list" :aria-label="t('c_economy.wallet.caption_receipts', 'Your recorded civic stipend payments')">
                    <li v-for="r in receipts" :key="r.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ formatWhen(r.at) }}</span>
                            <span class="frame-row-s">{{ t('c_economy.wallet.col_base', 'Base') }} {{ formatMoney(r.base, currency) }} · {{ t('c_economy.wallet.col_extra', 'Extra for serving') }} {{ formatMoney(r.bump, currency) }}</span>
                        </span>
                        <span class="frame-row-end"><strong class="wal-amount">{{ formatMoney(r.amount, currency) }}</strong></span>
                    </li>
                </ul>
                <EmptyState v-else icon="file-text" :title="t('c_economy.wallet.no_receipts', 'No stipend receipts on this page.')" :body="t('c_me.wal_receipts_none_body')" />
                <nav v-if="receipt_pages.previous || receipt_pages.next" class="frame-card-foot" :aria-label="t('c_economy.wallet.receipt_pages', 'Stipend receipt pages')">
                    <Link v-if="receipt_pages.previous" :href="receipt_pages.previous" class="btn btn--ghost btn--sm" :only="['receipts', 'receipt_pages']" preserve-state preserve-scroll rel="prev"><Icon name="chevron-left" size="sm" />{{ t('c_economy.wallet.previous_receipts', 'Previous receipts') }}</Link>
                    <Link v-if="receipt_pages.next" :href="receipt_pages.next" class="btn btn--ghost btn--sm" :only="['receipts', 'receipt_pages']" preserve-state preserve-scroll rel="next">{{ t('c_economy.wallet.next_receipts', 'Next receipts') }}<Icon name="chevron-right" size="sm" /></Link>
                </nav>
            </section>
        </template>
    </MePage>
</template>

<style scoped>
.wal-mono { font-family: var(--font-mono, ui-monospace, monospace); overflow-wrap: anywhere; }
.wal-amount { font-variant-numeric: tabular-nums; white-space: nowrap; }
.wal-search { display: flex; flex-wrap: wrap; gap: var(--space-2) var(--space-3); align-items: flex-end; margin-block-end: var(--space-3); }
.wal-search .field { flex: 1; min-inline-size: min(100%, 14rem); margin: 0; }
</style>
