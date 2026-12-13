<script setup>
import { computed, nextTick, reactive, ref } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { csrfFetch } from '@/lib/csrf';
import { RECIPES } from '@/lib/setupRecipes';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';

const props = defineProps({ providers: Array, groups: Object, secrets: Array });
const { t } = useI18n();
const busy = ref(''), error = ref(''), notice = ref(usePage().props.flash?.status || '');
const blank = p => ({
    config: Object.fromEntries(p.fields.map(f => [f.key, p.saved?.config?.[f.key] || ''])),
    secret_id: p.saved?.secret_id || '', secret_value: '', label: p.label || '',
});
const forms = reactive({});
const form = p => forms[p.key] || (forms[p.key] = blank(p));
const find = ref('');
const openKey = ref(new URLSearchParams(window.location.search).get('open') || '');
const answers = reactive({});
const actionForms = reactive({});
const another = reactive({});

/* The state of one card in a word: connected, needs a sign-in, saved, or not set up. */
function state(p) {
    if (!p.saved) return { word: t('c_personal.svc_state_none'), cls: '' };
    if (p.saved.last_status && p.saved.last_status !== 'ok') return { word: t('c_personal.svc_state_problem'), cls: 'settings-pill--warn' };
    if (p.oauth && !p.saved.account_connected) return { word: t('c_personal.svc_state_sign_in'), cls: 'settings-pill--warn' };
    if (p.oauth || p.saved.last_status === 'ok') return { word: t('c_personal.svc_state_connected'), cls: 'settings-pill--ok' };
    return { word: t('c_personal.svc_saved'), cls: 'settings-pill--ok' };
}
const shown = computed(() => {
    const q = find.value.trim().toLowerCase();
    return props.providers.filter(p => p.key !== openKey.value).filter(p => !q || `${p.name} ${p.does} ${p.label || ''}`.toLowerCase().includes(q));
});
const mine = computed(() => shown.value.filter(p => p.saved));
const sections = computed(() => [
    ...(mine.value.length ? [{ id: 'mine', name: t('c_personal.svc_group_mine'), items: mine.value }] : []),
    ...Object.entries(props.groups || {}).map(([id, name]) => ({ id, name, items: shown.value.filter(p => p.group === id && !p.saved) })).filter(s => s.items.length),
]);
const opened = computed(() => props.providers.filter(p => p.key === openKey.value));
const openCard = ref(null);
/* The open service sits at the top of the page, so it is in view on any screen size. */
const toggle = p => {
    openKey.value = openKey.value === p.key ? '' : p.key; error.value = ''; notice.value = '';
    nextTick(() => openCard.value?.[0]?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
};

async function call(path, method, data) {
    const r = await csrfFetch(`/connections/services${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
    if (!r.ok) throw new Error((await r.json().catch(() => ({}))).message || t('c_personal.failed'));
    return r.status === 204 ? null : r.json();
}
async function run(id, action) {
    busy.value = id; error.value = ''; notice.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = ''; }
}
const refresh = () => router.reload({ only: ['providers', 'secrets'] });
const save = p => run(p.key, async () => {
    const f = form(p);
    await call(`/${p.key}`, 'PUT', { config: f.config, secret_id: f.secret_id || null, secret_value: f.secret_value || null, label: f.label || null });
    f.secret_value = '';
    notice.value = p.oauth ? t('c_personal.svc_saved_next_sign_in') : t('c_personal.svc_saved_next_test');
    router.reload({ only: ['providers', 'secrets'], onSuccess: () => { const fresh = props.providers.find(x => x.key === p.key); if (fresh) forms[p.key] = blank(fresh); } });
});
const test = p => run(p.key, async () => { const r = await call(`/${p.key}/test`, 'POST'); notice.value = `${p.name}: ${r.message}`; refresh(); });
const sync = p => run(p.key, async () => { const r = await call(`/${p.key}/sync`, 'POST'); notice.value = `${p.name}: ${r.message}`; refresh(); });
const remove = p => run(p.key, async () => { await call(`/${p.key}`, 'DELETE'); delete forms[p.key]; openKey.value = ''; refresh(); });
const act = (p, a) => run(p.key, async () => {
    const r = await call(`/${p.key}/run/${a.id}`, 'POST', { params: actionForms[`${p.key}:${a.id}`] || {} });
    answers[p.key] = { name: a.name, ok: r.ok, status: r.status, text: typeof r.answer === 'string' ? r.answer : JSON.stringify(r.answer, null, 2) };
});
const params = (p, a) => actionForms[`${p.key}:${a.id}`] || (actionForms[`${p.key}:${a.id}`] = {});
const copy = text => run('', async () => { await navigator.clipboard.writeText(text); notice.value = t('c_personal.copied'); });
/* A further account of the same service: its key is "service.slot". The slot comes from the name the person gives it. */
function addAnother(p) {
    const label = (another[p.id] || '').trim();
    const slot = label.toLowerCase().replace(/[^a-z0-9]/g, '').slice(0, 8);
    const key = `${p.id}.${slot}`;
    if (!slot || key.length > 24 || props.providers.some(x => x.key === key)) { error.value = t('c_personal.svc_another_taken'); return; }
    run(key, async () => { await call(`/${key}`, 'PUT', { config: {}, draft: true, label }); another[p.id] = ''; openKey.value = key; refresh(); });
}
</script>

<template>
    <SettingsShell current="services" :title="t('c_personal.set_nav_services')">
        <template #intro>{{ t('c_personal.svc_intro') }}</template>
        <p><Link class="btn btn--secondary" href="/broadcasts/send">{{ t('c_personal.pbr_link') }}</Link> <span class="muted">{{ t('c_personal.pbr_link_note') }}</span></p>

        <Field :label="t('c_personal.svc_find')">
            <template #control="{ id }"><input :id="id" class="field-input" v-model="find" type="search" maxlength="60" :placeholder="t('c_personal.svc_find_hint')"></template>
        </Field>

        <!-- Open: the steps, in order, in plain words. -->
        <section v-for="p in opened" :key="p.key" ref="openCard" class="app-setting-card settings-tile--open" :aria-labelledby="`svc-${p.key}`">
            <div class="cluster" style="justify-content: space-between">
                <h3 :id="`svc-${p.key}`">{{ p.name }}<span v-if="p.label" class="muted"> · {{ p.label }}</span> <span class="settings-pill" :class="state(p).cls">{{ state(p).word }}</span></h3>
                <Btn variant="ghost" @click="toggle(p)">{{ t('c_personal.svc_close') }}</Btn>
            </div>
            <p>{{ p.does }}</p>
            <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
            <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
            <p v-if="p.saved?.last_status && p.saved.last_status !== 'ok'" class="settings-notice settings-notice--error">{{ p.saved.last_message }}</p>
            <p v-if="RECIPES[p.id]"><a class="btn btn--secondary" :href="`/connections/services/${p.id}/setup`">{{ t('c_personal.rc_start') }}</a></p>

            <ol class="settings-steps">
                <li v-if="p.oauth">
                    <h4>{{ t('c_personal.svc_step_app', { name: p.name }) }}</h4>
                    <p>{{ t('c_personal.svc_step_app_body') }}</p>
                    <p v-if="p.docs"><a class="btn btn--secondary" :href="p.docs" target="_blank" rel="noopener noreferrer">{{ t('c_personal.svc_open_docs', { name: p.name }) }}</a></p>
                    <p>{{ t('c_personal.svc_oauth_redirect') }}</p>
                    <div class="settings-copy"><code>{{ p.redirect_uri }}</code><Btn variant="secondary" @click="copy(p.redirect_uri)">{{ t('c_personal.copy') }}</Btn></div>
                </li>
                <li v-else-if="p.secret && p.docs">
                    <h4>{{ t('c_personal.svc_step_key', { name: p.name }) }}</h4>
                    <p>{{ t('c_personal.svc_step_key_body') }}</p>
                    <p><a class="btn btn--secondary" :href="p.docs" target="_blank" rel="noopener noreferrer">{{ t('c_personal.svc_open_docs', { name: p.name }) }}</a></p>
                </li>
                <li>
                    <h4>{{ t('c_personal.svc_step_enter') }}</h4>
                    <form @submit.prevent="save(p)">
                        <Field v-for="f in p.fields" :key="f.key" :label="f.label">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="form(p).config[f.key]" :name="`${p.key}-${f.key}`" :required="f.required" maxlength="300" autocomplete="off" autocapitalize="off" spellcheck="false" data-1p-ignore data-lpignore="true"></template>
                        </Field>
                        <template v-if="p.secret">
                            <Field :label="p.secret">
                                <template #control="{ id }"><input :id="id" v-model="form(p).secret_value" type="text" class="field-input settings-secret" maxlength="8000" autocomplete="off" autocapitalize="off" spellcheck="false" data-1p-ignore data-lpignore="true" :name="`key-${p.key}`" :required="!p.secret_optional && !form(p).secret_id" :placeholder="form(p).secret_id ? t('c_personal.svc_secret_kept') : t('c_personal.svc_secret_paste')"></template>
                            </Field>
                            <p class="muted">{{ t('c_personal.svc_secret_note') }}</p>
                            <details v-if="secrets.length">
                                <summary>{{ t('c_personal.svc_secret_pick') }}</summary>
                                <Field :label="t('c_personal.svc_pick_secret')">
                                    <template #control="{ id }"><select :id="id" class="select" v-model="form(p).secret_id">
                                            <option value="">{{ t('c_personal.svc_secret_none') }}</option>
                                            <option v-for="sec in secrets" :key="sec.id" :value="sec.id">{{ sec.name }}{{ sec.hint ? ' …' + sec.hint : '' }}</option>
                                        </select></template>
                                </Field>
                            </details>
                        </template>
                        <p v-if="p.stream?.how" class="muted">{{ p.stream.how }}</p>
                        <Btn type="submit" variant="primary" :disabled="busy === p.key">{{ t('c_personal.svc_save') }}</Btn>
                    </form>
                </li>
                <li v-if="p.oauth">
                    <h4>{{ t('c_personal.svc_step_sign_in', { name: p.name }) }}</h4>
                    <p v-if="!p.saved" class="muted">{{ t('c_personal.svc_oauth_save_first') }}</p>
                    <template v-else>
                        <p>{{ p.saved.account_connected ? t('c_personal.svc_oauth_connected') : t('c_personal.svc_step_sign_in_body', { name: p.name }) }}</p>
                        <a class="btn" :class="p.saved.account_connected ? 'btn--secondary' : 'btn--primary'" :href="`/connections/services/${p.key}/oauth/start`">{{ p.saved.account_connected ? t('c_personal.svc_oauth_again') : t('c_personal.svc_sign_in_to', { name: p.name }) }}</a>
                    </template>
                </li>
                <li v-if="!p.reach">
                    <h4>{{ t('c_personal.svc_step_check') }}</h4>
                    <p v-if="!p.saved" class="muted">{{ t('c_personal.svc_check_later') }}</p>
                    <template v-else>
                        <div class="app-setting-actions">
                            <Btn variant="secondary" :disabled="busy === p.key" @click="test(p)">{{ t('c_personal.svc_test') }}</Btn>
                            <Btn v-if="['microsoft', 'google'].includes(p.id) && p.saved.account_connected" variant="secondary" :disabled="busy === p.key" @click="sync(p)">{{ t('c_personal.svc_oauth_sync') }}</Btn>
                        </div>
                        <details v-if="p.actions?.length">
                            <summary>{{ t('c_personal.svc_actions') }}</summary>
                            <form v-for="a in p.actions" :key="a.id" @submit.prevent="act(p, a)">
                                <Field v-for="pa in a.params" :key="pa.key" :label="pa.label">
                                    <template #control="{ id }"><input :id="id" class="field-input" v-model="params(p, a)[pa.key]" :required="pa.required" maxlength="4000"></template>
                                </Field>
                                <Btn type="submit" variant="secondary" :disabled="busy === p.key">{{ a.name }}</Btn>
                                <span v-if="a.method !== 'GET'" class="muted">{{ t('c_personal.svc_action_writes') }}</span>
                            </form>
                            <div v-if="answers[p.key]" role="status">
                                <strong>{{ answers[p.key].name }}: {{ answers[p.key].status }}</strong>
                                <pre style="overflow: auto; max-block-size: 20rem">{{ answers[p.key].text }}</pre>
                            </div>
                        </details>
                    </template>
                </li>
            </ol>

            <template v-if="p.saved">
                <form v-if="p.key === p.id" class="cluster" @submit.prevent="addAnother(p)">
                    <Field :label="t('c_personal.svc_another')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="another[p.id]" maxlength="40" required></template>
                    </Field>
                    <Btn type="submit" variant="secondary">{{ t('c_personal.svc_another_add') }}</Btn>
                </form>
                <p><Btn variant="danger" :disabled="busy === p.key" @click="remove(p)">{{ t('c_personal.svc_remove') }}</Btn></p>
            </template>
        </section>

        <template v-for="s in sections" :key="s.id">
            <h2 class="settings-group-title">{{ s.name }}</h2>
            <div class="settings-tiles">
                <template v-for="p in s.items" :key="p.key">
                    <!-- Closed: a tile with the name, what it does, its state and one button. -->
                    <article class="settings-tile" :aria-labelledby="`svc-${p.key}`">
                        <span class="settings-mark" :class="{ 'settings-mark--ok': p.saved }" aria-hidden="true">{{ p.name.charAt(0) }}</span>
                        <h3 :id="`svc-${p.key}`">{{ p.name }}<span v-if="p.label" class="muted"> · {{ p.label }}</span></h3>
                        <p>{{ p.does }}</p>
                        <p><span class="settings-pill" :class="state(p).cls">{{ state(p).word }}</span></p>
                        <Btn :variant="p.saved ? 'secondary' : 'primary'" @click="toggle(p)">{{ p.saved ? t('c_personal.svc_manage') : t('c_personal.svc_connect') }}</Btn>
                    </article>

                </template>
            </div>
        </template>
        <p v-if="!sections.length" class="muted">{{ t('c_personal.svc_find_none') }}</p>
    </SettingsShell>
</template>
