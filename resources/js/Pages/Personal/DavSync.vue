<script setup>
/**
 * Lane dav-sync (W-0680): calendar and contact sync with phone and desktop apps.
 *
 * The page shows the server address and the user name, the steps for an iPhone, an Android phone
 * and a desktop app, and the two DNS records a domain owner may add. The person makes an app
 * password for each app. A new password is shown once. The list shows when each was last used,
 * and each one can be revoked.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({ view: Object });
const { t } = useI18n();
const fmt = useLocaleFormat();
const state = ref(props.view);
const busy = ref(false), error = ref(''), notice = ref('');
const appName = ref('');
const fresh = ref(null); // { name, password } shown once
const copied = ref('');

const when = iso => { if (!iso) return t('c_personal.dav_never'); const d = new Date(iso); return Number.isNaN(d.getTime()) ? '' : fmt.dateTime(d); };

async function call(url, method, body) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(url, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined }, t);
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        if (j.view) state.value = j.view;
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}

async function make() {
    const name = appName.value.trim();
    if (!name) return;
    const j = await call('/settings/calendar-sync/passwords', 'POST', { name });
    if (j && j.password) { fresh.value = { name, password: j.password }; appName.value = ''; }
}

async function revoke(p) {
    if (!window.confirm(t('c_personal.dav_revoke_confirm', { name: p.name }))) return;
    const j = await call(`/settings/calendar-sync/passwords/${p.id}`, 'DELETE');
    if (j) notice.value = t('c_personal.dav_revoked');
}

async function copy(text, what) {
    try { await navigator.clipboard.writeText(text); copied.value = what; } catch { copied.value = ''; }
}
</script>

<template>
    <SettingsShell current="calendar-sync" :title="t('c_personal.dav_title')">
        <template #intro>{{ t('c_personal.dav_intro') }}</template>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>

        <section class="app-setting-card" :aria-label="t('c_personal.dav_where_title')">
            <h3>{{ t('c_personal.dav_where_title') }}</h3>
            <p class="muted">{{ t('c_personal.dav_where_intro') }}</p>
            <dl>
                <dt>{{ t('c_personal.dav_server') }}</dt>
                <dd><code>{{ state.server }}</code> <Btn variant="ghost" type="button" @click="copy(state.server, 'server')">{{ copied === 'server' ? t('c_personal.dav_copied') : t('c_personal.dav_copy') }}</Btn></dd>
                <dt>{{ t('c_personal.dav_full_address') }}</dt>
                <dd><code>{{ state.address }}</code> <Btn variant="ghost" type="button" @click="copy(state.address, 'address')">{{ copied === 'address' ? t('c_personal.dav_copied') : t('c_personal.dav_copy') }}</Btn></dd>
                <dt>{{ t('c_personal.dav_user_name') }}</dt>
                <dd><code>{{ state.user_name }}</code></dd>
                <dt>{{ t('c_personal.dav_password') }}</dt>
                <dd>{{ t('c_personal.dav_password_is_app') }}</dd>
            </dl>
            <p v-if="!state.secure" class="settings-notice">{{ t('c_personal.dav_not_secure') }}</p>
        </section>

        <section class="app-setting-card" :aria-label="t('c_personal.dav_passwords_title')">
            <h3>{{ t('c_personal.dav_passwords_title') }}</h3>
            <p class="muted">{{ t('c_personal.dav_passwords_intro') }}</p>
            <div v-if="fresh" class="settings-notice" role="status">
                <p>{{ t('c_personal.dav_fresh', { name: fresh.name }) }}</p>
                <Field id="dav-fresh" :label="t('c_personal.dav_password')">
                    <template #control="{ id }"><input :id="id" :value="fresh.password" type="text" readonly autocomplete="off" spellcheck="false" class="field-input" @focus="$event.target.select()"></template>
                </Field>
                <Btn variant="primary" type="button" @click="copy(fresh.password, 'fresh')">{{ copied === 'fresh' ? t('c_personal.dav_copied') : t('c_personal.dav_copy') }}</Btn>
                <Btn variant="ghost" type="button" @click="fresh = null">{{ t('c_personal.dav_done') }}</Btn>
            </div>
            <form @submit.prevent="make">
                <Field id="dav-app-name" :label="t('c_personal.dav_app_name')" :hint="t('c_personal.dav_app_name_hint')">
                    <template #control="{ id }"><input :id="id" v-model="appName" type="text" maxlength="60" required autocomplete="off" class="field-input"></template>
                </Field>
                <Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.dav_make') }}</Btn>
            </form>
            <p v-if="!state.passwords.length" class="muted">{{ t('c_personal.dav_none') }}</p>
            <ul v-else>
                <li v-for="p in state.passwords" :key="p.id">
                    <strong>{{ p.name }}</strong>
                    <span class="muted"> {{ t('c_personal.dav_made', { when: when(p.created_at) }) }}. {{ t('c_personal.dav_last_used', { when: when(p.last_used_at) }) }}.</span>
                    <Btn variant="ghost" type="button" :disabled="busy" @click="revoke(p)">{{ t('c_personal.dav_revoke') }}</Btn>
                </li>
            </ul>
        </section>

        <section class="app-setting-card" :aria-label="t('c_personal.dav_steps_title')">
            <h3>{{ t('c_personal.dav_steps_title') }}</h3>
            <h4>{{ t('c_personal.dav_iphone') }}</h4>
            <ol>
                <li>{{ t('c_personal.dav_iphone_1') }}</li>
                <li>{{ t('c_personal.dav_iphone_2') }}</li>
                <li>{{ t('c_personal.dav_iphone_3', { server: state.server }) }}</li>
                <li>{{ t('c_personal.dav_iphone_4') }}</li>
            </ol>
            <h4>{{ t('c_personal.dav_android') }}</h4>
            <ol>
                <li>{{ t('c_personal.dav_android_1') }}</li>
                <li>{{ t('c_personal.dav_android_2') }}</li>
                <li>{{ t('c_personal.dav_android_3', { address: state.address }) }}</li>
                <li>{{ t('c_personal.dav_android_4') }}</li>
            </ol>
            <h4>{{ t('c_personal.dav_desktop') }}</h4>
            <ol>
                <li>{{ t('c_personal.dav_desktop_1') }}</li>
                <li>{{ t('c_personal.dav_desktop_2', { address: state.address }) }}</li>
                <li>{{ t('c_personal.dav_desktop_3') }}</li>
            </ol>
        </section>

        <section class="app-setting-card" :aria-label="t('c_personal.dav_dns_title')">
            <h3>{{ t('c_personal.dav_dns_title') }}</h3>
            <p class="muted">{{ t('c_personal.dav_dns_intro') }}</p>
            <ul>
                <li v-for="(rec, i) in state.records" :key="i"><code>{{ rec.name }} {{ rec.type }} {{ rec.value }}</code></li>
            </ul>
            <p class="muted">{{ t(state.zone.calendar && state.zone.contacts ? 'c_personal.dav_zone_on' : 'c_personal.dav_zone_off') }}</p>
        </section>
    </SettingsShell>
</template>
