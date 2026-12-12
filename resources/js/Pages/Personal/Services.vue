<script setup>
import { computed, reactive, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import { csrfFetch } from '@/lib/csrf';
import { RECIPES } from '@/lib/setupRecipes';

const props = defineProps({ providers: Array, groups: Object, secrets: Array });
const { t } = useI18n();
const busy = ref(''), error = ref(''), notice = ref(usePage().props.flash?.status || '');
const blank = p => ({
    config: Object.fromEntries(p.fields.map(f => [f.key, p.saved?.config?.[f.key] || ''])),
    secret_id: p.saved?.secret_id || '', label: p.label || '',
});
const forms = reactive(Object.fromEntries(props.providers.map(p => [p.key, blank(p)])));
const form = p => forms[p.key] || (forms[p.key] = blank(p));
const find = ref('');
const open = reactive({});
const answers = reactive({});
const actionForms = reactive({});
const another = reactive({});

const shown = computed(() => {
    const q = find.value.trim().toLowerCase();
    return props.providers.filter(p => !q || `${p.name} ${p.does} ${p.label || ''}`.toLowerCase().includes(q));
});
const sections = computed(() => Object.entries(props.groups || {}).map(([id, name]) => ({ id, name, items: shown.value.filter(p => p.group === id) })).filter(s => s.items.length));
const isOpen = p => !!find.value.trim() || !!p.saved || !!open[p.key];

async function call(path, method, data) {
    const r = await csrfFetch(`/connections/services${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
    if (!r.ok) throw new Error((await r.json().catch(() => ({}))).message || t('c_personal.failed'));
    return r.status === 204 ? null : r.json();
}
async function run(id, action) {
    busy.value = id; error.value = ''; notice.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = ''; }
}
const refresh = () => router.reload({ only: ['providers'] });
const save = p => run(p.key, async () => { const f = form(p); await call(`/${p.key}`, 'PUT', { config: f.config, secret_id: f.secret_id || null, label: f.label || null }); notice.value = t('c_personal.ws_saved'); refresh(); });
const test = p => run(p.key, async () => { const r = await call(`/${p.key}/test`, 'POST'); notice.value = `${p.name}: ${r.message}`; refresh(); });
const sync = p => run(p.key, async () => { const r = await call(`/${p.key}/sync`, 'POST'); notice.value = `${p.name}: ${r.message}`; refresh(); });
const remove = p => run(p.key, async () => { await call(`/${p.key}`, 'DELETE'); refresh(); });
const act = (p, a) => run(p.key, async () => {
    const r = await call(`/${p.key}/run/${a.id}`, 'POST', { params: actionForms[`${p.key}:${a.id}`] || {} });
    answers[p.key] = { name: a.name, ok: r.ok, status: r.status, text: typeof r.answer === 'string' ? r.answer : JSON.stringify(r.answer, null, 2) };
});
const params = (p, a) => actionForms[`${p.key}:${a.id}`] || (actionForms[`${p.key}:${a.id}`] = {});
/* A further account of the same service: its key is "service.slot". The slot comes from the name the person gives it. */
function addAnother(p) {
    const label = (another[p.id] || '').trim();
    const slot = label.toLowerCase().replace(/[^a-z0-9]/g, '').slice(0, 8);
    if (!slot) return;
    const key = `${p.id}.${slot}`;
    if (key.length > 24 || props.providers.some(x => x.key === key)) { error.value = t('c_personal.svc_another_taken'); return; }
    run(key, async () => { await call(`/${key}`, 'PUT', { config: {}, draft: true, label }); another[p.id] = ''; forms[key] = undefined; open[key] = true; refresh(); });
}
</script>

<template>
    <PageScaffold>
        <template #intro>{{ t('c_personal.svc_intro') }}</template>

        <label>{{ t('c_personal.svc_find') }} <input v-model="find" type="search" maxlength="60"></label>
        <p v-if="notice" role="status">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>

        <template v-for="s in sections" :key="s.id">
            <h2>{{ s.name }}</h2>
            <section v-for="p in s.items" :key="p.key" class="app-setting-card" :aria-labelledby="`svc-${p.key}`">
                <h3 :id="`svc-${p.key}`">{{ p.name }}<span v-if="p.label" class="muted"> · {{ p.label }}</span></h3>
                <p>{{ p.does }} <a v-if="p.docs" :href="p.docs" target="_blank" rel="noopener noreferrer">{{ t('c_personal.svc_docs') }}</a></p>
                <p v-if="RECIPES[p.id]"><a class="btn btn--secondary" :href="`/connections/services/${p.id}/setup`">{{ t('c_personal.rc_start') }}</a></p>
                <p>
                    <strong>{{ p.saved ? t('c_personal.svc_saved') : t('c_personal.svc_not_connected') }}</strong>
                    <span v-if="p.saved?.last_status" :class="p.saved.last_status === 'ok' ? '' : 'field-error'"> · {{ p.saved.last_message }}</span>
                    <button v-if="!isOpen(p)" type="button" class="btn btn--secondary" @click="open[p.key] = true">{{ t('c_personal.svc_set_up') }}</button>
                </p>
                <template v-if="isOpen(p)">
                    <form @submit.prevent="save(p)">
                        <label v-for="f in p.fields" :key="f.key">{{ f.label }}
                            <input v-model="form(p).config[f.key]" :required="f.required" maxlength="300" autocomplete="off">
                        </label>
                        <label v-if="p.secret">{{ p.secret }}
                            <select v-model="form(p).secret_id" :required="!p.secret_optional">
                                <option value="">{{ t('c_personal.svc_pick_secret') }}</option>
                                <option v-for="sec in secrets" :key="sec.id" :value="sec.id">{{ sec.name }} ({{ sec.provider }}{{ sec.hint ? ' …' + sec.hint : '' }})</option>
                            </select>
                        </label>
                        <p v-if="p.secret && !secrets.length" class="muted">{{ t('c_personal.svc_no_secrets') }} <a href="/connections">{{ t('c_personal.svc_open_vault') }}</a></p>
                        <template v-if="p.oauth">
                            <p class="muted">{{ t('c_personal.svc_oauth_redirect') }} <code>{{ p.redirect_uri }}</code></p>
                            <p v-if="p.saved">
                                <strong>{{ p.saved.account_connected ? t('c_personal.svc_oauth_connected') : t('c_personal.svc_oauth_not_connected') }}</strong>
                                <a class="btn btn--secondary" :href="`/connections/services/${p.key}/oauth/start`">{{ p.saved.account_connected ? t('c_personal.svc_oauth_again') : t('c_personal.svc_oauth_connect') }}</a>
                            </p>
                            <p v-else class="muted">{{ t('c_personal.svc_oauth_save_first') }}</p>
                        </template>
                        <p v-if="p.stream?.how" class="muted">{{ p.stream.how }}</p>
                        <div class="app-setting-actions">
                            <button class="btn btn--primary" :disabled="busy === p.key">{{ t('c_personal.svc_save') }}</button>
                            <button v-if="p.saved" type="button" class="btn btn--secondary" :disabled="busy === p.key" @click="test(p)">{{ t('c_personal.svc_test') }}</button>
                            <button v-if="['microsoft', 'google'].includes(p.id) && p.saved?.account_connected" type="button" class="btn btn--secondary" :disabled="busy === p.key" @click="sync(p)">{{ t('c_personal.svc_oauth_sync') }}</button>
                            <button v-if="p.saved" type="button" class="btn btn--secondary" :disabled="busy === p.key" @click="remove(p)">{{ t('c_personal.svc_remove') }}</button>
                        </div>
                    </form>
                    <div v-if="p.saved && p.actions?.length">
                        <h4>{{ t('c_personal.svc_actions') }}</h4>
                        <form v-for="a in p.actions" :key="a.id" class="cluster" @submit.prevent="act(p, a)">
                            <label v-for="pa in a.params" :key="pa.key">{{ pa.label }} <input v-model="params(p, a)[pa.key]" :required="pa.required" maxlength="4000"></label>
                            <button class="btn btn--secondary" :disabled="busy === p.key">{{ a.name }}</button>
                            <span v-if="a.method !== 'GET'" class="muted">{{ t('c_personal.svc_action_writes') }}</span>
                        </form>
                        <div v-if="answers[p.key]" role="status">
                            <strong>{{ answers[p.key].name }}: {{ answers[p.key].status }}</strong>
                            <pre style="overflow: auto; max-block-size: 20rem">{{ answers[p.key].text }}</pre>
                        </div>
                    </div>
                    <form v-if="p.key === p.id && p.saved" class="cluster" @submit.prevent="addAnother(p)">
                        <label>{{ t('c_personal.svc_another') }} <input v-model="another[p.id]" maxlength="40" required></label>
                        <button class="btn btn--secondary">{{ t('c_personal.svc_another_add') }}</button>
                    </form>
                </template>
            </section>
        </template>
    </PageScaffold>
</template>
