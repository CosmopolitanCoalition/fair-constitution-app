<script setup>
/**
 * Lane media-details (W-0727): the details page of the media library.
 *
 * The person starts a lookup run over the items of their media folder. The run reads the folder,
 * then looks up one item at a time at an online catalogue with the person's own key. The page
 * shows the real counts, the time spent and the time left once it can be measured. Each item shows
 * its poster, plot and people. "Wrong match" lets the person pick another result or clear it.
 * With no key the page says so, and the library works as before.
 *
 * Lane media (W-0727): two sources. Films and shows come from the film catalogue with the person's
 * own key. Albums and artists come from a music catalogue that needs no key; the person turns it
 * on with one switch, because the names of their albums are sent to it.
 *
 * Lane R1 redesign: one head with the kind filter as its one row of tabs; the lookup card; the items
 * as rows with the poster at the start and the actions at the row end.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import { csrfFetch } from '@/lib/csrf';
import { listText } from '@/lib/listText.js';

const { t, locale } = useI18n();
const lang = () => (locale.value === 'en-XA' ? 'en' : locale.value);
const run = ref({ state: 'none', found: 0, looked: 0, left: 0, elapsed: null, seconds_left: null, resume_at: null, message: null, key: true, ready: true, kinds: [], sources: [], folder: true, provider: { name: '', kinds: [], attribution: null } });
const list = ref({ total: 0, items: [] });
const canChange = ref(true);
const kind = ref('');
const error = ref(''), notice = ref(''), busy = ref(false);
const fixing = ref(null), q = ref(''), results = ref(null);
let timer = null;

const active = computed(() => ['finding', 'looking', 'waiting'].includes(run.value.state));
const KINDS = [
    { k: '', icon: 'layout' },
    { k: 'film', icon: 'film' },
    { k: 'show', icon: 'tv' },
    { k: 'album', icon: 'music' },
];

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
const setSource = (src, on) => act(async () => { run.value = (await api('/workspace/media/details/source', 'POST', { id: src.id, on })).run; }, t(on ? 'c_personal.mdt_src_on_done' : 'c_personal.mdt_src_off_done'));
/* The facts about an artist as one line: the kind, the country, the years, the styles. */
function artistLine(a) {
    const parts = [];
    if (a.kind) parts.push(t(`c_personal.mdt_artist_kind_${a.kind}`));
    if (a.country) parts.push(a.country);
    if (a.begin && (a.end || a.ended)) parts.push(a.end ? t('c_personal.mdt_artist_years', { from: a.begin, to: a.end }) : t('c_personal.mdt_artist_since_ended', { from: a.begin }));
    else if (a.begin) parts.push(t('c_personal.mdt_artist_since', { from: a.begin }));
    if (a.styles?.length) parts.push(listText(a.styles));
    return parts.join(' · ');
}
const credits = computed(() => (run.value.sources || []).filter(s => s.attribution));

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
const resumeAt = computed(() => run.value.resume_at ? new Date(run.value.resume_at).toLocaleTimeString(lang()) : '');
const canLookUp = it => (run.value.kinds || []).includes(it.kind);
// The chip of the run and of an item: a word and a mark, never a colour alone.
const runChip = computed(() => {
    const s = run.value.state;
    if (s === 'done') return { tone: 'ok', icon: 'check' };
    if (s === 'failed') return { tone: 'warn', icon: 'alert-triangle' };
    if (active.value) return { tone: 'info', icon: 'clock' };
    return { tone: 'muted', icon: 'info' };
});
const itemChip = s => (s === 'matched' || s === 'picked' ? { tone: 'ok', icon: 'check' } : s === 'failed' || s === 'none' ? { tone: 'warn', icon: 'alert-triangle' } : { tone: 'muted', icon: s === 'pending' ? 'clock' : 'x' });

onMounted(() => {
    refresh();
    // While a run goes on, the counts are read again every few seconds.
    timer = setInterval(() => { if (active.value && !busy.value) load().catch(() => {}); }, 4000);
});
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <MePage page="workspace-media-details" :title="t('c_personal.mdt_title')">
        <template #intro>{{ t('c_personal.mdt_intro') }}</template>
        <template #actions>
            <Btn v-if="!active" variant="primary" size="sm" :disabled="busy || !canChange || !run.ready || !run.folder" @click="start"><Icon name="play" size="sm" />{{ t('c_personal.mdt_start') }}</Btn>
            <Btn v-else variant="secondary" size="sm" :disabled="busy || !canChange" @click="stop"><Icon name="stop" size="sm" />{{ t('c_personal.mdt_stop') }}</Btn>
            <Link href="/workspace/media" class="btn btn--ghost btn--sm"><Icon name="arrow-left" size="sm" />{{ t('c_personal.mdt_back') }}</Link>
        </template>
        <template #tabs>
            <div class="me-seg" role="group" :aria-label="t('c_personal.mdt_list_h')">
                <Btn v-for="x in KINDS" :key="x.k" :variant="kind === x.k ? 'primary' : 'secondary'" :pressed="kind === x.k" :disabled="busy" @click="setKind(x.k)">
                    <Icon :name="kind === x.k ? 'check' : x.icon" size="sm" />{{ t(`c_personal.mdt_kind_${x.k || 'all'}`) }}
                </Btn>
            </div>
        </template>

        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <p v-if="notice" role="status" class="frame-chip frame-chip--ok mdt-note"><Icon name="check" size="sm" />{{ notice }}</p>

        <section class="frame-card" aria-labelledby="mdt-run">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="refresh-cw" size="sm" /></span><h2 id="mdt-run">{{ t('c_personal.mdt_run_h') }}</h2></div>
            <EmptyState v-if="!run.ready" icon="key" :title="t('c_me_routines.mdt_no_key_t')" :body="t('c_personal.mdt_no_key', { name: run.provider.name })">
                <Link href="/connections/services/tmdb/setup" class="btn btn--ghost btn--sm"><Icon name="key" size="sm" />{{ t('c_personal.mdt_add_key') }}</Link>
            </EmptyState>
            <EmptyState v-if="!run.folder" icon="folder" :title="t('c_personal.mdt_no_folder')" :body="t('c_me_routines.mdt_no_folder_body')">
                <Link href="/connections/services" class="btn btn--ghost btn--sm"><Icon name="plug" size="sm" />{{ t('c_personal.mdt_connect') }}</Link>
            </EmptyState>
            <p role="status" class="frame-chip" :class="`frame-chip--${runChip.tone}`">
                <Icon :name="runChip.icon" size="sm" />{{ run.state === 'waiting' ? t('c_personal.mdt_state_waiting', { time: resumeAt }) : t(`c_personal.mdt_state_${run.state}`) }}
            </p>
            <p v-if="run.message" class="frame-row-s">{{ run.message }}</p>
            <ul class="me-counts">
                <li class="frame-chip frame-chip--muted"><Icon name="folder" size="sm" />{{ t('c_personal.mdt_found', { n: run.found }) }}</li>
                <li class="frame-chip frame-chip--muted"><Icon name="check" size="sm" />{{ t('c_personal.mdt_looked', { n: run.looked }) }}</li>
                <li class="frame-chip frame-chip--muted"><Icon name="list-checks" size="sm" />{{ t('c_personal.mdt_left', { n: run.left }) }}</li>
                <li v-if="run.elapsed !== null" class="frame-chip frame-chip--muted"><Icon name="clock" size="sm" />{{ t('c_personal.mdt_elapsed', { t: span(run.elapsed) }) }}</li>
                <li v-if="run.left > 0" class="frame-chip frame-chip--muted"><Icon name="clock" size="sm" />{{ run.seconds_left === null ? t('c_personal.mdt_time_left_unknown') : t('c_personal.mdt_time_left', { t: span(run.seconds_left) }) }}</li>
            </ul>
        </section>

        <section v-if="run.sources.length" class="frame-card" aria-labelledby="mdt-src">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plug" size="sm" /></span><h2 id="mdt-src">{{ t('c_personal.mdt_src_h') }}</h2></div>
            <ul class="frame-list">
                <li v-for="s in run.sources" :key="s.id" class="frame-row mdt-row" :data-source="s.id">
                    <div class="frame-row-main">
                        <span class="frame-row-t">{{ s.name }}</span>
                        <span class="frame-row-s">{{ listText(s.kinds.map(k => t(`c_personal.mdt_kind_${k}`))) }}</span>
                        <CheckboxField v-if="s.switch" :model-value="s.on" :disabled="busy || !canChange" @update:model-value="on => setSource(s, on)">{{ t('c_personal.mdt_src_switch', { name: s.name }) }}</CheckboxField>
                        <span v-if="s.switch" class="frame-row-s">{{ t('c_personal.mdt_src_switch_note', { name: s.name }) }}</span>
                    </div>
                    <div class="frame-row-end">
                        <span class="frame-chip" :class="s.on ? 'frame-chip--ok' : 'frame-chip--muted'"><Icon :name="s.on ? 'check' : 'x'" size="sm" />{{ s.on ? t('c_personal.mdt_src_ready') : s.switch ? t('c_personal.mdt_src_off') : t('c_personal.mdt_src_no_key') }}</span>
                        <Link v-if="!s.switch && !s.on" :href="`/connections/services/${s.id}/setup`" class="btn btn--ghost btn--sm"><Icon name="key" size="sm" />{{ t('c_personal.mdt_add_key') }}</Link>
                    </div>
                </li>
            </ul>
        </section>

        <section class="frame-card" aria-labelledby="mdt-list">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="film" size="sm" /></span><h2 id="mdt-list">{{ t('c_personal.mdt_list_h') }}</h2></div>
            <p v-if="kind === 'album'" class="frame-row-s">{{ t('c_personal.mdt_album_note2') }}</p>
            <EmptyState v-if="!list.items.length" icon="film" :title="t('c_me_routines.mdt_none_t')" :body="t('c_personal.mdt_none')">
                <Btn v-if="canChange && run.ready && run.folder && !active" variant="ghost" size="sm" :disabled="busy" @click="start"><Icon name="play" size="sm" />{{ t('c_personal.mdt_start') }}</Btn>
            </EmptyState>
            <ul v-else class="frame-list">
                <li v-for="it in list.items" :key="it.id" class="frame-row mdt-row">
                    <img v-if="it.poster" :src="it.poster" :alt="t('c_personal.mdt_poster_alt', { name: it.title || it.name })" loading="lazy" class="me-thumb mdt-poster">
                    <span v-else class="frame-mk sp-me mdt-poster mdt-noposter" aria-hidden="true"><Icon :name="it.kind === 'album' ? 'music' : it.kind === 'show' ? 'tv' : 'film'" size="sm" /></span>
                    <div class="frame-row-main">
                        <span class="frame-row-t">{{ it.title || it.query }}<template v-if="it.year || it.query_year"> ({{ it.year || it.query_year }})</template></span>
                        <span class="frame-row-s">{{ it.path }}</span>
                        <span v-if="it.artist" class="frame-row-s">{{ t('c_personal.mdt_artist') }}: {{ it.artist }}</span>
                        <span v-if="it.artist_info && artistLine(it.artist_info)" class="frame-row-s" data-artist-info>{{ t('c_personal.mdt_artist_about', { name: it.artist_info.name }) }}: {{ artistLine(it.artist_info) }}</span>
                        <span v-if="it.artist_info?.note" class="frame-row-s">{{ it.artist_info.note }}</span>
                        <span v-if="it.picture_late" class="frame-row-s" data-picture-late>{{ t('c_me_routines.mdt_picture_late') }}</span>
                        <p v-if="it.plot" class="mdt-plot">{{ it.plot }}</p>
                        <p v-if="it.people.length" class="frame-row-s">
                            {{ t('c_personal.mdt_people') }}:
                            {{ listText(it.people.map(p => p.role ? `${p.name} (${p.role})` : p.name)) }}
                        </p>
                        <div v-if="fixing === it.id" class="mdt-fix">
                            <form class="mdt-form" role="search" @submit.prevent="search(it)">
                                <Field :label="t('c_personal.mdt_search_label')">
                                    <template #control="{ id }"><input :id="id" v-model="q" type="search" class="field-input" maxlength="200"></template>
                                </Field>
                                <Btn type="submit" variant="primary" :disabled="busy"><Icon name="search" size="sm" />{{ t('c_personal.mdt_search') }}</Btn>
                                <Btn variant="secondary" @click="closeFix">{{ t('c_personal.mdt_cancel') }}</Btn>
                            </form>
                            <p v-if="results && !results.length" class="frame-row-s">{{ t('c_personal.mdt_no_results') }}</p>
                            <ul v-if="results && results.length" class="frame-list">
                                <li v-for="r in results" :key="r.ref" class="frame-row mdt-row">
                                    <span class="frame-row-main">
                                        <span class="frame-row-t">{{ r.title }}<template v-if="r.year"> ({{ r.year }})</template></span>
                                        <span v-if="r.summary" class="frame-row-s">{{ r.summary }}</span>
                                    </span>
                                    <span class="frame-row-end">
                                        <Btn variant="secondary" size="sm" :disabled="busy" :aria-label="t('c_me_routines.mdt_use_one', { name: r.title })" @click="use(it, r.ref)"><Icon name="check" size="sm" />{{ t('c_personal.mdt_use') }}</Btn>
                                    </span>
                                </li>
                            </ul>
                        </div>
                    </div>
                    <div class="frame-row-end">
                        <span class="frame-chip" :class="`frame-chip--${itemChip(it.state).tone}`"><Icon :name="itemChip(it.state).icon" size="sm" />{{ t(`c_personal.mdt_st_${it.state}`) }}</span>
                        <template v-if="canChange && canLookUp(it)">
                            <Btn v-if="fixing !== it.id" variant="secondary" size="sm" :disabled="busy" :aria-label="t('c_me_routines.mdt_wrong_one', { name: it.title || it.query })" @click="openFix(it)"><Icon name="search" size="sm" />{{ t('c_personal.mdt_wrong') }}</Btn>
                            <Btn v-if="it.state !== 'cleared' && it.state !== 'pending'" variant="ghost" size="sm" :disabled="busy" :aria-label="t('c_me_routines.mdt_clear_one', { name: it.title || it.query })" @click="clear(it)"><Icon name="x" size="sm" />{{ t('c_personal.mdt_clear') }}</Btn>
                        </template>
                    </div>
                </li>
            </ul>
            <div v-if="list.items.length < list.total" class="frame-card-foot">
                <Btn variant="secondary" :disabled="busy" @click="act(() => load(true))"><Icon name="chevron-down" size="sm" />{{ t('c_personal.mdt_more') }}</Btn>
            </div>
        </section>

        <!-- The catalogue's terms ask for this line on the page that shows its details. -->
        <section v-if="credits.length" class="frame-card" aria-labelledby="mdt-credit">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="info" size="sm" /></span><h2 id="mdt-credit">{{ t('c_personal.mdt_attribution_h') }}</h2></div>
            <p v-for="s in credits" :key="s.id">
                {{ s.attribution.text }}
                <a v-if="s.attribution.link" :href="s.attribution.link" rel="noopener noreferrer" target="_blank">{{ s.name }}</a>
            </p>
        </section>
    </MePage>
</template>

<style scoped>
.mdt-note { margin: 0; }
.mdt-row { align-items: flex-start; flex-wrap: wrap; }
.mdt-row > .frame-row-main { flex: 1 1 16rem; gap: var(--space-1); }
.mdt-poster { inline-size: 5rem; }
.mdt-noposter { block-size: 5rem; display: inline-flex; align-items: center; justify-content: center; border-radius: var(--radius-sm); flex: none; }
.mdt-plot { margin: var(--space-1) 0 0; overflow-wrap: anywhere; }
.mdt-fix { margin-block-start: var(--space-3); padding-block-start: var(--space-3); border-block-start: 1px solid var(--gov-border); }
.mdt-form { display: flex; flex-wrap: wrap; gap: var(--space-3); align-items: flex-end; }
.mdt-form .field { flex: 1 1 14rem; margin: 0; }
@media (max-width: 40rem) { .mdt-poster, .mdt-noposter { inline-size: 3.5rem; block-size: auto; } }
</style>
