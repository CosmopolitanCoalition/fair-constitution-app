<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import Stepper from '@/Components/Ui/Stepper.vue';
import { csrfFetch } from '@/lib/csrf';
import { RECIPES } from '@/lib/setupRecipes';

const props = defineProps({ provider: Object, secrets: Array });
const { t } = useI18n();
const id = props.provider.id, steps = RECIPES[id] || [];
const cfg = reactive(Object.fromEntries(props.provider.fields.map(f => [f.key, props.provider.saved?.config?.[f.key] || ''])));
const secretId = ref(props.provider.saved?.secret_id || '');
const ticked = ref(JSON.parse(localStorage.getItem(`rc_${id}`) || '[]'));
const busy = ref(false), error = ref(''), notice = ref(''), found = ref(null);

const connected = computed(() => props.provider.saved?.last_status === 'ok');
function done(s) {
    if (s.kind === 'secret') return props.secrets.length > 0;
    if (s.kind === 'connect') return connected.value;
    if (s.kind === 'pick') return !!props.provider.saved?.config?.tv_entity;
    return ticked.value.includes(s.key);
}
const firstOpen = () => Math.max(0, steps.findIndex(s => !done(s)));
const at = ref(firstOpen());
const step = computed(() => steps[at.value]);
const bar = computed(() => steps.map((s, i) => ({ label: t(`c_personal.rc_${id}_${s.key}_t`), state: i === at.value ? 'active' : done(s) ? 'done' : 'pending' })));

async function call(path, method, data) {
    const r = await csrfFetch(`/connections/services/${id}${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
    if (!r.ok) throw new Error((await r.json().catch(() => ({}))).message || t('c_personal.failed'));
    return r.status === 204 ? null : r.json();
}
async function run(action) {
    busy.value = true; error.value = ''; notice.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const reload = () => new Promise(ok => router.reload({ only: ['provider', 'secrets'], onFinish: ok }));
const save = () => call('', 'PUT', { config: { ...cfg }, secret_id: secretId.value || null });
const connect = () => run(async () => { await save(); const r = await call('/test', 'POST'); notice.value = r.message; await reload(); if (r.ok) next(); });
const loadEntities = () => run(async () => { found.value = await call('/entities', 'GET'); });
const pick = entity => run(async () => { cfg.tv_entity = entity; await save(); await call('/test', 'POST'); await reload(); next(); });
function next() {
    const s = step.value;
    if (s.kind === 'read' && !ticked.value.includes(s.key)) {
        ticked.value.push(s.key);
        localStorage.setItem(`rc_${id}`, JSON.stringify(ticked.value));
    }
    go(at.value + 1);
}
function go(i) {
    at.value = Math.min(Math.max(i, 0), steps.length - 1);
    notice.value = ''; error.value = '';
    if (step.value.kind === 'pick' && connected.value) loadEntities();
}
onMounted(() => go(at.value));
</script>

<template>
    <PageScaffold :title="t('c_personal.rc_title', { name: provider.name })">
        <Stepper :steps="bar" />
        <section class="app-setting-card" aria-live="polite">
            <h2>{{ t(`c_personal.rc_${id}_${step.key}_t`) }}</h2>
            <p>{{ t(`c_personal.rc_${id}_${step.key}_b`) }}</p>
            <p v-if="step.link"><a :href="step.link" target="_blank" rel="noopener noreferrer">{{ t('c_personal.rc_guide') }}</a></p>

            <template v-if="step.kind === 'secret'">
                <p><a href="/connections">{{ t('c_personal.svc_open_vault') }}</a></p>
                <button type="button" class="btn btn--secondary" :disabled="busy" @click="reload">{{ t('c_personal.rc_check_again') }}</button>
            </template>

            <form v-if="step.kind === 'connect'" @submit.prevent="connect">
                <label v-for="f in provider.fields.filter(x => x.key !== 'tv_entity')" :key="f.key">{{ f.label }}<input v-model="cfg[f.key]" :required="f.required" maxlength="300"></label>
                <label>{{ provider.secret }}
                    <select v-model="secretId" required>
                        <option value="">{{ t('c_personal.svc_pick_secret') }}</option>
                        <option v-for="s in secrets" :key="s.id" :value="s.id">{{ s.name }}</option>
                    </select>
                </label>
                <button class="btn btn--primary" :disabled="busy">{{ t('c_personal.rc_connect') }}</button>
            </form>

            <template v-if="step.kind === 'pick'">
                <p v-if="!connected">{{ t('c_personal.rc_connect_first') }}</p>
                <template v-else-if="found">
                    <p>{{ t('c_personal.rc_found', { n: found.switchable }) }}</p>
                    <p v-if="!found.players.length">{{ t('c_personal.rc_no_players') }}</p>
                    <button v-for="p in found.players" :key="p.id" type="button" class="btn btn--secondary" :disabled="busy" :aria-pressed="cfg.tv_entity === p.id" @click="pick(p.id)">{{ p.name }}</button>
                </template>
                <button v-if="connected" type="button" class="btn btn--secondary" :disabled="busy" @click="loadEntities">{{ t('c_personal.rc_check_again') }}</button>
            </template>

            <div class="app-setting-actions">
                <button type="button" class="btn btn--secondary" :disabled="at === 0" @click="go(at - 1)">{{ t('c_personal.rc_back') }}</button>
                <button v-if="at < steps.length - 1" type="button" class="btn btn--primary" @click="next">{{ t('c_personal.rc_next') }}</button>
                <a v-else class="btn btn--primary" href="/connections/services">{{ t('c_personal.rc_finish') }}</a>
            </div>
            <p v-if="notice" role="status">{{ notice }}</p>
            <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        </section>
    </PageScaffold>
</template>
