<script setup>
/**
 * Economy/OrgSettings — an organization's own economic control panel
 * (design contract: mockups/v3/economy/org-settings.html; Design Round 2 ②).
 *
 * PIECE 1 — DUES. Dues are a membership subscription obligation: NOT a tax,
 * NOT a share system. The org publishes a dues POLICY (amount + period); a
 * member's obligation derives from active membership + that policy; a payment
 * is an ordinary transfer (F-IND-023, kind='dues') from the member's own
 * wallet. There is no dues engine and no scheduler. ABSENCE IS HONEST — an
 * org that has set no amount charges no dues, and this page says exactly that.
 * A due can never gate a civic right: it is voluntary, and a lapse ends
 * membership without withholding any right (Art. I · Art. II §8).
 *
 * Dues use F-ORG-001 and share issuance uses F-ORG-008. Their current
 * handlers require the exact agent; private ledger access also includes
 * seated board members. Recipient searches and ownership pages load alone.
 */
import { computed, ref, watch } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { router, useForm, usePage, useRemember } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import HistoryPager from '@/Components/Ui/HistoryPager.vue';
import Icon from '@/Components/Ui/Icon.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import OrganizationNav from '@/Components/Organizations/OrganizationNav.vue';
import SelectionIdentity from '@/Components/Ui/SelectionIdentity.vue';
import { formatMoney, formatQuantity, formatCount, formatWhen as formatWhenRaw, shortId } from '@/lib/money.js';
import { tail } from '@/lib/joinText.js';

defineOptions({ layout: AppShellV2 });
const { t, te, locale } = useI18n();
/* A stored state word in plain words: a catalogue word when one exists, else the word with spaces. Never a raw code. */
const plain = (group, v) => {
    if (v === null || v === undefined || v === '') return noneWord();
    const key = 'c_orgspace_gov.' + group + '_' + v;
    if (typeof te === 'function' && te(key)) return t(key);
    const s = String(v).replaceAll('_', ' ');
    return s.charAt(0).toUpperCase() + s.slice(1);
};
const formatWhen = (iso) => formatWhenRaw(iso, locale.value);

const props = defineProps({
    surface: { type: Object, required: true },
    currency: { type: Object, default: null },
    org: { type: Object, required: true },
    can_steer: { type: Boolean, default: false },
    can_update_dues: { type: Boolean, default: false },
    can_issue_shares: { type: Boolean, default: false },
    compose: { type: Boolean, default: false },
    dues: { type: Object, required: true },
    shares: { type: Object, required: true },
    recipient_directory: { type: Object, default: () => ({ query: '', type: 'users', candidates: [], searched: false, previous: null, next: null }) },
    /** The org's own ledger (money plane — counterparties are accounts). */
    ledger: { type: Object, default: () => ({ has_account: false, balance: '0.000000', movements: [] }) },
    /** Levies filed (Art. V §4); [] when the org has filed none. */
    taxes: { type: Array, default: () => [] },
    tax_pages: { type: Object, default: () => ({ previous: null, next: null }) },
    /** Fair-market conversions on the org's equity (named ownership plane). */
    conversions: { type: Array, default: () => [] },
    conversion_pages: { type: Object, default: () => ({ previous: null, next: null }) },
});

const settingsPath = `/organizations/${props.org.id}/settings`;

// Two independent dials, each a single-key F-ORG-001 'update_settings' filing
// — the same shape as the board-nomination-window dial. Seeded from the
// current policy so a save is an edit, not a reset.
const amountForm = useForm({ key: 'dues_amount', value: props.dues.amount ?? '' });
const periodForm = useForm({ key: 'dues_period_days', value: props.dues.period_days ?? '' });

const saveAmount = () => amountForm.post(settingsPath, { preserveScroll: true });
const savePeriod = () => periodForm.post(settingsPath, { preserveScroll: true });

const economyPath = `/organizations/${props.org.id}/economy`;
const page = usePage();
const draftKey = `share-issue:${page.props.auth?.user?.id ?? 'guest'}:${props.org.id}`;
const issueOpen = useRemember(ref(props.compose), `${draftKey}:open`);
const shareForm = useForm(draftKey, { holder_type: 'users', holder_id: '', units: '' });
const chosenName = useRemember(ref(''), `${draftKey}:holder`);
const chosenContext = useRemember(ref(null), `${draftKey}:holder-context`);
const chosenRecipient = computed(() => ({
    ...(chosenContext.value?.id === shareForm.holder_id && chosenContext.value?.type === shareForm.holder_type ? chosenContext.value : {}),
    id: shareForm.holder_id, type: shareForm.holder_type, name: chosenName.value || t('c_economy.org_settings.selected_recipient', 'Selected recipient'),
}));
const recipientQuery = ref(props.recipient_directory.query);
const recipientType = ref(props.recipient_directory.type);
const searching = ref(false);
const pagingShares = ref(false);
const searchError = ref('');
const sharePageError = ref('');
watch(() => props.recipient_directory.query, value => { recipientQuery.value = value; });
watch(() => props.recipient_directory.type, value => { recipientType.value = value; });
watch(() => props.recipient_directory.candidates, candidates => {
    const selected = candidates.find(person => person.id === shareForm.holder_id && person.type === shareForm.holder_type);
    if (selected) { chosenName.value = selected.name; chosenContext.value = { ...selected }; }
}, { immediate: true });

function searchOptions() {
    return {
        only: ['recipient_directory'], preserveState: true, preserveScroll: true,
        onStart: () => { searching.value = true; searchError.value = ''; },
        onFinish: () => { searching.value = false; },
        onError: errors => { searchError.value = Object.values(errors)[0] ?? t('c_economy.org_settings.search_failed', 'The search could not be completed.'); },
    };
}
function directoryUrl(keys, url = null, values = {}) {
    // Each partial directory owns only its query fields. Its returned links
    // may predate another list's navigation, so merge into the current URL.
    const current = new URL(page.url || economyPath, 'http://fixture.invalid');
    const target = url ? new URL(url, current) : null;
    for (const key of keys) {
        current.searchParams.delete(key);
        const value = target ? target.searchParams.get(key) : values[key];
        if (value !== null && value !== undefined) current.searchParams.set(key, value);
    }
    return economyPath + current.search + current.hash;
}
function searchRecipients(url = null) {
    if (searching.value) return;
    router.get(directoryUrl(['issue', 'recipient_q', 'recipient_type', 'recipient_cursor'], url,
        { issue: 1, recipient_q: recipientQuery.value.trim(), recipient_type: recipientType.value }), {}, searchOptions());
}
function chooseRecipient(person) {
    shareForm.holder_type = person.type;
    shareForm.holder_id = person.id;
    chosenName.value = person.name;
    chosenContext.value = { ...person };
    shareForm.clearErrors('holder_id', 'holder_type');
}
function clearRecipient() {
    shareForm.holder_id = '';
    chosenName.value = '';
    chosenContext.value = null;
}
function pageShares(url) {
    if (pagingShares.value) return;
    router.get(directoryUrl(['share_cursor'], url), {}, {
        only: ['shares'], preserveState: true, preserveScroll: true,
        onStart: () => { pagingShares.value = true; sharePageError.value = ''; },
        onFinish: () => { pagingShares.value = false; },
        onError: errors => { sharePageError.value = Object.values(errors)[0] ?? t('c_economy.org_settings.ownership_failed', 'The ownership records could not be loaded.'); },
    });
}
function issueShares() {
    shareForm.post(`/organizations/${props.org.id}/shares`, {
        preserveScroll: true,
        onSuccess: () => { shareForm.reset(); chosenName.value = ''; chosenContext.value = null; issueOpen.value = false; },
    });
}
</script>

<template>
    <div class="frame-page">
        <OrganizationNav :organization="org" current="finances" :intro="t('c_orgspace_gov.fin_intro')" />
        <p v-if="page.props.flash?.status" class="og-note og-note--ok" role="status"><Icon name="check" size="sm" />{{ page.props.flash.status }}</p>

        <div class="frame-grid">
            <!-- ------------------------------------------------------- dues -->
            <FrameCard :title="t('c_economy.org_settings.dues_title', 'Dues')">
                <dl v-if="dues.has_dues" class="og-stats">
                    <div><dt>{{ t('c_economy.org_settings.amount_label', 'Amount') }}</dt><dd class="og-stat-word">{{ formatMoney(dues.amount, currency) }}</dd></div>
                    <div><dt>{{ t('c_economy.org_settings.every_label', 'Every') }}</dt><dd class="og-stat-word"><template v-if="dues.period_days">{{ t('c_economy.org_settings.days_suffix', { count: formatCount(dues.period_days) }) }}</template><template v-else>{{ noneWord() }}</template></dd></div>
                </dl>
                <EmptyState v-else icon="info" :title="t('c_economy.org_settings.no_dues', 'This organization charges no dues.')" :body="can_update_dues ? t('c_orgspace_gov.dues_set_below') : ''" />

                <ul class="og-points">
                    <li><strong>{{ t('c_economy.org_settings.rail_optin_strong', 'Always opt-in.') }}</strong>{{ t('c_economy.org_settings.rail_optin_body', ' A member joins and leaves freely; if dues lapse the membership ends. No right is ever withheld.') }}</li>
                    <li><strong>{{ t('c_economy.org_settings.rail_gate_strong', 'Never a gate on a right.') }}</strong>{{ t('c_economy.org_settings.rail_gate_body', ' No due may attach to voting, candidacy, residency, or petitioning (Art. I · Art. II §8).') }}</li>
                    <li><strong>{{ t('c_economy.org_settings.rail_paid_strong', 'Paid by the member.') }}</strong>{{ t('c_economy.org_settings.rail_paid_body', ' Members make a dues payment each period. Payments are not automatic.') }}</li>
                </ul>

                <!-- The dials: only the people who may change dues see them. Everyone reads the policy above. -->
                <template v-if="can_update_dues">
                    <form class="og-dial" @submit.prevent="saveAmount">
                        <label for="dues-amount">{{ t('c_economy.org_settings.dues_amount_label', { symbol: currency?.symbol ?? t('c_economy.org_settings.units_fallback', 'units') }) }}</label>
                        <div class="og-dial-row">
                            <input id="dues-amount" v-model="amountForm.value" class="input" type="number" min="0" step="0.000001" inputmode="decimal" />
                            <button type="submit" class="btn btn--primary" :disabled="amountForm.processing">{{ amountForm.processing ? t('c_economy.org_settings.saving', 'Saving…') : t('c_economy.org_settings.save', 'Save') }}</button>
                        </div>
                        <p v-if="amountForm.errors.constitution" class="og-err" role="alert">{{ amountForm.errors.constitution }}</p>
                        <p v-if="amountForm.errors.value" class="og-err" role="alert">{{ amountForm.errors.value }}</p>
                    </form>
                    <form class="og-dial" @submit.prevent="savePeriod">
                        <label for="dues-period">{{ t('c_economy.org_settings.period_label', 'Period (days)') }}</label>
                        <div class="og-dial-row">
                            <input id="dues-period" v-model="periodForm.value" class="input" type="number" min="1" max="3650" step="1" inputmode="numeric" />
                            <button type="submit" class="btn btn--primary" :disabled="periodForm.processing">{{ periodForm.processing ? t('c_economy.org_settings.saving', 'Saving…') : t('c_economy.org_settings.save', 'Save') }}</button>
                        </div>
                        <p v-if="periodForm.errors.constitution" class="og-err" role="alert">{{ periodForm.errors.constitution }}</p>
                        <p v-if="periodForm.errors.value" class="og-err" role="alert">{{ periodForm.errors.value }}</p>
                    </form>
                    <p class="og-muted">{{ t('c_economy.org_settings.dues_changes_note', 'Changes are recorded in this organization\'s history. Set the amount to zero to charge no dues.') }}</p>
                </template>
                <p v-else class="og-muted">{{ t('c_orgspace_gov.dues_who_changes') }}</p>
            </FrameCard>

            <!-- ------------------------------------------------- org ledger -->
            <FrameCard :title="t('c_economy.org_settings.ledger_title', 'This organization\'s ledger')">
                <p class="og-muted og-first">{{ t('c_economy.org_settings.ledger_desc', 'Review the organization\'s balance and payment history. Other parties are identified by account to protect their financial privacy.') }}</p>
                <EmptyState v-if="ledger.restricted" icon="lock" :title="t('c_orgspace_gov.ledger_private_title')" :body="t('c_economy.org_settings.ledger_restricted', 'The wallet ledger and levies are visible to the organization\'s agent and its seated board.')" />
                <template v-if="ledger.has_account">
                    <dl class="og-stats">
                        <div><dt>{{ t('c_economy.org_settings.balance_label', 'Balance') }}</dt><dd class="og-stat-word">{{ formatMoney(ledger.balance, currency) }}</dd></div>
                        <div><dt>{{ t('c_economy.org_settings.movements_on_page', 'Movements on this page') }}</dt><dd class="og-stat-word">{{ formatCount(ledger.movements.length) }}</dd></div>
                    </dl>
                    <ul v-if="ledger.movements.length" class="frame-list">
                        <li v-for="m in ledger.movements" :key="m.id" class="frame-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ plain('kind', m.kind) }}</span>
                                <span class="frame-row-s">{{ formatWhen(m.at) }}<template v-if="m.counterparty_account_id"> · {{ t('c_orgspace_gov.other_account', { id: shortId(m.counterparty_account_id) }) }}</template></span>
                            </span>
                            <span class="frame-row-end">
                                <span class="frame-chip" :class="m.direction === 'out' ? 'frame-chip--warn' : 'frame-chip--ok'">
                                    <Icon :name="m.direction === 'out' ? 'arrow-up' : 'arrow-down'" size="sm" />{{ m.direction === 'out' ? t('c_economy.org_settings.dir_out', 'Out') : t('c_economy.org_settings.dir_in', 'In') }}
                                    {{ (m.direction === 'out' ? '−' : '+') + formatMoney(m.amount, currency) }}
                                </span>
                            </span>
                        </li>
                    </ul>
                    <p v-else class="og-muted">{{ t('c_economy.org_settings.no_movements', 'No movements on this page.') }}</p>
                    <HistoryPager cursor-key="transactions_cursor" :pages="ledger.pagination" :only="['ledger']" :first="economyPath" :label="t('c_economy.org_settings.org_payment_pages', 'Organization payment pages')" />
                </template>
                <EmptyState v-else-if="!ledger.restricted" icon="info" :title="t('c_orgspace_gov.no_account_title')" :body="t('c_economy.org_settings.no_account', 'This organization holds no economic account yet. It opens when the org first transacts.')" />
            </FrameCard>
        </div>

        <!-- ------------------------------------------------------ shares -->
        <FrameCard :title="t('c_economy.org_settings.shares_title', 'Shares')">
            <EmptyState v-if="!shares.issued" icon="bar-chart" :title="shares.issuable ? t('c_economy.org_settings.no_shares_issued', 'No shares issued yet.') : t('c_orgspace_gov.no_shares_kind')" :body="shares.issuable ? '' : shares.note" />
            <template v-else>
                <p class="og-muted og-first">{{ t('c_economy.org_settings.shares_entry_note', 'Each entry is one recorded ownership stake. A holder may have several entries.') }}</p>
                <ul v-if="shares.holders.length" class="frame-list">
                    <li v-for="h in shares.holders" :key="h.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ h.holder }}</span>
                            <span class="frame-row-s">{{ t('c_orgspace_gov.units_n', { n: formatQuantity(h.units) }) }}</span>
                        </span>
                        <span class="frame-row-end"><span class="frame-chip frame-chip--muted"><Icon name="bar-chart" size="sm" />{{ h.pct !== null ? h.pct + '%' : noneWord() }}</span></span>
                    </li>
                </ul>
                <p v-else class="og-muted">{{ t('c_economy.org_settings.no_ownership_entries', 'No ownership entries on this page. Return to the first page to refresh.') }}</p>
                <nav class="og-pages" :aria-label="t('c_economy.org_settings.ownership_pages', 'Ownership pages')" :aria-busy="pagingShares">
                    <button v-if="shares.previous" type="button" class="btn btn--ghost btn--sm" :disabled="pagingShares" @click="pageShares(shares.previous)">{{ t('c_economy.org_settings.previous', 'Previous') }}</button>
                    <button v-if="shares.next" type="button" class="btn btn--ghost btn--sm" :disabled="pagingShares" @click="pageShares(shares.next)">{{ t('c_economy.org_settings.next', 'Next') }}</button>
                    <button v-if="shares.previous || !shares.holders.length" type="button" class="btn btn--ghost btn--sm" :disabled="pagingShares" @click="pageShares(economyPath)">{{ t('c_economy.org_settings.first_page', 'First page') }}</button>
                    <span role="status" class="og-muted">{{ pagingShares ? t('c_economy.org_settings.loading_ownership', 'Loading ownership…') : t('c_economy.org_settings.entries_on_page', { count: shares.holders.length }) }}</span>
                </nav>
            </template>
            <p v-if="sharePageError" class="og-err" role="alert">{{ sharePageError }}</p>
            <p class="og-muted">
                {{ t('c_economy.org_settings.shares_note_before', 'An organization may issue equity') }} <strong>{{ t('c_economy.org_settings.shares_note_strong', 'shares') }}</strong>{{ tail(t('c_economy.org_settings.shares_note_after', 'never a currency (that is reserved to the most-encompassing jurisdiction, Art. V §5). Ownership is a public fact recorded by name; the money that changes hands when a share trades stays on the private wallet ledger.'), ',') }}
            </p>

            <div v-if="can_issue_shares" class="frame-card-foot">
                <button type="button" class="btn" :class="issueOpen ? 'btn--ghost' : 'btn--primary'" :aria-expanded="issueOpen" aria-controls="share-composer" @click="issueOpen = !issueOpen">
                    {{ issueOpen ? t('c_economy.org_settings.close_share_form', 'Close share form') : t('c_economy.org_settings.issue_shares', 'Issue shares') }}
                </button>
            </div>
            <div v-if="can_issue_shares && issueOpen" id="share-composer" class="og-composer">
                <h3>{{ t('c_economy.org_settings.issue_shares_heading', 'Issue shares') }}</h3>
                <p class="og-muted og-first">{{ t('c_economy.org_settings.issue_shares_note', 'Select a recipient and enter the new units. This adds public ownership and changes existing ownership percentages.') }}</p>
                <form class="og-form" @submit.prevent="searchRecipients()">
                    <label for="share-recipient-type">{{ t('c_economy.org_settings.recipient_type_label', 'Recipient type') }}</label>
                    <select id="share-recipient-type" v-model="recipientType" class="select">
                        <option value="users">{{ t('c_economy.org_settings.opt_person', 'Person') }}</option><option value="organizations">{{ t('c_economy.org_settings.opt_organization', 'Organization') }}</option>
                    </select>
                    <label for="share-recipient-query">{{ t('c_economy.org_settings.name_starts_with', 'Name starts with') }}</label>
                    <input id="share-recipient-query" v-model="recipientQuery" class="input" maxlength="120" autocomplete="off" />
                    <div><button type="submit" class="btn btn--ghost" :disabled="searching"><Icon name="search" size="sm" />{{ searching ? t('c_economy.org_settings.searching', 'Searching…') : t('c_economy.org_settings.search', 'Search') }}</button></div>
                </form>
                <div :aria-busy="searching">
                    <p v-if="searchError" class="og-err" role="alert">{{ searchError }}</p>
                    <p v-if="!recipient_directory.searched" class="og-muted">{{ t('c_economy.org_settings.search_by_name', 'Search by public name to select a person or organization.') }}</p>
                    <p v-else-if="!recipient_directory.candidates.length" class="og-muted" role="status">{{ t('c_economy.org_settings.no_recipients', 'No matching recipients on this page.') }}</p>
                    <ul v-if="recipient_directory.candidates.length" class="frame-list">
                        <li v-for="person in recipient_directory.candidates" :key="`${person.type}:${person.id}`" class="frame-row">
                            <span class="frame-row-main"><SelectionIdentity :person="person" /></span>
                            <span class="frame-row-end">
                                <button type="button" class="btn btn--ghost btn--sm" :disabled="shareForm.holder_id === person.id && shareForm.holder_type === person.type" :aria-label="t('c_economy.org_settings.select_person_aria', { name: person.name, id: person.id })" @click="chooseRecipient(person)">{{ t('c_economy.org_settings.select', 'Select') }}</button>
                            </span>
                        </li>
                    </ul>
                    <nav class="og-pages" :aria-label="t('c_economy.org_settings.recipient_pages', 'Recipient search pages')">
                        <button v-if="recipient_directory.previous" type="button" class="btn btn--ghost btn--sm" :disabled="searching" @click="searchRecipients(recipient_directory.previous)">{{ t('c_economy.org_settings.previous', 'Previous') }}</button>
                        <button v-if="recipient_directory.next" type="button" class="btn btn--ghost btn--sm" :disabled="searching" @click="searchRecipients(recipient_directory.next)">{{ t('c_economy.org_settings.next', 'Next') }}</button>
                    </nav>
                </div>
                <form class="og-form" @submit.prevent="issueShares">
                    <div v-if="shareForm.holder_id" class="selected-recipient"><div class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-s">{{ t('c_economy.org_settings.selected_recipient', 'Selected recipient') }}</span><SelectionIdentity :person="chosenRecipient" /></span>
                        <span class="frame-row-end"><button type="button" class="btn btn--ghost btn--sm" @click="clearRecipient">{{ t('c_economy.org_settings.change', 'Change') }}</button></span>
                    </div></div>
                    <label for="share-units">{{ t('c_economy.org_settings.new_share_units', 'New share units') }}</label>
                    <input id="share-units" v-model="shareForm.units" class="input" type="text" inputmode="decimal" maxlength="21" required pattern="[0-9]{1,14}(\.[0-9]{1,6})?" aria-describedby="share-units-help" />
                    <p id="share-units-help" class="og-muted">{{ t('c_economy.org_settings.share_units_help', 'A positive amount with up to six decimal places. This action does not collect payment.') }}</p>
                    <p v-for="(error, key) in shareForm.errors" :key="key" class="og-err" role="alert">{{ error }}</p>
                    <div><button type="submit" class="btn btn--primary" :disabled="!shareForm.holder_id || shareForm.processing">{{ shareForm.processing ? t('c_economy.org_settings.issuing', 'Issuing…') : t('c_economy.org_settings.issue_to_recipient', 'Issue shares to selected recipient') }}</button></div>
                </form>
            </div>
        </FrameCard>

        <div class="frame-grid">
            <!-- --------------------------------------------------- taxes -->
            <FrameCard :title="t('c_economy.org_settings.taxes_title', 'Taxes & levies')">
                <p class="og-muted og-first">{{ t('c_economy.org_settings.taxes_desc', 'What the organization has declared and been assessed under public revenue law (Art. V §4). How a levy is computed (its base and rate) is public.') }}</p>
                <ul v-if="taxes.length" class="frame-list">
                    <li v-for="tx in taxes" :key="tx.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ tx.stream ? plain('stream', tx.stream) : t('c_economy.org_settings.th_levy', 'Levy') }} · {{ tx.period }}</span>
                            <span class="frame-row-s">
                                <template v-if="tx.rate">{{ t('c_economy.org_settings.rate_on_base', { rate: tx.rate, base: tx.base }) }}<template v-if="tx.civic_exempt">{{ t('c_economy.org_settings.civic_exempt', ' · civic-exempt') }}</template> · </template>
                                {{ t('c_economy.org_settings.th_declared', 'Declared') }} {{ tx.declared !== null ? formatMoney(tx.declared, currency) : noneWord() }}
                                · {{ t('c_economy.org_settings.th_assessed', 'Assessed') }} {{ tx.assessed !== null ? formatMoney(tx.assessed, currency) : noneWord() }}
                            </span>
                        </span>
                        <span class="frame-row-end"><span class="frame-chip frame-chip--muted"><Icon name="file-text" size="sm" />{{ plain('status', tx.status) }}</span></span>
                    </li>
                </ul>
                <EmptyState v-else-if="ledger.restricted" icon="lock" :title="t('c_orgspace_gov.ledger_private_title')" :body="t('c_economy.org_settings.levies_restricted', 'Levy filings are visible to the organization\'s agent and its seated board.')" />
                <p v-else class="og-muted">{{ t('c_economy.org_settings.no_levy_filings', 'No levy filings on this page.') }}</p>
                <HistoryPager v-if="!ledger.restricted" cursor-key="taxes_cursor" :pages="tax_pages" :only="['taxes', 'tax_pages']" :first="economyPath" :label="t('c_economy.org_settings.levy_filing_pages', 'Levy filing pages')" />
            </FrameCard>

            <!-- ------------------------------------- fair-market / conversions -->
            <FrameCard :title="t('c_economy.org_settings.conversions_title', 'Fair-market & conversions')">
                <p class="og-muted og-first">{{ t('c_economy.org_settings.conversions_desc', 'When ownership changes form, the authorizing act records the minimum fair-market value and how it was calculated (Art. III §5). Those records appear here.') }}</p>
                <ul v-if="conversions.length" class="frame-list">
                    <li v-for="c in conversions" :key="c.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ plain('direction', c.direction) }}</span>
                            <span class="frame-row-s">
                                {{ t('c_economy.org_settings.th_via', 'Via') }} {{ plain('via', c.via) }}
                                · {{ t('c_economy.org_settings.th_fair_market_floor', 'Fair-market floor') }} {{ c.fair_market_floor !== null ? formatMoney(c.fair_market_floor, currency) : noneWord() }}
                                <template v-if="c.fair_market_basis"> · {{ c.fair_market_basis }}</template>
                            </span>
                        </span>
                        <span class="frame-row-end"><span class="frame-chip frame-chip--muted"><Icon name="file-text" size="sm" />{{ plain('status', c.status) }}</span></span>
                    </li>
                </ul>
                <p v-else class="og-muted">{{ t('c_economy.org_settings.no_conversions', 'No ownership conversions on this page.') }}</p>
                <HistoryPager cursor-key="conversions_cursor" :pages="conversion_pages" :only="['conversions', 'conversion_pages']" :first="economyPath" :label="t('c_economy.org_settings.conversion_pages', 'Ownership conversion pages')" />
            </FrameCard>
        </div>
    </div>
</template>

<style scoped>
.og-first { margin-block-start: 0; }
.og-muted { margin: var(--space-2) 0 0; color: var(--gov-fg-muted); font-size: var(--text-sm); overflow-wrap: anywhere; }
.og-err { margin: var(--space-1) 0 0; color: var(--status-danger-fg, var(--gov-fg)); font-weight: 600; }
.og-note { display: flex; align-items: flex-start; gap: var(--space-2); margin: 0; padding: var(--space-2) var(--space-3); border-radius: var(--radius-lg); border: 1px solid var(--status-success); background: color-mix(in oklch, var(--status-success) 14%, var(--gov-surface)); color: var(--status-success-fg, var(--gov-fg)); overflow-wrap: anywhere; }
.og-stats { display: flex; flex-wrap: wrap; gap: var(--space-3) var(--space-6, 2rem); margin: 0 0 var(--space-2); }
.og-stats > div { min-inline-size: 7rem; }
.og-stats dt { font-size: var(--text-sm); color: var(--gov-fg-muted); }
.og-stats dd { margin: 0; }
.og-stat-word { font-size: var(--text-xl); font-weight: 700; overflow-wrap: anywhere; }
.og-points { margin: var(--space-3) 0; padding-inline-start: var(--space-5); color: var(--gov-fg-muted); display: grid; gap: var(--space-1); }
.og-points strong { color: var(--gov-fg); }
.og-dial { display: grid; gap: var(--space-1); margin-block-start: var(--space-3); }
.og-dial label { font-size: var(--text-sm); color: var(--gov-fg-muted); }
.og-dial-row { display: flex; gap: var(--space-2); flex-wrap: wrap; }
.og-dial-row .input { flex: 1 1 8rem; min-inline-size: 0; }
.og-form { display: grid; gap: var(--space-2); margin-block-start: var(--space-3); max-inline-size: 36rem; }
.og-form .input, .og-form .select, .og-dial .input { min-block-size: var(--frame-target, 2.75rem); inline-size: 100%; }
.og-pages { display: flex; align-items: center; flex-wrap: wrap; gap: var(--space-2); margin-block: var(--space-3); }
.og-composer { margin-block-start: var(--space-3); padding: var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); background: var(--gov-surface-2, var(--gov-surface)); }
.og-composer h3 { margin: 0 0 var(--space-1); font-size: var(--text-base); }
.btn { min-block-size: var(--frame-target, 2.75rem); }
.btn:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: 2px; }
.frame-chip { white-space: normal; }
</style>
