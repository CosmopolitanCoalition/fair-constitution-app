<script setup>
/**
 * Lane media-details (W-0727): the details page of the media library.
 *
 * The person starts a lookup run over the items of their media folder. The run reads the folder,
 * then looks up one item at a time at an online catalogue with the person's own key. The page
 * shows the real counts, the time spent and the time left once it can be measured. Each item shows
 * its poster, plot and people. "Wrong match" lets the person pick another result or clear it.
 * With no key the page says so, and the library works as before.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';

const { t } = useI18n();
const run = ref({ state: 'none', found: 0, looked: 0, left: 0, elapsed: null, seconds_left: null, resume_at: null, message: null, key: true, folder: true, provider: { name: '', kinds: [], attribution: null } });
const list = ref({ total: 0, items: [] });
const canChange = ref(true);
const kind = ref('');
const error = ref(''), notice = ref(''), busy = ref(false);
const fixing = ref(null), q = ref(''), results = ref(null);
let timer = null;

const active = computed(() => ['finding', 'looking', 'waiting'].includes(run.value.state));

const JSON_HEAD = { Accept: 'application/json', 'Content-Type': 'application/json' };
async function api(path, method = 'GET', body = null) {
    const r = method === 'GET'
        ? await fetch(path, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        : await csrfFetch(path, { method, headers: JSON_HEAD, body: body ? JSON.stringify(body) : null });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}
async function act(fn, done = '') {
    busy.value = true; error.value = ''; notice.value = '';
    try { await fn(); if (done) notice.value = done; } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

async function load(more = false) {
    const offset = more ? list.value.items.length : 0;
    const out = await api(`/workspace/media/details/state?kind=${encodeURIComponent(kind.value)}&offset=${offset}`);
    run.value = out.run;
    canChange.value = out.can_change !== false;
    list.value = more ? { total: out.list.total, items: [...list.value.items, ...out.list.items] } : out.list;
}
const refresh = () => act(() => load());
const start = () => act(async () => { run.value = (await api('/workspace/media/details/start', 'POST')).run; await load(); }, t('c_personal.mdt_started'));
const stop = () => act(async () => { run.value = (await api('/workspace/media/details/stop', 'POST')).run; }, t('c_personal.mdt_stopped'));
const setKind = k => { kind.value = k; refresh(); };

function replace(item) {
    const i = list.value.items.findIndex(x => x.id === item.id);
    if (i >= 0) list.value.items.splice(i, 1, item);
}
function openFix(item) { fixing.value = item.id; q.value = item.query_year ? `${item.query} (${item.query_year})` : item.query; results.value = null; }
const closeFix = () => { fixing.value = null; results.value = null; };
const search = item => act(async () => {
    results.value = (await api(`/workspace/media/details/${item.id}/candidates?q=${encodeURIComponent(q.value.trim())}`)).results;
});
const use = (item, choice) => act(async () => { replace((await api(`/workspace/media/details/${item.id}/match`, 'POST', { ref: choice })).item); closeFix(); }, t('c_personal.mdt_replaced'));
const clear = item => act(async () => { replace((await api(`/workspace/media/details/${item.id}/clear`, 'POST')).item); closeFix(); }, t('c_personal.mdt_cleared'));

/* Times as the person reads them. Only measured values are shown. */
function span(sec) {
    const s = Math.max(0, Math.round(Number(sec) || 0));
    return s >= 60 ? t('c_personal.mdt_minutes', { m: Math.floor(s / 60), s: s % 60 }) : t('c_personal.mdt_seconds', { s });
}
const resumeAt = computed(() => run.value.resume_at ? new Date(run.value.resume_at).toLocaleTimeString() : '');
const canLookUp = it => run.value.provider.kinds.includes(it.kind);

onMounted(() => {
    refresh();
    // While a run goes on, the counts are read again every few seconds.
    timer = setInterval(() => { if (active.value && !busy.value) load().catch(() => {}); }, 4000);
});
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <MePage :title="t('c_personal.mdt_title')">
        <template #intro>{{ t('c_personal.mdt_intro') }}</template>
        <template #actions><Link href="/workspace/media" class="btn btn--ghost btn--sm">{{ t('c_personal.mdt_back') }}</Link></template>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <p v-if="notice" role="status" class="muted">{{ notice }}</p>

        <section class="app-setting-card" aria-labelledby="mdt-run">
            <h2 id="mdt-run">{{ t('c_personal.mdt_run_h') }}</h2>
            <p v-if="!run.key">
                {{ t('c_personal.mdt_no_key', { name: run.provider.name }) }}
                <a href="/connections/services/tmdb/setup">{{ t('c_personal.mdt_add_key') }}</a>
            </p>
            <p v-if="!run.folder">
                {{ t('c_personal.mdt_no_folder') }} <a href="/connections/services">{{ t('c_personal.mdt_connect') }}</a>
            </p>
            <p role="status">
                {{ run.state === 'waiting' ? t('c_personal.mdt_state_waiting', { time: resumeAt }) : t(`c_personal.mdt_state_${run.state}`) }}
                <span v-if="run.message"> {{ run.message }}</span>
            </p>
            <ul class="mdt-facts">
                <li>{{ t('c_personal.mdt_found', { n: run.found }) }}</li>
                <li>{{ t('c_personal.mdt_looked', { n: run.looked }) }}</li>
                <li>{{ t('c_personal.mdt_left', { n: run.left }) }}</li>
                <li v-if="run.elapsed !== null">{{ t('c_personal.mdt_elapsed', { t: span(run.elapsed) }) }}</li>
                <li v-if="run.left > 0">{{ run.seconds_left === null ? t('c_personal.mdt_time_left_unknown') : t('c_personal.mdt_time_left', { t: span(run.seconds_left) }) }}</li>
            </ul>
            <div class="cluster">
                <Btn variant="primary" :disabled="busy || !canChange || !run.key || !run.folder" @click="start">{{ t('c_personal.mdt_start') }}</Btn>
                <Btn v-if="active" variant="secondary" :disabled="busy || !canChange" @click="stop">{{ t('c_personal.mdt_stop') }}</Btn>
            </div>
        </section>

        <section class="app-setting-card" aria-labelledby="mdt-list">
            <h2 id="mdt-list">{{ t('c_personal.mdt_list_h') }}</h2>
            <div class="cluster" role="group">
                <Btn v-for="k in ['', 'film', 'show', 'album']" :key="k" variant="secondary" :pressed="kind === k" @click="setKind(k)">
                    {{ t(`c_personal.mdt_kind_${k || 'all'}`) }}
                </Btn>
            </div>
            <p v-if="kind === 'album'" class="muted">{{ t('c_personal.mdt_album_note') }}</p>
            <p v-if="!list.items.length" class="muted">{{ t('c_personal.mdt_none') }}</p>
            <ul class="mdt-items">
                <li v-for="it in list.items" :key="it.id" class="mdt-item">
                    <img v-if="it.poster" :src="it.poster" :alt="t('c_personal.mdt_poster_alt', { name: it.title || it.name })" loading="lazy" class="mdt-poster">
                    <div class="mdt-body">
                        <h3>{{ it.title || it.query }}<span v-if="it.year || it.query_year"> ({{ it.year || it.query_year }})</span></h3>
                        <p class="muted">{{ it.path }} · {{ t(`c_personal.mdt_st_${it.state}`) }}</p>
                        <p v-if="it.artist">{{ t('c_personal.mdt_artist') }}: {{ it.artist }}</p>
                        <p v-if="it.plot">{{ it.plot }}</p>
                        <p v-if="it.people.length">
                            {{ t('c_personal.mdt_people') }}:
                            {{ it.people.map(p => p.role ? `${p.name} (${p.role})` : p.name).join(', ') }}
                        </p>
                        <div v-if="canChange && canLookUp(it) && run.key" class="cluster">
                            <Btn v-if="fixing !== it.id" variant="secondary" :disabled="busy" @click="openFix(it)">{{ t('c_personal.mdt_wrong') }}</Btn>
                            <Btn v-if="it.state !== 'cleared' && it.state !== 'pending'" variant="secondary" :disabled="busy" @click="clear(it)">{{ t('c_personal.mdt_clear') }}</Btn>
                        </div>
                        <div v-if="fixing === it.id" class="mdt-fix">
                            <form class="cluster" role="search" @submit.prevent="search(it)">
                                <Field :label="t('c_personal.mdt_search_label')">
                                    <template #control="{ id }"><input :id="id" v-model="q" type="search" class="field-input" maxlength="200"></template>
                                </Field>
                                <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.mdt_search') }}</Btn>
                                <Btn variant="secondary" @click="closeFix">{{ t('c_personal.mdt_cancel') }}</Btn>
                            </form>
                            <p v-if="results && !results.length" class="muted">{{ t('c_personal.mdt_no_results') }}</p>
                            <ul v-if="results && results.length" class="ws-list">
                                <li v-for="r in results" :key="r.ref">
                                    <strong>{{ r.title }}</strong><span v-if="r.year"> ({{ r.year }})</span>
                                    <span v-if="r.summary" class="muted"> {{ r.summary }}</span>
                                    <Btn variant="secondary" :disabled="busy" @click="use(it, r.ref)">{{ t('c_personal.mdt_use') }}</Btn>
                                </li>
                            </ul>
                        </div>
                    </div>
                </li>
            </ul>
            <Btn v-if="list.items.length < list.total" variant="secondary" :disabled="busy" @click="act(() => load(true))">{{ t('c_personal.mdt_more') }}</Btn>
        </section>

        <!-- The catalogue's terms ask for this line on the page that shows its details. -->
        <section v-if="run.provider.attribution" class="app-setting-card" aria-labelledby="mdt-credit">
            <h2 id="mdt-credit">{{ t('c_personal.mdt_attribution_h') }}</h2>
            <p>
                {{ run.provider.attribution.text }}
                <a v-if="run.provider.attribution.link" :href="run.provider.attribution.link" rel="noopener noreferrer" target="_blank">{{ run.provider.name }}</a>
            </p>
        </section>
    </MePage>
</template>

<style scoped>
.mdt-facts { list-style: none; padding: 0; display: flex; flex-wrap: wrap; gap: 0.5rem 1.5rem; }
.mdt-items { list-style: none; padding: 0; display: grid; gap: 1rem; }
.mdt-item { display: flex; gap: 1rem; align-items: flex-start; }
.mdt-poster { width: 6rem; border-radius: 0.5rem; flex: none; }
.mdt-body { flex: 1; min-width: 0; overflow-wrap: anywhere; }
.mdt-body h3 { margin: 0 0 0.25rem; }
.mdt-fix { margin-top: 0.5rem; }
</style>
