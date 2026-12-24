<script setup>
import SortedRows from '@/Components/Ui/SortedRows.vue';
import SortTh from '@/Components/Ui/SortTh.vue';
import { vStackTable } from '@/lib/stackTable.js'; // lane F29-W3: the narrow form of the tables below
/**
 * Personal/Payments (lane pay-connections, W-0750): the Payments section of the connections area.
 *
 * The person picks a holder they act for: themselves, a household they head, an organization they
 * are the agent of, or the community when they run the node. For that holder they add payment
 * handles and choose who sees each one, connect their own payment provider, define pay buttons, and
 * read the payment reports. Money goes from the payer straight to the holder's own provider account.
 * The key fields are plain text fields. A key is sent once and is never shown again.
 *
 * Setup flow S8.4a, person step P10 (W-0787): with the prop `setup` this page is the part 'money',
 * one page with four cards: get paid in the outside world (the payment handles below), the
 * community wallet in one of three states, the market, and agreements. 'Take card payments' links
 * to the full page. The step saves through useSetupSubmit; in the rehearsal nothing is saved.
 */
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import WhoCanSee from '@/Components/Sharing/WhoCanSee.vue';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { useSetupSubmit } from '@/composables/useSetupSubmit';
import { Link } from '@inertiajs/vue3';
import Icon from '@/Components/Ui/Icon.vue';
import FlowStart from '@/Components/Flows/FlowStart.vue';
import OwnerChoice from '@/Components/Wizard/OwnerChoice.vue';
import QrCode from '@/Components/Sharing/QrCode.vue';
import CopyValue from '@/Components/Wizard/CopyValue.vue';
import SecretInput from '@/Components/Wizard/SecretInput.vue';

const props = defineProps({
    holders: Array,
    view: Object,
    // S8.4a: { wallet, wallet_href, home_href, market, agreements_href, card_payments_href, pay_lines }
    money: { type: Object, default: null },
    // App\Support\SetupRun::props, present when this page is setup step S8.4a.
    setup: { type: Object, default: null },
});
const { t } = useI18n();
const inSetup = computed(() => !!props.setup && !!props.money);
const rehearsal = computed(() => props.setup?.mode === 'rehearsal');
const step = useSetupSubmit(() => props.setup, t);
const wallet = computed(() => props.money?.wallet ?? null);
const openWallet = () => step.send({ open_wallet: true });
const goOn = () => step.send({});
const localeFmt = useLocaleFormat();
const state = ref(props.view);
const busy = ref(false), error = ref(''), notice = ref('');
const holderKey = h => `${h.type}:${h.id}`;
const picked = ref(holderKey(props.view.holder));
const holder = computed(() => state.value.holder);
const owner = () => ({ owner_type: holder.value.type, owner_id: holder.value.id });
const day = iso => { const d = new Date(iso); return !iso || Number.isNaN(d.getTime()) ? '' : localeFmt.date(d); };

async function call(path, method, data, done) {
    if (rehearsal.value) return false; // the rehearsal saves nothing
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/connections/payments${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ ...owner(), ...(data || {}) }) }, t);
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.pay_failed'));
        state.value = j;
        if (done) notice.value = done;
        return true;
    } catch (e) { error.value = e.message; return false; } finally { busy.value = false; }
}

async function pick() {
    const h = props.holders.find(x => holderKey(x) === picked.value);
    if (!h) return;
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const q = new URLSearchParams({ owner_type: h.type, owner_id: h.id });
        const r = await fetch(`/connections/payments/data?${q}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.pay_failed'));
        state.value = j;
        // Another holder has its own audiences and its own provider forms.
        handle.value = { kind: handle.value.kind, label: '', value: '', audience: j.audiences[0] };
        forms.value = {};
        checked.value = {};
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

/* Handles */
const handle = ref({ kind: 'payment_link', label: '', value: '', audience: state.value.audiences[0] });
async function addHandle() {
    if (await call('/handles', 'POST', handle.value, t('c_personal.pay_handle_added'))) {
        handle.value = { kind: handle.value.kind, label: '', value: '', audience: state.value.audiences[0] };
    }
}
const setAudience = (h, audience) => call(`/handles/${h.id}/audience`, 'POST', { audience }, t('c_personal.pay_saved'));
const removeHandle = h => { if (window.confirm(t('c_personal.pay_handle_remove_confirm', { name: h.label }))) call(`/handles/${h.id}`, 'DELETE', null, t('c_personal.pay_removed')); };

/* Lane R5: the holder is chosen as the owner of the wizard: one card per holder the person acts for. */
const OWNER_TYPE = { user: 'me', household: 'household', organization: 'organization', community: 'box' };
const ownerCards = computed(() => (props.holders || []).map(h => ({ type: OWNER_TYPE[h.type] ?? 'me', id: h.id, label: h.label, available: true, href: null, note: 'pay_' + h.type })));
const ownerKey = ref(`${OWNER_TYPE[props.view.holder.type] ?? 'me'}:${props.view.holder.id}`);
watch(ownerKey, (k) => {
    const h = (props.holders || []).find(x => `${OWNER_TYPE[x.type] ?? 'me'}:${x.id}` === k);
    if (h && holderKey(h) !== picked.value) { picked.value = holderKey(h); pick(); }
});

/* Provider accounts */
const accountOf = id => (state.value.accounts || []).find(a => a.provider === id) || null;
/* The state of one provider in words and a mark: both values saved, needs the signing value, not connected. */
const payState = p => (!accountOf(p.id) ? 'none' : accountOf(p.id).signing_set ? 'ok' : 'needs');
const PAY_WORD = { ok: 'c_boxspace.pay_state_ok', needs: 'c_boxspace.pay_state_needs', none: 'c_boxspace.pay_state_none' };
const payLook = p => ({ ok: ['check', 'ok'], needs: ['alert-triangle', 'warn'], none: ['minus', 'muted'] })[payState(p)];
const forms = ref({});
const formOf = p => (forms.value[p.id] ??= { key: '', signing: '', client_id: accountOf(p.id)?.client_id || '', mode: accountOf(p.id)?.mode || (p.modes[0] || ''), payer_names: !!accountOf(p.id)?.payer_names });
async function saveAccount(p) {
    const f = formOf(p);
    if (await call(`/accounts/${p.id}`, 'PUT', { key: f.key || null, signing: f.signing || null, client_id: f.client_id || null, mode: f.mode || null, payer_names: f.payer_names }, t('c_personal.pay_account_saved'))) {
        forms.value[p.id] = { ...f, key: '', signing: '' };
        checked.value = { ...checked.value, [p.id]: null }; // another key needs another check
    }
}
/* One read call to the provider with the stored key. The answer is one plain sentence. */
const checked = ref({});
async function checkAccount(p) {
    if (rehearsal.value) return;
    busy.value = true; error.value = '';
    const at = holderKey(holder.value);
    try {
        const r = await csrfFetch(`/connections/payments/accounts/${p.id}/check`, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(owner()) }, t);
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.pay_failed'));
        if (at === holderKey(holder.value)) checked.value = { ...checked.value, [p.id]: { ok: j.ok === true, message: j.message } };
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const removeAccount = a => { if (window.confirm(t('c_personal.pay_account_remove_confirm'))) call(`/accounts/${a.id}`, 'DELETE', null, t('c_personal.pay_removed')); };
const copied = ref('');
async function copy(text) {
    try { await navigator.clipboard.writeText(text); copied.value = text; } catch { copied.value = ''; }
}

/* Buttons */
const connected = computed(() => (state.value.providers || []).filter(p => accountOf(p.id)));
const button = ref({ provider: '', name: '', amount: '', currency: 'USD', interval: 'once', listed: true, gift: false, minimum: '', suggested: '' });
const buttonProvider = computed(() => (state.value.providers || []).find(p => p.id === (button.value.provider || connected.value[0]?.id)) || null);
async function addButton() {
    const b = { ...button.value, provider: button.value.provider || connected.value[0]?.id || '', amount: button.value.gift ? null : button.value.amount || null, kind: button.value.gift ? 'gift' : null, minimum: button.value.minimum || null, suggested: String(button.value.suggested).split(/[\s;]+/).filter(Boolean) };
    if (b.amount) { b.minimum = null; b.suggested = []; }
    delete b.gift;
    if (await call('/buttons', 'POST', b, t('c_personal.pay_button_added'))) button.value = { ...button.value, name: '', amount: '', minimum: '', suggested: '' };
}
const changeButton = (b, data) => call(`/buttons/${b.id}`, 'POST', data, t('c_personal.pay_saved'));
const removeButton = b => { if (window.confirm(t('c_personal.pay_button_remove_confirm', { name: b.name }))) call(`/buttons/${b.id}`, 'DELETE', null, t('c_personal.pay_removed')); };
const payAddress = b => `${window.location.origin}${b.pay_url}`;
</script>

<template>
    <MePage settings :title="inSetup ? t('c_setuppersonal.money_title') : t('c_personal.pay_title')">
        <template #intro>{{ inSetup ? t('c_setuppersonal.money_intro') : t('c_personal.pay_intro') }}</template>
        <p class="settings-notice">{{ t('c_personal.pay_straight_note') }}</p>
        <FlowStart v-if="!inSetup" surface="connections.payments" flow="take-payments" :label="t('c_flow_keys.tp_launch')" />
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="step.error.value" role="alert" class="settings-notice settings-notice--error">{{ step.error.value }}</p>

        <section v-if="!inSetup && holders.length > 1" class="wz-card" aria-labelledby="pay-holder">
            <h2 id="pay-holder">{{ t('c_personal.pay_holder') }}</h2>
            <OwnerChoice v-model="ownerKey" :owners="ownerCards" :label="t('c_personal.pay_holder')" />
        </section>

        <!-- Payment handles -->
        <section class="app-setting-card" aria-labelledby="pay-handles">
            <h2 id="pay-handles">{{ inSetup ? t('c_setuppersonal.money_outside_title') : t('c_personal.pay_handles_title') }}</h2>
            <p>{{ t('c_personal.pay_handles_body') }}</p>
            <ul v-if="state.handles.length">
                <li v-for="h in state.handles" :key="h.id">
                    <strong>{{ h.label }}</strong> ({{ t(`c_personal.pay_kind_${h.kind}`) }}): {{ h.text }}
                    <WhoCanSee v-if="holder.type === 'user'" kind="payment_handle" :id="h.id" />
                    <Field v-else :label="t('c_personal.pay_audience')">
                        <template #control="{ id }">
                            <select :id="id" class="field-input" :value="h.audience" :disabled="busy" @change="e => setAudience(h, e.target.value)">
                                <option v-for="a in state.audiences" :key="a" :value="a">{{ t(`c_personal.pay_audience_${a}`) }}</option>
                            </select>
                        </template>
                    </Field>
                    <Btn variant="ghost" :disabled="busy" @click="removeHandle(h)">{{ t('c_personal.pay_remove') }}</Btn>
                </li>
            </ul>
            <p v-else class="muted">{{ t('c_personal.pay_handles_none') }}</p>
            <form class="stack" @submit.prevent="addHandle">
                <Field :label="t('c_personal.pay_handle_kind')">
                    <template #control="{ id }">
                        <select :id="id" v-model="handle.kind" class="field-input">
                            <option v-for="k in state.kinds" :key="k" :value="k">{{ t(`c_personal.pay_kind_${k}`) }}</option>
                        </select>
                    </template>
                </Field>
                <Field :label="t('c_personal.pay_handle_label')">
                    <template #control="{ id }"><input :id="id" v-model="handle.label" class="field-input" maxlength="60" autocomplete="off"></template>
                </Field>
                <Field :label="t('c_personal.pay_handle_value')" :hint="t(`c_personal.pay_hint_${handle.kind}`)">
                    <template #control="{ id }"><input :id="id" v-model="handle.value" class="field-input" maxlength="300" autocomplete="off"></template>
                </Field>
                <Field :label="t('c_personal.pay_audience')">
                    <template #control="{ id }">
                        <select :id="id" v-model="handle.audience" class="field-input">
                            <option v-for="a in state.audiences" :key="a" :value="a">{{ t(`c_personal.pay_audience_${a}`) }}</option>
                        </select>
                    </template>
                </Field>
                <Btn type="submit" variant="primary" :disabled="busy || !handle.label || !handle.value">{{ t('c_personal.pay_handle_add') }}</Btn>
            </form>
        </section>

        <!-- S8.4a cards 2 to 4: the community wallet, the market, agreements. -->
        <template v-if="inSetup">
            <section class="app-setting-card" aria-labelledby="money-wallet">
                <h2 id="money-wallet">{{ t('c_setuppersonal.money_wallet_title') }}</h2>
                <template v-if="wallet.state === 'ready'">
                    <p v-if="wallet.open">{{ t('c_setuppersonal.money_wallet_open') }}</p>
                    <p v-else>{{ t('c_setuppersonal.money_wallet_ready') }}</p>
                    <div class="cluster">
                        <Link v-if="wallet.open" :href="money.wallet_href" class="btn btn--ghost">{{ t('c_setuppersonal.money_wallet_see') }}</Link>
                        <Btn v-else variant="primary" :disabled="step.busy.value" @click="openWallet">{{ t('c_setuppersonal.money_wallet_open_button') }}</Btn>
                    </div>
                </template>
                <template v-else-if="wallet.state === 'waiting'">
                    <p>{{ t('c_setuppersonal.money_wallet_waiting') }}</p>
                    <p v-if="wallet.days_left !== null">{{ t('c_setuppersonal.money_wallet_days_left', { n: wallet.days_left }, wallet.days_left) }}</p>
                    <p v-else><Link :href="money.home_href">{{ t('c_setuppersonal.money_wallet_find_home') }}</Link></p>
                </template>
                <p v-else>{{ t('c_setuppersonal.money_wallet_none') }}</p>
            </section>

            <section class="app-setting-card" aria-labelledby="money-market">
                <h2 id="money-market">{{ t('c_setuppersonal.money_market_title') }}</h2>
                <p>{{ t('c_setuppersonal.money_market_body') }}</p>
                <ul>
                    <li v-for="m in money.market" :key="m.href"><Link :href="m.href">{{ t(m.key) }}</Link></li>
                </ul>
            </section>

            <section class="app-setting-card" aria-labelledby="money-agreements">
                <h2 id="money-agreements">{{ t('c_setuppersonal.money_agreements_title') }}</h2>
                <p>{{ t('c_setuppersonal.money_agreements_body') }}</p>
                <p><Link :href="money.agreements_href">{{ t('c_setuppersonal.money_agreements_link') }}</Link></p>
            </section>

            <ul v-if="money.pay_lines.length" class="stack">
                <li v-for="line in money.pay_lines" :key="line.node"><Link :href="line.href">{{ t('c_setuppersonal.money_pay_on', { box: line.node }) }}</Link></li>
            </ul>
            <p><Link :href="money.card_payments_href">{{ t('c_setuppersonal.money_card_payments') }}</Link></p>

            <div class="cluster">
                <Link v-if="setup.back_url" :href="setup.back_url" class="btn btn--ghost">{{ t('c_setuppersonal.money_back') }}</Link>
                <Btn variant="primary" :disabled="step.busy.value" @click="goOn">{{ t('c_setuppersonal.money_continue') }}</Btn>
            </div>
        </template>

        <!-- The payment providers (lane R5): one wizard each. Open the provider's dashboard, enter the
             key, give the provider the notice address and its events, then enter the signing value. -->
        <section v-if="!inSetup" class="wz" aria-labelledby="pay-providers">
            <h2 id="pay-providers" class="settings-tiles-title">{{ t('c_personal.pay_providers_title') }}</h2>
            <p>{{ t('c_personal.pay_providers_body') }}</p>
            <section v-for="p in state.providers" :key="p.id" class="wz-card" :aria-labelledby="'pay-p-' + p.id">
                <div class="frame-card-head">
                    <h3 :id="'pay-p-' + p.id">{{ p.name }}</h3>
                    <span class="frame-chip" :class="'frame-chip--' + payLook(p)[1]"><Icon :name="payLook(p)[0]" size="sm" />{{ t(PAY_WORD[payState(p)]) }}</span>
                </div>
                <dl v-if="accountOf(p.id)" class="wz-facts">
                    <dt>{{ t('c_boxspace.wz_owned_by') }}</dt><dd>{{ holder.label }}</dd>
                    <dt>{{ t('c_personal.pay_mode') }}</dt><dd>{{ accountOf(p.id).mode ? t(`c_personal.pay_mode_${accountOf(p.id).mode}`) : '' }}</dd>
                    <dt>{{ t('c_boxspace.pay_key_ends') }}</dt><dd>{{ accountOf(p.id).key_hint || t('c_boxspace.pay_key_none') }}</dd>
                    <dt>{{ t('c_boxspace.pay_notices') }}</dt><dd>{{ !accountOf(p.id).signing_set ? t('c_personal.pay_signing_missing') : accountOf(p.id).notice_at ? t('c_personal.pay_notices_last', { when: day(accountOf(p.id).notice_at) }) : t('c_personal.pay_notices_none') }}</dd>
                </dl>
                <ol class="wz-steps-plain">
                    <li>
                        <h4>{{ t('c_boxspace.pay_s1_t', { name: p.name }) }}</h4>
                        <p>{{ t(`c_personal.pay_how_${p.id}`) }}</p>
                        <div class="wz-links">
                            <a v-if="p.console" class="btn btn--secondary" :href="p.console" target="_blank" rel="noopener noreferrer"><Icon name="external-link" size="sm" />{{ t('c_boxspace.wz_console', { name: p.name }) }}</a>
                            <a v-if="p.help" class="btn btn--ghost" :href="p.help" target="_blank" rel="noopener noreferrer"><Icon name="book-open" size="sm" />{{ t('c_personal.srp_guide') }}</a>
                        </div>
                    </li>
                    <li>
                        <h4>{{ t('c_boxspace.pay_s2_t') }}</h4>
                        <form class="wz-form" @submit.prevent="saveAccount(p)">
                            <Field v-if="p.client_id" :label="t('c_personal.pay_client_id')">
                                <template #control="{ id }"><input :id="id" v-model="formOf(p).client_id" class="field-input" autocomplete="off" spellcheck="false"></template>
                            </Field>
                            <Field v-if="p.modes.length" :label="t('c_personal.pay_mode')">
                                <template #control="{ id }">
                                    <select :id="id" v-model="formOf(p).mode" class="field-input">
                                        <option v-for="m in p.modes" :key="m" :value="m">{{ t(`c_personal.pay_mode_${m}`) }}</option>
                                    </select>
                                </template>
                            </Field>
                            <SecretInput v-model="formOf(p).key" :label="t(`c_personal.pay_key_${p.id}`)" :hint="accountOf(p.id) ? t('c_personal.pay_key_keep') : null" :name="`pay-key-${p.id}`" />
                            <CheckboxField v-model="formOf(p).payer_names">{{ t('c_personal.pay_payer_names') }}</CheckboxField>
                            <div class="wz-actions"><Btn type="submit" variant="primary" :disabled="busy">{{ accountOf(p.id) ? t('c_personal.pay_account_update') : t('c_personal.pay_account_connect') }}</Btn></div>
                        </form>
                    </li>
                    <li>
                        <h4>{{ t('c_boxspace.pay_s3_t', { name: p.name }) }}</h4>
                        <template v-if="accountOf(p.id)">
                            <CopyValue :label="t('c_boxspace.pay_notice_address')" :value="accountOf(p.id).notice_url" :hint="t('c_personal.pay_notice_address')" />
                            <!-- One event on each line: the search of the provider takes one name at a time. -->
                            <CopyValue v-for="(e, i) in p.events || []" :key="e" :label="t('c_boxspace.pay_events')" :value="e" :hint="i === 0 ? t('c_boxspace.pay_events_b') : ''" />
                        </template>
                        <p v-else class="frame-row-s">{{ t('c_boxspace.pay_s3_first') }}</p>
                    </li>
                    <li>
                        <h4>{{ t('c_boxspace.pay_s4_t') }}</h4>
                        <form v-if="accountOf(p.id)" class="wz-form" @submit.prevent="saveAccount(p)">
                            <SecretInput v-model="formOf(p).signing" :label="t(`c_personal.pay_signing_${p.id}`)" :hint="accountOf(p.id)?.signing_set ? t('c_personal.pay_key_keep') : null" :name="`pay-sign-${p.id}`" />
                            <div class="wz-actions"><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.pay_account_update') }}</Btn></div>
                        </form>
                        <p v-else class="frame-row-s">{{ t('c_boxspace.pay_s3_first') }}</p>
                    </li>
                    <li v-if="accountOf(p.id)">
                        <h4>{{ t('c_personal.pay_check_t') }}</h4>
                        <p>{{ t('c_personal.pay_check_b') }}</p>
                        <div class="wz-actions"><Btn variant="secondary" :disabled="busy" @click="checkAccount(p)">{{ t('c_personal.pay_check') }}</Btn></div>
                        <p v-if="checked[p.id]" role="status" class="settings-notice" :class="{ 'settings-notice--error': !checked[p.id].ok }">{{ checked[p.id].message }}</p>
                    </li>
                </ol>
                <p v-if="accountOf(p.id)?.running" class="settings-notice">{{ t('c_zq_connect.pay_running', { n: accountOf(p.id).running }) }}</p>
                <div v-if="accountOf(p.id)" class="wz-actions">
                    <span class="wz-grow"></span>
                    <Btn variant="danger" :disabled="busy" @click="removeAccount(accountOf(p.id))">{{ t('c_boxspace.wz_disconnect') }}</Btn>
                </div>
            </section>
        </section>

        <!-- Pay buttons -->
        <section v-if="!inSetup" class="app-setting-card" aria-labelledby="pay-buttons">
            <h2 id="pay-buttons">{{ t('c_personal.pay_buttons_title') }}</h2>
            <p>{{ t('c_personal.pay_buttons_body') }}</p>
            <ul v-if="state.buttons.length">
                <li v-for="b in state.buttons" :key="b.id">
                    <strong>{{ b.name }}</strong> <span v-if="b.kind === 'gift'" class="frame-chip">{{ t('c_personal.pay_kind_gift') }}</span>
                    <span class="muted"> {{ b.amount ? `${b.amount} ${b.currency}` : t('c_personal.pay_amount_open') }} · {{ t(`c_personal.pay_interval_${b.interval}`) }}</span>
                    <p><code>{{ payAddress(b) }}</code> <Btn variant="ghost" @click="copy(payAddress(b))">{{ copied === payAddress(b) ? t('c_personal.pay_copied') : t('c_personal.pay_copy') }}</Btn></p>
                    <details><summary>{{ t('c_personal.pay_qr') }}</summary><QrCode :value="payAddress(b)" :label="b.name" :show-text="false" /></details>
                    <CheckboxField :model-value="b.active" :disabled="busy" @update:model-value="v => changeButton(b, { active: v })">{{ t('c_personal.pay_button_active') }}</CheckboxField>
                    <CheckboxField :model-value="b.listed" :disabled="busy" @update:model-value="v => changeButton(b, { listed: v })">{{ t('c_personal.pay_button_listed') }}</CheckboxField>
                    <Btn variant="ghost" :disabled="busy" @click="removeButton(b)">{{ t('c_personal.pay_remove') }}</Btn>
                </li>
            </ul>
            <p v-else class="muted">{{ t('c_personal.pay_buttons_none') }}</p>
            <p v-if="!connected.length" class="muted">{{ t('c_personal.pay_buttons_need_account') }}</p>
            <form v-else class="stack" @submit.prevent="addButton">
                <Field v-if="connected.length > 1" :label="t('c_personal.pay_button_provider')">
                    <template #control="{ id }">
                        <select :id="id" v-model="button.provider" class="field-input">
                            <option v-for="p in connected" :key="p.id" :value="p.id">{{ p.name }}</option>
                        </select>
                    </template>
                </Field>
                <Field :label="t('c_personal.pay_button_name')">
                    <template #control="{ id }"><input :id="id" v-model="button.name" class="field-input" maxlength="80" autocomplete="off"></template>
                </Field>
                <CheckboxField v-model="button.gift">{{ t('c_personal.pay_button_gift') }}</CheckboxField>
                <Field v-if="!button.gift" :label="t('c_personal.pay_button_amount')" :hint="t('c_personal.pay_button_amount_hint')">
                    <template #control="{ id }"><input :id="id" v-model="button.amount" class="field-input" inputmode="decimal" maxlength="12" autocomplete="off"></template>
                </Field>
                <template v-if="button.gift || !button.amount">
                    <Field :label="t('c_personal.pay_button_suggested')" :hint="t('c_personal.pay_button_suggested_hint')">
                        <template #control="{ id }"><input :id="id" v-model="button.suggested" class="field-input" maxlength="80" autocomplete="off"></template>
                    </Field>
                    <Field :label="t('c_personal.pay_button_minimum')" :hint="t('c_personal.pay_button_minimum_hint')">
                        <template #control="{ id }"><input :id="id" v-model="button.minimum" class="field-input" inputmode="decimal" maxlength="12" autocomplete="off"></template>
                    </Field>
                </template>
                <Field :label="t('c_personal.pay_button_currency')">
                    <template #control="{ id }">
                        <select :id="id" v-model="button.currency" class="field-input">
                            <option v-for="c in state.currencies" :key="c" :value="c">{{ c }}</option>
                        </select>
                    </template>
                </Field>
                <Field :label="t('c_personal.pay_button_interval')">
                    <template #control="{ id }">
                        <select :id="id" v-model="button.interval" class="field-input">
                            <option v-for="i in state.intervals" :key="i" :value="i" :disabled="i !== 'once' && !buttonProvider?.recurring">{{ t(`c_personal.pay_interval_${i}`) }}</option>
                        </select>
                    </template>
                </Field>
                <CheckboxField v-model="button.listed">{{ t('c_personal.pay_button_listed') }}</CheckboxField>
                <Btn type="submit" variant="primary" :disabled="busy || !button.name">{{ t('c_personal.pay_button_add') }}</Btn>
            </form>
        </section>

        <!-- Payment reports: only the people who manage the holder read them. -->
        <section v-if="!inSetup" class="app-setting-card" aria-labelledby="pay-reports">
            <h2 id="pay-reports">{{ t('c_personal.pay_reports_title') }}</h2>
            <p>{{ t('c_personal.pay_reports_body') }}</p>
            <SortedRows v-if="state.reports.length" :rows="state.reports" v-slot="{ rows: sortedRows, sort: tableSort }"><table v-stack-table class="data-table me-table" tabindex="0" aria-labelledby="pay-reports">
                <thead>
                    <tr>
                        <SortTh :sort="tableSort" col="paid_at" scope="col">{{ t('c_personal.pay_report_when') }}</SortTh>
                        <SortTh :sort="tableSort" col="button" scope="col">{{ t('c_personal.pay_report_button') }}</SortTh>
                        <SortTh :sort="tableSort" col="kind" scope="col">{{ t('c_personal.pay_report_kind') }}</SortTh>
                        <SortTh :sort="tableSort" col="amount" scope="col">{{ t('c_personal.pay_report_amount') }}</SortTh>
                        <SortTh :sort="tableSort" col="payer_name" scope="col">{{ t('c_personal.pay_report_payer') }}</SortTh>
                        <SortTh :sort="tableSort" col="provider_ref" scope="col">{{ t('c_personal.pay_report_ref') }}</SortTh>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="r in sortedRows" :key="r.id">
                        <td :data-label="t('c_personal.pay_report_when')">{{ day(r.paid_at) }}</td>
                        <td :data-label="t('c_personal.pay_report_button')">{{ r.button || '' }}</td>
                        <td :data-label="t('c_personal.pay_report_kind')">{{ t(`c_personal.pay_kind_${r.kind || 'payment'}`) }}</td>
                        <td :data-label="t('c_personal.pay_report_amount')">{{ r.amount }}<span v-if="r.refunded" class="muted"> {{ t('c_zq_connect.pay_refunded', { amount: r.refunded }) }}</span></td>
                        <td :data-label="t('c_personal.pay_report_payer')">{{ r.payer_name || '' }}</td>
                        <td :data-label="t('c_personal.pay_report_ref')"><code>{{ r.provider_ref || '' }}</code></td>
                    </tr>
                </tbody>
            </table></SortedRows>
            <p v-else class="muted">{{ t('c_personal.pay_reports_none') }}</p>
        </section>
    </MePage>
</template>
