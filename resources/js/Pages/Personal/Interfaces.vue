<script setup>
/**
 * The Interfaces page of Settings. Four parts: install the web app on this phone or computer,
 * pair a device by the short code it shows, the list of paired devices, and the person's keys.
 * A new key is shown once as plain text. No field on this page hides what is typed.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { appInstalled, installAvailable, installApp } from '@/lib/installedApp';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({ keys: Array, devices: Array, scopes: Array, allow: Array, layouts: Array, code_minutes: Number, notify_devices: Array });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const state = ref({ keys: props.keys || [], devices: props.devices || [], notify: props.notify_devices || [] });
const busy = ref(false), error = ref(''), notice = ref('');

// The steps shown first are the ones for the device in the person's hand.
const agent = typeof navigator === 'undefined' ? '' : navigator.userAgent;
const platform = /iPhone|iPad|iPod/.test(agent) ? 'ios' : /Android/.test(agent) ? 'android' : /Macintosh/.test(agent) && !/Chrome|Edg|Firefox/.test(agent) ? 'mac' : 'computer';
const platforms = computed(() => [platform, ...['ios', 'android', 'computer', 'mac'].filter(p => p !== platform)]);

function when(value) {
    if (!value) return '';
    const d = new Date(String(value).replace(' ', 'T'));
    return Number.isNaN(d.getTime()) ? String(value) : localeFmt.dateTime(d);
}

async function call(path, method, data) {
    const r = await csrfFetch(path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
    const j = r.status === 204 ? {} : await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}
async function act(fn, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try { await fn(); if (done) notice.value = done; } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const take = j => { state.value = { keys: j.keys || [], devices: j.devices || [], notify: j.notify_devices || [] }; };
const refresh = async () => take(await call('/settings/interfaces/list', 'GET'));

// Pair a device: type the code, see which device it is, pick what it may do, approve.
const pair = ref({ code: '', allowed: 'both', name: '', layout: 'standard' });
const found = ref(null);
const checkCode = () => act(async () => {
    found.value = null;
    found.value = await call('/settings/interfaces/pair/check', 'POST', { code: pair.value.code });
    pair.value.name = found.value.name;
    // The layout the device asked for is the first choice. The person can change it.
    pair.value.layout = found.value.layout || 'standard';
    pair.value.allowed = found.value.kind === 'voice' ? 'voice' : found.value.kind === 'tv' ? 'display' : 'both';
});
const approve = () => act(async () => {
    take(await call('/settings/interfaces/pair', 'POST', pair.value));
    pair.value = { code: '', allowed: 'both', name: '', layout: 'standard' };
    found.value = null;
}, t('c_personal.ifc_pair_done'));
const cancelPair = () => { found.value = null; pair.value = { code: '', allowed: 'both', name: '', layout: 'standard' }; };
const removeDevice = d => act(async () => take(await call(`/settings/interfaces/devices/${d.id}`, 'DELETE')), t('c_personal.ifc_device_removed'));
// A phone or browser that gets notifications (W-0548). Removing it stops its notifications.
const removeNotify = d => act(async () => { await call(`/settings/notifications/devices/${d.id}`, 'DELETE'); await refresh(); }, t('c_personal.phn_device_removed'));

// Keys. The key routes of the Connections page issue and revoke. This page shows them in plain words.
const keyForm = ref({ name: '', days: '', scopes: [] });
const newKey = ref('');
const copied = ref(false);
const createKey = () => act(async () => {
    const f = keyForm.value;
    const out = await call('/connections/keys', 'POST', { name: f.name, scopes: f.scopes, days: f.days ? Number(f.days) : null });
    newKey.value = out.key;
    copied.value = false;
    keyForm.value = { name: '', days: '', scopes: [] };
    await refresh();
});
async function copyKey() {
    try { await navigator.clipboard.writeText(newKey.value); copied.value = true; } catch { copied.value = false; }
}
const revokeKey = k => act(async () => { await call(`/connections/keys/${k.id}`, 'DELETE'); await refresh(); }, t('c_personal.ifc_key_revoked'));
const expiry = ref({}); // key id -> days typed
const setExpiry = k => act(async () => {
    take(await call(`/settings/interfaces/keys/${k.id}/expiry`, 'PUT', { days: expiry.value[k.id] ? Number(expiry.value[k.id]) : null }));
    expiry.value[k.id] = '';
}, t('c_personal.ifc_key_expiry_saved'));
// The address a screen with a browser opens to pair itself.
const pairAddress = (typeof window === 'undefined' ? '' : window.location.origin) + '/pair';
const scopeName = s => t(`c_personal.ifc_scope_${s.replace(':', '_')}`);
</script>

<template>
    <SettingsShell current="interfaces" :title="t('c_personal.ifc_title')">
        <template #intro>{{ t('c_personal.ifc_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <!-- The help note that was the page "Assistant surfaces". That address now leads here. -->
        <details class="app-setting-card">
            <summary>{{ t('c_personal.pmg_where_title') }}</summary>
            <p>{{ t('c_personal.pmg_where_body') }}</p>
            <ul>
                <li>{{ t('c_personal.pmg_where_app') }}</li>
                <li>{{ t('c_personal.pmg_where_device') }}</li>
                <li>{{ t('c_personal.pmg_where_outside') }}</li>
            </ul>
            <p class="muted">{{ t('c_personal.pmg_where_who') }}</p>
        </details>

        <section class="app-setting-card" aria-labelledby="ifc-install">
            <h2 id="ifc-install">{{ t('c_personal.ifc_install_title') }}</h2>
            <p>{{ t('c_personal.ifc_install_body') }}</p>
            <p v-if="appInstalled" role="status"><span class="settings-pill settings-pill--ok">{{ t('c_personal.ifc_install_done') }}</span></p>
            <template v-else>
                <p v-if="installAvailable"><button type="button" class="btn btn--primary" :disabled="busy" @click="installApp">{{ t('c_personal.ifc_install_button') }}</button></p>
                <details v-for="(p, i) in platforms" :key="p" :open="i === 0 && !installAvailable">
                    <summary>{{ t(`c_personal.ifc_install_${p}`) }}</summary>
                    <ol>
                        <li v-for="n in 3" :key="n">{{ t(`c_personal.ifc_install_${p}_${n}`) }}</li>
                    </ol>
                </details>
            </template>
        </section>

        <section class="app-setting-card" aria-labelledby="ifc-pair">
            <h2 id="ifc-pair">{{ t('c_personal.ifc_pair_title') }}</h2>
            <p>{{ t('c_personal.ifc_pair_body', { n: code_minutes }) }}</p>
            <form v-if="!found" @submit.prevent="checkCode">
                <label>{{ t('c_personal.ifc_pair_code') }}
                    <input v-model="pair.code" type="text" required minlength="6" maxlength="12" autocomplete="off" autocapitalize="characters" spellcheck="false" inputmode="text" placeholder="ABCD-EFGH">
                </label>
                <button class="btn btn--primary" :disabled="busy">{{ t('c_personal.ifc_pair_next') }}</button>
            </form>
            <form v-else @submit.prevent="approve">
                <p><strong>{{ t('c_personal.ifc_pair_found', { name: found.name }) }}</strong> <span class="settings-pill">{{ t(`c_personal.ifc_kind_${found.kind}`) }}</span></p>
                <p class="muted">{{ t('c_personal.ifc_pair_found_note') }}</p>
                <label>{{ t('c_personal.ifc_pair_name') }} <input v-model="pair.name" type="text" maxlength="80" autocomplete="off"></label>
                <fieldset>
                    <legend>{{ t('c_personal.ifc_pair_allow') }}</legend>
                    <label v-for="a in allow" :key="a"><input v-model="pair.allowed" type="radio" :value="a"> <strong>{{ t(`c_personal.ifc_allow_${a}`) }}</strong> · {{ t(`c_personal.ifc_allow_${a}_does`) }}</label>
                </fieldset>
                <fieldset v-if="pair.allowed !== 'voice' && (layouts || []).length > 1">
                    <legend>{{ t('c_personal.dvs_layout_legend') }}</legend>
                    <label v-for="l in layouts" :key="l"><input v-model="pair.layout" type="radio" :value="l"> <strong>{{ t(`c_personal.dvs_layout_${l}`) }}</strong> · {{ t(`c_personal.dvs_layout_${l}_does`) }}</label>
                </fieldset>
                <div class="cluster">
                    <button class="btn btn--primary" :disabled="busy">{{ t('c_personal.ifc_pair_approve') }}</button>
                    <button type="button" class="btn btn--secondary" :disabled="busy" @click="cancelPair">{{ t('c_personal.ifc_pair_cancel') }}</button>
                </div>
            </form>
        </section>

        <section class="app-setting-card" aria-labelledby="ifc-devices">
            <h2 id="ifc-devices">{{ t('c_personal.ifc_devices_title') }}</h2>
            <p>{{ t('c_personal.ifc_devices_body') }}</p>
            <p v-if="!state.devices.length" class="muted">{{ t('c_personal.ifc_devices_none') }}</p>
            <ul class="settings-list">
                <li v-for="d in state.devices" :key="d.id" class="cluster" style="justify-content: space-between">
                    <span>
                        <strong>{{ d.name }}</strong>
                        <span class="muted"> · {{ t(`c_personal.ifc_kind_${d.kind}`) }} · {{ t(`c_personal.ifc_allow_${d.allowed}`) }}<template v-if="d.layout === 'car'"> · {{ t('c_personal.dvs_layout_car') }}</template></span>
                        <br>
                        <span v-if="!d.collected" class="settings-pill">{{ t('c_personal.ifc_device_waiting') }}</span>
                        <span v-else class="muted">{{ d.last_seen_at ? t('c_personal.ifc_device_seen', { when: when(d.last_seen_at) }) : t('c_personal.ifc_device_never') }}</span>
                    </span>
                    <button type="button" class="btn btn--secondary" :disabled="busy" @click="removeDevice(d)">{{ t('c_personal.ifc_device_remove') }}</button>
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="phn-ifc-notify">
            <h2 id="phn-ifc-notify">{{ t('c_personal.phn_devices_title') }}</h2>
            <p>{{ t('c_personal.phn_devices_body') }} <a href="/settings/notifications">{{ t('c_personal.phn_ifc_link') }}</a></p>
            <p v-if="!state.notify.length" class="muted">{{ t('c_personal.phn_devices_none') }}</p>
            <ul class="settings-list">
                <li v-for="d in state.notify" :key="d.id" class="cluster" style="justify-content: space-between">
                    <span>
                        <strong>{{ d.name || t('c_personal.phn_device_unnamed') }}</strong>
                        <span v-if="d.paired" class="settings-pill">{{ t('c_personal.phn_device_paired') }}</span>
                        <br><span class="muted">{{ t('c_personal.phn_device_added', { when: when(d.added_at) }) }}</span>
                    </span>
                    <button type="button" class="btn btn--secondary" :disabled="busy" @click="removeNotify(d)">{{ t('c_personal.phn_device_remove') }}</button>
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="ifc-keys">
            <h2 id="ifc-keys">{{ t('c_personal.ifc_keys_title') }}</h2>
            <p>{{ t('c_personal.ifc_keys_body') }}</p>
            <div v-if="newKey" role="status" class="app-setting-card settings-tile--open">
                <strong>{{ t('c_personal.ifc_key_new_title') }}</strong>
                <p>{{ t('c_personal.ifc_key_new_body') }}</p>
                <p><code style="word-break: break-all">{{ newKey }}</code></p>
                <div class="cluster">
                    <button type="button" class="btn btn--secondary" @click="copyKey">{{ copied ? t('c_personal.ifc_key_copied') : t('c_personal.ifc_key_copy') }}</button>
                    <button type="button" class="btn btn--ghost" @click="newKey = ''">{{ t('c_personal.ifc_key_hide') }}</button>
                </div>
            </div>
            <form @submit.prevent="createKey">
                <h3>{{ t('c_personal.ifc_key_make') }}</h3>
                <label>{{ t('c_personal.ifc_key_name') }} <input v-model="keyForm.name" type="text" required maxlength="80" autocomplete="off" :placeholder="t('c_personal.ifc_key_name_hint')"></label>
                <label>{{ t('c_personal.ifc_key_days') }} <input v-model="keyForm.days" type="number" min="1" max="730" inputmode="numeric"></label>
                <fieldset>
                    <legend>{{ t('c_personal.ifc_key_may') }}</legend>
                    <label v-for="s in scopes" :key="s"><input v-model="keyForm.scopes" type="checkbox" :value="s"> {{ scopeName(s) }}</label>
                </fieldset>
                <button class="btn btn--primary" :disabled="busy || !keyForm.scopes.length">{{ t('c_personal.ifc_key_create') }}</button>
            </form>
            <h3>{{ t('c_personal.ifc_keys_list') }}</h3>
            <p v-if="!state.keys.length" class="muted">{{ t('c_personal.ifc_keys_none') }}</p>
            <ul class="settings-list">
                <li v-for="k in state.keys" :key="k.id">
                    <strong>{{ k.name }}</strong> <code>{{ k.key_prefix }}…</code>
                    <br><span class="muted">{{ t('c_personal.ifc_key_may') }} {{ k.scopes.map(scopeName).join(', ') }}</span>
                    <br><span class="muted">{{ k.last_used_at ? t('c_personal.ifc_key_used', { when: when(k.last_used_at) }) : t('c_personal.ifc_key_never') }} · {{ k.expires_at ? t('c_personal.ifc_key_ends', { when: when(k.expires_at) }) : t('c_personal.ifc_key_no_end') }}</span>
                    <form class="cluster" @submit.prevent="setExpiry(k)">
                        <label>{{ t('c_personal.ifc_key_days_change') }} <input v-model="expiry[k.id]" type="number" min="1" max="730" inputmode="numeric" style="width: 6em"></label>
                        <button class="btn btn--secondary" :disabled="busy">{{ t('c_personal.ifc_key_days_save') }}</button>
                        <button type="button" class="btn btn--secondary" :disabled="busy" @click="revokeKey(k)">{{ t('c_personal.ifc_key_revoke') }}</button>
                    </form>
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="ifc-maker">
            <h2 id="ifc-maker">{{ t('c_personal.ifc_maker_title') }}</h2>
            <p>{{ t('c_personal.ifc_maker_body') }}</p>
            <p><code>python -m statecraft_voice.pair</code></p>
            <p>{{ t('c_personal.dvs_screen_hint') }} <code>{{ pairAddress }}</code></p>
            <p class="muted">{{ t('c_personal.ifc_maker_note') }}</p>
        </section>
    </SettingsShell>
</template>
