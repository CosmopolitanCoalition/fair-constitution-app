<script setup>
/**
 * Personal/Payments (lane pay-connections, W-0750): the Payments section of the connections area.
 *
 * The person picks a holder they act for: themselves, a household they head, an organization they
 * are the agent of, or the community when they run the node. For that holder they add payment
 * handles and choose who sees each one, connect their own payment provider, define pay buttons, and
 * read the payment reports. Money goes from the payer straight to the holder's own provider account.
 * The key fields are plain text fields. A key is sent once and is never shown again.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import WhoCanSee from '@/Components/Sharing/WhoCanSee.vue';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({ holders: Array, view: Object });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const state = ref(props.view);
const busy = ref(false), error = ref(''), notice = ref('');
const holderKey = h => `${h.type}:${h.id}`;
const picked = ref(holderKey(props.view.holder));
const holder = computed(() => state.value.holder);
const owner = () => ({ owner_type: holder.value.type, owner_id: holder.value.id });
const day = iso => { const d = new Date(iso); return !iso || Number.isNaN(d.getTime()) ? '' : localeFmt.date(d); };

async function call(path, method, data, done) {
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

/* Provider accounts */
const accountOf = id => (state.value.accounts || []).find(a => a.provider === id) || null;
const forms = ref({});
const formOf = p => (forms.value[p.id] ??= { key: '', signing: '', client_id: accountOf(p.id)?.client_id || '', mode: accountOf(p.id)?.mode || (p.modes[0] || ''), payer_names: !!accountOf(p.id)?.payer_names });
async function saveAccount(p) {
    const f = formOf(p);
    if (await call(`/accounts/${p.id}`, 'PUT', { key: f.key || null, signing: f.signing || null, client_id: f.client_id || null, mode: f.mode || null, payer_names: f.payer_names }, t('c_personal.pay_account_saved'))) {
        forms.value[p.id] = { ...f, key: '', signing: '' };
    }
}
const removeAccount = a => { if (window.confirm(t('c_personal.pay_account_remove_confirm'))) call(`/accounts/${a.id}`, 'DELETE', null, t('c_personal.pay_removed')); };
const copied = ref('');
async function copy(text) {
    try { await navigator.clipboard.writeText(text); copied.value = text; } catch { copied.value = ''; }
}

/* Buttons */
const connected = computed(() => (state.value.providers || []).filter(p => accountOf(p.id)));
const button = ref({ provider: '', name: '', amount: '', currency: 'USD', interval: 'once', listed: true });
const buttonProvider = computed(() => (state.value.providers || []).find(p => p.id === (button.value.provider || connected.value[0]?.id)) || null);
async function addButton() {
    const b = { ...button.value, provider: button.value.provider || connected.value[0]?.id || '', amount: button.value.amount || null };
    if (await call('/buttons', 'POST', b, t('c_personal.pay_button_added'))) button.value = { ...button.value, name: '', amount: '' };
}
const changeButton = (b, data) => call(`/buttons/${b.id}`, 'POST', data, t('c_personal.pay_saved'));
const removeButton = b => { if (window.confirm(t('c_personal.pay_button_remove_confirm', { name: b.name }))) call(`/buttons/${b.id}`, 'DELETE', null, t('c_personal.pay_removed')); };
const payAddress = b => `${window.location.origin}${b.pay_url}`;
</script>

<template>
    <SettingsShell current="services" :title="t('c_personal.pay_title')">
        <template #intro>{{ t('c_personal.pay_intro') }}</template>
        <p class="settings-notice">{{ t('c_personal.pay_straight_note') }}</p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <Field v-if="holders.length > 1" :label="t('c_personal.pay_holder')">
            <template #control="{ id }">
                <select :id="id" v-model="picked" class="field-input" :disabled="busy" @change="pick">
                    <option v-for="h in holders" :key="holderKey(h)" :value="holderKey(h)">{{ h.label }} ({{ t(`c_personal.pay_holder_${h.type}`) }})</option>
                </select>
            </template>
        </Field>

        <!-- Payment handles -->
        <section class="app-setting-card" aria-labelledby="pay-handles">
            <h2 id="pay-handles">{{ t('c_personal.pay_handles_title') }}</h2>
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

        <!-- The payment provider -->
        <section class="app-setting-card" aria-labelledby="pay-providers">
            <h2 id="pay-providers">{{ t('c_personal.pay_providers_title') }}</h2>
            <p>{{ t('c_personal.pay_providers_body') }}</p>
            <div v-for="p in state.providers" :key="p.id" class="stack">
                <h3>{{ p.name }}</h3>
                <template v-if="accountOf(p.id)">
                    <p>{{ t('c_personal.pay_account_connected', { mode: t(`c_personal.pay_mode_${accountOf(p.id).mode}`), hint: accountOf(p.id).key_hint }) }}</p>
                    <p v-if="!accountOf(p.id).signing_set" class="settings-notice settings-notice--error">{{ t('c_personal.pay_signing_missing') }}</p>
                    <p>{{ t('c_personal.pay_notice_address') }}</p>
                    <p><code>{{ accountOf(p.id).notice_url }}</code> <Btn variant="ghost" @click="copy(accountOf(p.id).notice_url)">{{ copied === accountOf(p.id).notice_url ? t('c_personal.pay_copied') : t('c_personal.pay_copy') }}</Btn></p>
                </template>
                <p v-else class="muted">{{ t('c_personal.pay_account_none') }}</p>
                <p class="muted">{{ t(`c_personal.pay_how_${p.id}`) }}</p>
                <form class="stack" @submit.prevent="saveAccount(p)">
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
                    <Field :label="t(`c_personal.pay_key_${p.id}`)" :hint="accountOf(p.id) ? t('c_personal.pay_key_keep') : null">
                        <template #control="{ id }"><input :id="id" v-model="formOf(p).key" class="field-input" type="text" autocomplete="off" spellcheck="false"></template>
                    </Field>
                    <Field :label="t(`c_personal.pay_signing_${p.id}`)" :hint="accountOf(p.id)?.signing_set ? t('c_personal.pay_key_keep') : null">
                        <template #control="{ id }"><input :id="id" v-model="formOf(p).signing" class="field-input" type="text" autocomplete="off" spellcheck="false"></template>
                    </Field>
                    <CheckboxField v-model="formOf(p).payer_names">{{ t('c_personal.pay_payer_names') }}</CheckboxField>
                    <div class="cluster">
                        <Btn type="submit" variant="primary" :disabled="busy">{{ accountOf(p.id) ? t('c_personal.pay_account_update') : t('c_personal.pay_account_connect') }}</Btn>
                        <Btn v-if="accountOf(p.id)" variant="danger" :disabled="busy" @click="removeAccount(accountOf(p.id))">{{ t('c_personal.pay_account_remove') }}</Btn>
                    </div>
                </form>
            </div>
        </section>

        <!-- Pay buttons -->
        <section class="app-setting-card" aria-labelledby="pay-buttons">
            <h2 id="pay-buttons">{{ t('c_personal.pay_buttons_title') }}</h2>
            <p>{{ t('c_personal.pay_buttons_body') }}</p>
            <ul v-if="state.buttons.length">
                <li v-for="b in state.buttons" :key="b.id">
                    <strong>{{ b.name }}</strong>
                    <span class="muted"> {{ b.amount ? `${b.amount} ${b.currency}` : t('c_personal.pay_amount_open') }} · {{ t(`c_personal.pay_interval_${b.interval}`) }}</span>
                    <p><code>{{ payAddress(b) }}</code> <Btn variant="ghost" @click="copy(payAddress(b))">{{ copied === payAddress(b) ? t('c_personal.pay_copied') : t('c_personal.pay_copy') }}</Btn></p>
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
                <Field :label="t('c_personal.pay_button_amount')" :hint="t('c_personal.pay_button_amount_hint')">
                    <template #control="{ id }"><input :id="id" v-model="button.amount" class="field-input" inputmode="decimal" maxlength="12" autocomplete="off"></template>
                </Field>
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
        <section class="app-setting-card" aria-labelledby="pay-reports">
            <h2 id="pay-reports">{{ t('c_personal.pay_reports_title') }}</h2>
            <p>{{ t('c_personal.pay_reports_body') }}</p>
            <table v-if="state.reports.length" class="data-table">
                <thead>
                    <tr>
                        <th scope="col">{{ t('c_personal.pay_report_when') }}</th>
                        <th scope="col">{{ t('c_personal.pay_report_button') }}</th>
                        <th scope="col">{{ t('c_personal.pay_report_amount') }}</th>
                        <th scope="col">{{ t('c_personal.pay_report_payer') }}</th>
                        <th scope="col">{{ t('c_personal.pay_report_ref') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="r in state.reports" :key="r.id">
                        <td>{{ day(r.paid_at) }}</td>
                        <td>{{ r.button || '' }}</td>
                        <td>{{ r.amount }}</td>
                        <td>{{ r.payer_name || '' }}</td>
                        <td><code>{{ r.provider_ref || '' }}</code></td>
                    </tr>
                </tbody>
            </table>
            <p v-else class="muted">{{ t('c_personal.pay_reports_none') }}</p>
        </section>
    </SettingsShell>
</template>
