<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { backTo, cameFrom, goDown, shelf } from '@/lib/mediaTrail';
import { sayToPage, useSpoken } from '@/lib/spokenAct';
import { mediaSrc, playItem, player } from '@/lib/player';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
// Lane labels-projects (W-0604): the label filter of this list and the labels on each row.
import LabelFilter from '@/Components/Labels/LabelFilter.vue';
import ItemLabels from '@/Components/Labels/ItemLabels.vue';
// folders-books lane (W-0605): the library the list shows, and the person's libraries.
import GroupingBar from '@/Components/Personal/GroupingBar.vue';
import GroupingMove from '@/Components/Personal/GroupingMove.vue';
// Lane main-media: on a helper box, the owner's own library on the main box is a second source.
import { csrfFetch } from '@/lib/csrf';
import { HERE, MAIN, mainFault, mainPlayItem, mainPlayList, parentPath, sourceChoices } from '@/lib/mainMedia';
const library = ref('all'), libraries = ref([]);
const props = defineProps({ main_box: { type: Object, default: null }, here: { type: Boolean, default: true } });
const sources = computed(() => sourceChoices(props.main_box));
// A box with no media folder of its own opens the library of the main box at once.
const source = ref(props.main_box && !props.here ? MAIN : HERE);
const onMain = computed(() => source.value === MAIN && !!props.main_box);
const busy = ref(false);

const { t } = useI18n();
const error = ref('');
const path = ref('');
const items = ref([]);
const labelId = ref('');
watch(labelId, () => load(''));
async function load(p = '') {
    if (onMain.value) return loadMain(p);
    try {
        // Lane labels-projects (W-0604): with a label chosen, the server lists the files under that label.
        // folders-books lane (W-0605): the same request carries the library the list shows.
        const lib = `&library=${encodeURIComponent(library.value)}`;
        const r = await fetch((labelId.value ? `/workspace/media/browse?label_id=${encodeURIComponent(labelId.value)}` : `/workspace/media/browse?path=${encodeURIComponent(p)}`) + lib, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!r.ok) throw new Error((await r.json().catch(() => ({}))).message || t('c_pagewords.request_failed', { status: r.status }));
        const out = await r.json();
        path.value = out.path; items.value = out.items; error.value = '';
    } catch (e) { error.value = e.message; }
}
/* Lane main-media: one folder of the main box. One request, no retry. */
async function loadMain(p = '') {
    busy.value = true;
    try {
        const r = await fetch(`/workspace/media/main/browse?path=${encodeURIComponent(p)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const out = await r.json().catch(() => null);
        if (!onMain.value) return;
        if (!r.ok || !out) { error.value = mainFault(t, out); return; }
        path.value = out.path || ''; items.value = out.items || []; error.value = '';
    } catch { if (onMain.value) error.value = mainFault(t, null); } finally { busy.value = false; }
}
/* Lane main-media: the main box gives a short-lived address for one file. The player opens it there. */
async function playMain(it) {
    busy.value = true;
    try {
        const r = await csrfFetch('/workspace/media/main/play', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ path: it.path }) });
        const out = await r.json().catch(() => null);
        const item = r.ok ? mainPlayItem(it, out) : null;
        if (!item) { error.value = mainFault(t, out); return; }
        error.value = '';
        playItem(item, mainPlayList(items.value, item));
    } catch { error.value = mainFault(t, null); } finally { busy.value = false; }
}
function pickSource(id) {
    if (source.value === id) return;
    source.value = id; path.value = ''; items.value = []; error.value = '';
    load('');
}
const tiles = ref(localStorage.getItem('jv_media_view') === 'tiles');
const setTiles = on => { tiles.value = on; localStorage.setItem('jv_media_view', on ? 'tiles' : 'list'); };
const crumbs = computed(() => path.value ? path.value.split('/') : []);
/* A folder has its own address, so Back goes to the folder before (operator, 2026-12-31). The way down is kept in
   lib/mediaTrail.js: "up" goes back through it, and Back then never leads down again. */
const address = p => `${window.location.pathname}${p ? `?folder=${encodeURIComponent(p)}` : ''}`;
function open(p) {
    const from = path.value;
    goDown(p);
    Object.assign(shelf, { library: library.value, source: source.value });
    router.push({ url: address(p), preserveState: true, preserveScroll: true });
    load(p).then(() => land(from));
}
const up = () => { const to = parentPath(path.value); if (cameFrom(to)) window.history.back(); else open(to); };
/* On a television the chosen row is the folder the person came out of, else the first row. */
async function land(from) {
    if (document.documentElement.dataset.screen !== 'tv' || error.value) return;
    await nextTick();
    const rows = [...(listBox.value?.querySelectorAll('[data-md-open]') || [])];
    const at = from ? items.value.findIndex(i => i.dir && (from === i.path || from.startsWith(`${i.path}/`))) : -1;
    (rows[Math.max(0, at)] || listBox.value?.querySelector('[data-md-up]'))?.focus();
}
const listBox = ref(null);
const pick = it => { if (it.dir) open(it.path); else if (onMain.value) playMain(it); else playItem(it, items.value); };
useSpoken('list', cmd => {
    const [verb, n] = cmd.split(':');
    if (verb === 'open' && items.value[Number(n) - 1]) pick(items.value[Number(n) - 1]);
});
useSpoken('media', a => {
    if (a === 'resume' && !player.item) {
        const first = items.value.find(i => !i.dir && i.kind !== 'image');
        if (first) pick(first);
    } else sayToPage('player', a);
});
// Lane R1: each entry has a mark and a word for its kind, so the kind never rests on a picture alone.
const kindOf = it => (it.dir ? 'folder' : it.kind === 'audio' ? 'audio' : it.kind === 'image' ? 'image' : 'video');
const KIND_ICON = { folder: 'folder', audio: 'music', image: 'image', video: 'film' };
const folderName = computed(() => crumbs.value.length ? crumbs.value[crumbs.value.length - 1] : t('c_me.md_root'));
onMounted(() => {
    const p = new URLSearchParams(window.location.search).get('folder') || '', from = backTo(p);
    if (from !== null && (shelf.source !== MAIN || props.main_box)) { source.value = shelf.source || source.value; library.value = shelf.library; }
    load(p).then(() => { if (from !== null) land(from); });
});
watch(library, () => load(path.value)); // folders-books lane
</script>

<template>
    <MePage page="workspace-media">
        <template #intro>{{ t('c_personal.md_intro') }}</template>
        <template v-if="!onMain" #actions>
            <!-- Lane media-details (W-0727): posters, plots and people from an online catalogue. -->
            <a href="/workspace/media/details" class="btn btn--ghost btn--sm">{{ t('c_personal.mdt_open') }}</a>
        </template>
        <template #tabs>
            <!-- Lane main-media: the source choice, shown only on a helper box with an active own-box link. -->
            <div v-if="sources.length" role="group" :aria-label="t('c_personal.mmb_source')" class="me-seg">
                <Btn v-for="c in sources" :key="c.id" size="sm" :variant="source === c.id ? 'primary' : 'secondary'" :pressed="source === c.id" @click="pickSource(c.id)"><Icon v-if="source === c.id" name="check" size="sm" />{{ c.name || t(c.key) }}</Btn>
            </div>
            <div class="me-seg" role="group" :aria-label="t('c_me.md_view')">
                <Btn size="sm" :variant="!tiles ? 'primary' : 'secondary'" :pressed="!tiles" @click="setTiles(false)"><Icon name="menu" size="sm" />{{ t('c_me.md_list') }}</Btn>
                <Btn size="sm" :variant="tiles ? 'primary' : 'secondary'" :pressed="tiles" @click="setTiles(true)"><Icon name="grip-vertical" size="sm" />{{ t('c_personal.md_tiles') }}</Btn>
            </div>
            <template v-if="!onMain"><LabelFilter v-model="labelId" /></template>
        </template>

        <p v-if="onMain" class="muted">{{ t('c_personal.mmb_main_intro', { name: main_box.name }) }}</p>
        <p v-if="onMain && busy" role="status" class="frame-chip frame-chip--info md-note"><Icon name="clock" size="sm" />{{ t('c_personal.mmb_loading') }}</p>
        <EmptyState v-if="error" icon="alert-triangle" :title="error" :body="onMain ? '' : t('c_me.md_error_body')">
            <a v-if="!onMain" href="/connections/services" class="btn btn--ghost btn--sm">{{ t('c_personal.svc_goto') }}</a>
        </EmptyState>

        <section ref="listBox" class="frame-card" aria-labelledby="md-list">
            <div class="frame-card-head">
                <span class="frame-mk sp-me" aria-hidden="true"><Icon name="play" size="sm" /></span>
                <h2 id="md-list">{{ folderName }}<span v-if="crumbs.length > 1" class="frame-row-s md-path">{{ crumbs.join(' / ') }}</span></h2>
            </div>
            <!-- folders-books lane (W-0605) -->
            <GroupingBar v-if="!onMain" kind="media_library" v-model="library" v-model:groupings="libraries" @locked="load(path)" />
            <!-- The way up stands right over the first row, where an arrow of the remote finds it. -->
            <Btn v-if="path" variant="row" class="md-row-btn md-up" data-md-up @click="up"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="arrow-up" size="sm" /></span><span class="frame-row-t">{{ t('c_personal.md_up') }}</span></Btn>
            <EmptyState v-if="!items.length && !error" icon="play" :title="t('c_me.md_empty')" :body="t('c_me.md_empty_body')">
                <a href="/connections/services" class="btn btn--ghost btn--sm">{{ t('c_me.md_pick_folder') }}</a>
            </EmptyState>
            <ul v-else-if="tiles" class="md-tiles">
                <li v-for="it in items" :key="it.path" class="md-tile">
                    <Btn class="md-tile-btn" data-md-open @click="pick(it)">
                        <img v-if="!onMain && (it.art || it.kind === 'image')" :src="mediaSrc(it.art ? { path: it.art } : it)" alt="" loading="lazy">
                        <span v-else class="md-art" aria-hidden="true"><Icon :name="KIND_ICON[kindOf(it)]" /></span>
                        <span class="md-name">{{ it.name }}</span>
                        <span class="frame-row-s">{{ t('c_me.md_kind_' + kindOf(it)) }}<template v-if="it.play === 'convert'"> · {{ t('c_personal.plg_copy_mark') }}</template></span>
                    </Btn>
                    <div class="md-tile-tools">
                        <ItemLabels v-if="!it.dir && !onMain" kind="media" :item-key="it.path" @changed="labelId && load('')" />
                        <GroupingMove v-if="!onMain" kind="media_library" :item="it.path" :current="it.library" :groupings="libraries" :label="it.name" @moved="load(path)" />
                    </div>
                </li>
            </ul>
            <ul v-else class="frame-list">
                <li v-for="it in items" :key="it.path" class="frame-row">
                    <Btn variant="row" class="md-row-btn" data-md-open @click="pick(it)">
                        <span class="frame-mk sp-me" aria-hidden="true"><Icon :name="KIND_ICON[kindOf(it)]" size="sm" /></span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ it.name }}</span>
                            <!-- Lane player-gaps (W-0745): the browser cannot decode this file. It plays from a copy the media worker makes. -->
                            <span class="frame-row-s">{{ t('c_me.md_kind_' + kindOf(it)) }}<template v-if="it.play === 'convert'"> · {{ t('c_personal.plg_copy_mark') }}</template></span>
                        </span>
                    </Btn>
                    <span class="frame-row-end">
                        <ItemLabels v-if="!it.dir && !onMain" kind="media" :item-key="it.path" @changed="labelId && load('')" />
                        <GroupingMove v-if="!onMain" kind="media_library" :item="it.path" :current="it.library" :groupings="libraries" :label="it.name" @moved="load(path)" />
                        <Btn variant="secondary" size="sm" @click="pick(it)"><Icon :name="it.dir ? 'arrow-right' : 'play'" size="sm" />{{ it.dir ? t('c_frame.open') : t('c_me.md_play') }}<span class="visually-hidden"> {{ it.name }}</span></Btn>
                    </span>
                </li>
            </ul>
        </section>
    </MePage>
</template>

<style scoped>
.md-note { justify-self: start; }
.md-row-btn.md-up { flex: none; inline-size: 100%; padding-block: var(--space-2); border-block-end: 1px solid var(--gov-border); }
.md-path { display: block; font-weight: 400; }
.md-tiles { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 12rem), 1fr)); gap: var(--space-3); }
[data-screen="tv"] .md-tiles { grid-template-columns: repeat(4, minmax(0, 1fr)); }
.md-tile { display: grid; gap: var(--space-1); min-inline-size: 0; }
.md-tile .btn.md-tile-btn { display: grid; gap: var(--space-1); justify-items: start; text-align: start; inline-size: 100%; padding: var(--space-2); border: 1px solid var(--gov-border); border-radius: var(--radius-lg);
    background: var(--gov-surface-2, var(--gov-surface)); color: var(--gov-fg); font: inherit; cursor: pointer; min-block-size: var(--frame-target, 2.75rem); white-space: normal; }
.md-tile .btn.md-tile-btn:hover { border-color: var(--gov-fg-muted); }
.md-tile-btn img, .md-art { inline-size: 100%; aspect-ratio: 16 / 9; object-fit: cover; border-radius: var(--radius-md); }
.md-art { display: grid; place-items: center; background: color-mix(in oklch, var(--gov-gold) 14%, var(--gov-surface)); color: var(--gov-gold); }
.md-art :deep(svg) { inline-size: 2.5rem; block-size: 2.5rem; }
.md-name { font-weight: 600; overflow-wrap: anywhere; }
.md-tile-tools { display: flex; flex-wrap: wrap; gap: var(--space-1); }
.md-row-btn { display: flex; align-items: center; gap: var(--space-3); flex: 1; min-inline-size: 0; background: none; border: 0; padding: 0; color: inherit; font: inherit; text-align: start; cursor: pointer; min-block-size: var(--frame-target, 2.75rem); }
</style>
