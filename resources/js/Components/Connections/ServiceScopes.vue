<script setup>
/**
 * Lane connections-scopes (W-0509). Every outside service on the connections page: what it is, who owns
 * its credential, its permissions at the provider, its uses inside Statecraft, what uses it, the last
 * uses, when its sign-in ends or was renewed, and one control to stop it. No secret is ever shown.
 */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';

const { t } = useI18n();
const services = ref([]);
const loaded = ref(false);
const busy = ref(false), error = ref(''), notice = ref('');

async function call(path, method, data) {
    const response = await csrfFetch(`/connections${path}`, {
        method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined,
    });
    if (!response.ok) throw new Error((await response.json().catch(() => ({}))).message || t('c_personal.cns_svc_failed'));
    return response.status === 204 ? null : response.json();
}
async function load() {
    try { services.value = (await call('/scopes', 'GET')).services || []; } catch (e) { error.value = e.message; } finally { loaded.value = true; }
}
async function act(work, done) {
    busy.value = true; error.value = ''; notice.value = '';
    // A refused change reloads the list too, so a switch never shows a state that was not saved.
    try { await work(); notice.value = done; } catch (e) { error.value = e.message; } finally { await load(); busy.value = false; }
}
const path = key => `/services/${encodeURIComponent(key)}`;
// Stop is never disabled by a copy that is running: it is the way out of one.
const stop = s => act(() => call(`${path(s.key)}/stop`, 'POST'), t('c_personal.cns_svc_stopped_done', { name: s.label || s.name }));
const start = s => act(() => call(`${path(s.key)}/start`, 'POST'), t('c_personal.cns_svc_started_done', { name: s.label || s.name }));
const setUse = (s, use, on) => {
    const now = s.uses.filter(u => !u.fixed && (u.id === use ? on : u.on)).map(u => u.id);
    return act(() => call(`${path(s.key)}/uses`, 'PUT', { uses: now }), t('c_personal.cns_svc_saved'));
};
const ownerWords = s => {
    if (!s.owner || !s.owner.label) return t('c_personal.cns_svc_owner_you');
    const kind = { user: t('c_personal.cns_svc_owner_person'), household: t('c_personal.cns_svc_owner_household'), organization: t('c_personal.cns_svc_owner_org') }[s.owner.type] || '';
    return `${s.owner.label} (${kind})`;
};
const scopeTitle = kind => ({ granted: t('c_personal.cns_svc_scopes_granted'), asked: t('c_personal.cns_svc_scopes_asked') }[kind] || t('c_personal.cns_svc_scopes_unknown'));

onMounted(load);
</script>

<template>
    <section id="cns-services" class="app-setting-card" aria-labelledby="cns-svc-title">
        <h2 id="cns-svc-title">{{ t('c_personal.cns_svc_title') }}</h2>
        <p>{{ t('c_personal.cns_svc_body') }} <a href="/connections/services">{{ t('c_personal.cns_svc_services_link') }}</a></p>
        <p v-if="loaded && !services.length" class="muted">{{ t('c_personal.cns_svc_none') }}</p>
        <article v-for="s in services" :key="s.kind + s.key" class="app-setting-card" :aria-labelledby="`cns-${s.kind}-${s.key}`">
            <h3 :id="`cns-${s.kind}-${s.key}`">{{ s.label || s.name }}<span v-if="s.label && s.label !== s.name" class="muted"> · {{ s.name }}</span></h3>
            <p v-if="s.does">{{ s.does }}</p>
            <p>
                {{ t('c_personal.cns_svc_owner') }}: {{ ownerWords(s) }}
                <span v-if="s.owner && s.owner.access === 'granted'" class="muted"> · {{ t('c_personal.cns_svc_shared_with_you') }}</span>
            </p>
            <p v-if="s.kind === 'credential'" class="muted">{{ t('c_personal.cns_svc_not_attached') }}<span v-if="s.connected_by !== null && s.connected_by !== undefined"> {{ t('c_personal.cns_svc_connected_by', { n: s.connected_by }) }}</span></p>

            <h4>{{ scopeTitle(s.provider_scopes.kind) }}</h4>
            <ul v-if="s.provider_scopes.items.length">
                <li v-for="sc in s.provider_scopes.items" :key="sc.scope">{{ sc.words }}<span v-if="sc.words !== sc.scope" class="muted"> ({{ sc.scope }})</span></li>
            </ul>

            <fieldset>
                <legend>{{ t('c_personal.cns_svc_uses') }}</legend>
                <template v-for="u in s.uses" :key="u.id">
                    <p v-if="u.fixed">{{ u.label }}: {{ u.on && u.granted ? t('c_personal.cns_svc_on') : t('c_personal.cns_svc_off') }}</p>
                    <template v-else>
                        <CheckboxField :model-value="u.on" :disabled="busy" @update:model-value="on => setUse(s, u.id, on)">{{ u.label }}</CheckboxField>
                        <p v-if="!u.granted" class="muted">{{ t('c_personal.cns_svc_not_granted', { use: u.label, owner: s.owner.label }) }}</p>
                    </template>
                </template>
            </fieldset>

            <h4>{{ t('c_personal.cns_svc_used_by') }}</h4>
            <ul>
                <li v-if="s.reach.answers">{{ t('c_personal.cns_svc_reach_answers') }}</li>
                <li v-for="name in s.reach.tools" :key="'t' + name">{{ t('c_personal.cns_svc_reach_tool', { name }) }}</li>
                <li v-for="v in s.reach.voice" :key="'v' + v">{{ t('c_personal.cns_svc_reach_voice', { words: v }) }}</li>
                <li v-for="r in s.reach.routine_steps" :key="'rs' + r">{{ t('c_personal.cns_svc_reach_step', { step: r }) }}</li>
                <li v-for="r in s.reach.routines" :key="'r' + r">{{ t('c_personal.cns_svc_reach_routine', { name: r }) }}</li>
                <li v-if="!s.reach.answers && !s.reach.tools.length && !s.reach.voice.length && !s.reach.routines.length" class="muted">{{ t('c_personal.cns_svc_reach_pages') }}</li>
            </ul>

            <h4>{{ t('c_personal.cns_svc_last_used') }}</h4>
            <p v-if="!s.last_used.length" class="muted">{{ s.checked_at ? t('c_personal.cns_svc_checked', { at: s.checked_at }) : t('c_personal.cns_svc_never_used') }}</p>
            <ul v-else>
                <li v-for="(l, i) in s.last_used" :key="i">{{ l.at }} · {{ l.by || t('c_personal.cns_svc_the_node') }} · {{ l.use_words }} · {{ l.outcome === 'ok' ? t('c_personal.cns_svc_outcome_ok') : t('c_personal.cns_svc_outcome_refused') }}</li>
            </ul>

            <p class="muted">
                <template v-if="s.sign_in.renews">{{ t('c_personal.cns_svc_token_renews', { ends: s.sign_in.ends_at || t('c_personal.cns_svc_unknown'), renewed: s.sign_in.renewed_at || t('c_personal.cns_svc_unknown') }) }}</template>
                <template v-else-if="s.sign_in.ends_at">{{ t('c_personal.cns_svc_key_ends', { ends: s.sign_in.ends_at }) }}</template>
                <template v-else-if="s.sign_in.renewed_at">{{ t('c_personal.cns_svc_key_changed', { at: s.sign_in.renewed_at }) }}</template>
                <template v-if="s.sign_in.grant_ends_at"> {{ t('c_personal.cns_svc_grant_ends', { ends: s.sign_in.grant_ends_at }) }}</template>
            </p>

            <p v-if="s.copying" role="status">{{ t('c_personal.cns_svc_copying') }}</p>
            <template v-if="s.kind === 'connection'">
                <p v-if="s.stopped" role="status">{{ t('c_personal.cns_svc_is_stopped') }}</p>
                <Btn v-if="s.stopped" variant="secondary" :disabled="busy" @click="start(s)">{{ t('c_personal.cns_svc_start') }}</Btn>
                <Btn v-else variant="primary" @click="stop(s)">{{ t('c_personal.cns_svc_stop') }}</Btn>
            </template>
        </article>
        <p v-if="notice" role="status">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </section>
</template>
