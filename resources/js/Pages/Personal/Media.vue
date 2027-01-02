<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { backTo, cameFrom, goDown, shelf } from '@/lib/mediaTrail';
import { sayToPage, useSpoken } from '@/lib/spokenAct';
import { playItem, player } from '@/lib/player';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
// Lane labels-projects (W-0604): the label filter of this list and the labels on each row.
import LabelFilter from '@/Components/Labels/LabelFilter.vue';
// folders-books lane (W-0605): the library the list shows, and the person's libraries.
import GroupingBar from '@/Components/Personal/GroupingBar.vue';
// The menu of one item, and the private library (operator, 2026-12-31): one press hides a file or a folder.
import MediaItemMenu from '@/Components/Personal/MediaItemMenu.vue';
import { scrollerOf } from '@/lib/pictureQueue';
import MediaPicture from '@/Components/Personal/MediaPicture.vue';
import PrivateGate from '@/Components/Personal/PrivateGate.vue';
import { listGroupings } from '@/lib/groupings';
import { PRIVATE_EVENT, openPrivate, privateMedia, readPrivate } from '@/lib/privateMedia';
// Lane main-media: on a helper box, the owner's own library on the main box is a second source.
import { csrfFetch } from '@/lib/csrf';
import { HERE, MAIN, mainFault, mainPlayItem, mainPlayList, parentPath, sourceChoices } from '@/lib/mainMedia';
// What the list shows: 'default' (the general library), 'private', 'all', or the id of another library.
const library = ref('default'), libraries = ref([]);
const editing = ref(false), menu = ref(null);
const props = defineProps({ main_box: { type: Object, default: null }, here: { type: Boolean, default: true } });
const sources = computed(() => sourceChoices(props.main_box));
// A box with no media folder of its own opens the library of the main box at once.
const source = ref(props.main_box && !props.here ? MAIN : HERE);
const onMain = computed(() => source.value === MAIN && !!props.main_box);
const busy = ref(false);

const { t } = useI18n();
const others = computed(() => libraries.value.filter(l => l.id !== privateMedia.id));
const views = computed(() => [
    { id: 'default', name: t('c_personal.pvm_general') },
    ...others.value.map(l => ({ id: l.id, name: l.name })),
    ...(privateMedia.exists ? [{ id: 'private', name: t('c_personal.pvm_name'), icon: 'lock' }] : []),
]);
/* The private library is asked for and does not show on this screen yet. */
const gated = computed(() => !onMain.value && library.value === 'private' && !privateMedia.open);
const error = ref('');
const path = ref('');
const items = ref([]);
const labelId = ref('');
watch(labelId, () => load(''));
/* One list is asked for at a time. A new step, Back also, ends the wait for the list before it. */
let asked = null;
const waits = ref(false);
async function load(p = '') {
    asked?.abort(); asked = null; waits.value = false;
    if (onMain.value) return loadMain(p);
    if (gated.value) { path.value = ''; items.value = []; error.value = ''; return; }
    const mine = asked = new AbortController();
    // The sign comes only when the drive is slow, so a fast list does not flash.
    const sign = setTimeout(() => { if (asked === mine) waits.value = true; }, 400);
    try {
        // Lane labels-projects (W-0604): with a label chosen, the server lists the files under that label.
        // folders-books lane (W-0605): the same request carries the library the list shows.
        const lib = `&library=${encodeURIComponent(library.value === 'private' ? privateMedia.id : library.value)}`;
        const r = await fetch((labelId.value ? `/workspace/media/browse?label_id=${encodeURIComponent(labelId.value)}` : `/workspace/media/browse?path=${encodeURIComponent(p)}`) + lib, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: mine.signal });
        if (!r.ok) throw new Error((await r.json().catch(() => ({}))).message || t('c_pagewords.request_failed', { status: r.status }));
        const out = await r.json();
        if (asked !== mine) return;
        path.value = out.path; items.value = out.items; error.value = '';
    } catch (e) { if (asked === mine) error.value = e.message; } finally { clearTimeout(sign); if (asked === mine) { asked = null; waits.value = false; } }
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
/* Moving pictures are off until the person turns them on, on each device. */
const moving = ref(localStorage.getItem('jv_media_moving') === '1');
const setMoving = on => { moving.value = on; localStorage.setItem('jv_media_moving', on ? '1' : '0'); };
/* A large folder is drawn in parts: the next part comes before the person gets to the end of this one. */
const PART = 48;
const count = ref(PART), end = ref(null);
const drawn = computed(() => items.value.slice(0, count.value));
let endLook = null;
watch(end, node => {
    endLook?.disconnect(); endLook = null;
    if (!node || typeof IntersectionObserver !== 'function') { if (node) count.value = Infinity; return; }
    endLook = new IntersectionObserver(async e => {
        if (!e.at(-1).isIntersecting) return;
        count.value += PART;
        await nextTick();
        // The mark may still be in sight: it is looked at again.
        if (end.value === node) { endLook?.unobserve(node); endLook?.observe(node); }
    }, { root: scrollerOf(node), rootMargin: '800px' });
    endLook.observe(node);
});
/* With a remote or the keys the person may come to the last rows before the mark is in sight. */
const reach = n => { if (n >= count.value - 12 && count.value < items.value.length) count.value += PART; };
/* The film that the person stands on is read once in advance, so it starts sooner. */
let lookTimer = null;
function standOn(it) {
    clearTimeout(lookTimer);
    if (onMain.value || it.dir || kindOf(it) !== 'video' || it.looked) return;
    lookTimer = setTimeout(() => {
        if (player.item && player.full) return;
        it.looked = true;
        fetch(`/workspace/media/play/look?path=${encodeURIComponent(it.path)}`, { credentials: 'same-origin' }).catch(() => {});
    }, 500);
}
onBeforeUnmount(() => { endLook?.disconnect(); clearTimeout(lookTimer); });
watch(path, () => { count.value = PART; }, { flush: 'sync' });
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
    // The folder the person came out of may stand in a later part of the list.
    if (from) count.value = Math.max(count.value, items.value.findIndex(i => i.dir && (from === i.path || from.startsWith(`${i.path}/`))) + PART);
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
/* The groupings and the state of the private library. The page works without them, so a failed read changes nothing. */
const readLibraries = () => Promise.all([
    listGroupings('media_library').then(l => { libraries.value = l; }).catch(() => {}),
    readPrivate().catch(() => {}),
]);
async function pickView(id) {
    if (id === 'private' && !privateMedia.open && privateMedia.need === null) {
        try { await openPrivate(); } catch (e) { error.value = e.message; return; }
        opened();
    }
    if (library.value === id) load(''); else { path.value = ''; library.value = id; }
}
const chooseLibrary = v => { library.value = privateMedia.id && v === privateMedia.id ? 'private' : v; };
/* Private media shows now: the mark at the top of the page comes, and the list is read. */
function opened() {
    router.reload({ only: ['privateMedia'] });
    listGroupings('media_library').then(l => { libraries.value = l; }).catch(() => {});
}
// The right PIN takes the gate off the page at once, so the page itself sees that the library shows.
watch(gated, (now, before) => { if (before && !now && library.value === 'private') { opened(); load(''); } });
/* It was hidden again, by the mark at the top or after a time with no use. */
function closed() {
    Object.assign(privateMedia, { open: false, id: null });
    menu.value = null;
    if (library.value === 'private') { path.value = ''; library.value = 'default'; } else load(path.value);
    readLibraries();
}
async function changed() {
    await readLibraries();
    if (library.value === 'private' && !privateMedia.exists) library.value = 'default'; else load(path.value);
}
const inPrivate = it => privateMedia.open && !!it.library && it.library === privateMedia.id;
/* A television has no small button on every row: the menu key, a right click or "Edit library" opens the menu there. */
const tv = document.documentElement.dataset.screen === 'tv';
const showMenu = it => { if (!onMain.value) menu.value = it; };
onMounted(async () => {
    window.addEventListener(PRIVATE_EVENT, closed);
    const p = new URLSearchParams(window.location.search).get('folder') || '', from = backTo(p);
    if (from !== null && (shelf.source !== MAIN || props.main_box)) source.value = shelf.source || source.value;
    if (from !== null && shelf.library === 'private') await readPrivate().catch(() => {});
    if (from !== null) library.value = shelf.library;
    readLibraries();
    await load(p);
    if (from !== null) land(from);
    watch(library, () => load(path.value)); // folders-books lane
});
onBeforeUnmount(() => window.removeEventListener(PRIVATE_EVENT, closed));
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
            <Btn v-if="tiles && !onMain" size="sm" :variant="moving ? 'primary' : 'secondary'" :pressed="moving" @click="setMoving(!moving)"><Icon name="film" size="sm" />{{ t('c_personal.pvm_moving') }}</Btn>
            <div v-if="!onMain && views.length > 1" class="me-seg" role="group" :aria-label="t('c_personal.fld_media_library_label')">
                <Btn v-for="v in views" :key="v.id" size="sm" :variant="library === v.id ? 'primary' : 'secondary'" :pressed="library === v.id" @click="pickView(v.id)"><Icon v-if="v.icon" :name="v.id === 'private' && privateMedia.open ? 'unlock' : v.icon" size="sm" />{{ v.name }}</Btn>
            </div>
            <Btn v-if="!onMain" size="sm" variant="secondary" :pressed="editing" @click="editing = !editing"><Icon name="pencil" size="sm" />{{ t('c_personal.pvm_edit') }}</Btn>
        </template>

        <p v-if="onMain" class="muted">{{ t('c_personal.mmb_main_intro', { name: main_box.name }) }}</p>
        <p v-if="waits" role="status" class="frame-chip frame-chip--info md-note"><Icon name="clock" size="sm" />{{ t('c_personal.pvm_loading') }}</p>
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
            <div v-if="!onMain && editing" class="md-edit">
                <p class="frame-row-s">{{ t('c_personal.pvm_edit_hint') }}</p>
                <LabelFilter v-model="labelId" />
                <GroupingBar kind="media_library" :model-value="library === 'private' ? privateMedia.id || 'default' : library" v-model:groupings="libraries" @update:model-value="chooseLibrary" @locked="changed()" />
            </div>
            <PrivateGate v-if="gated" />
            <p v-if="library === 'private' && privateMedia.open && privateMedia.need === null" class="frame-row-s">{{ t('c_personal.pvm_no_pin') }} <a href="/settings/locked-area#lck-methods">{{ t('c_personal.lck_pin_set') }}</a></p>
            <!-- The way up stands right over the first row, where an arrow of the remote finds it. -->
            <Btn v-if="path" variant="row" class="md-row-btn md-up" data-md-up @click="up"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="arrow-up" size="sm" /></span><span class="frame-row-t">{{ t('c_personal.md_up') }}</span></Btn>
            <EmptyState v-if="!items.length && !error && !gated" icon="play" :title="t('c_me.md_empty')" :body="t('c_me.md_empty_body')">
                <a href="/connections/services" class="btn btn--ghost btn--sm">{{ t('c_me.md_pick_folder') }}</a>
            </EmptyState>
            <ul v-else-if="tiles" class="md-tiles">
                <li v-for="(it, n) in drawn" :key="it.path" class="md-tile" @focusin="reach(n); standOn(it)" @pointerenter="standOn(it)" @contextmenu.prevent="showMenu(it)">
                    <Btn class="md-tile-btn" data-md-open @click="pick(it)">
                        <MediaPicture :path="onMain ? null : it.art || (it.kind === 'image' ? it.path : null)" :icon="KIND_ICON[kindOf(it)]" :moving="moving" />
                        <span class="md-name">{{ it.name }}</span>
                        <!-- The picture or the mark shows the kind. The word is for a screen reader. -->
                        <span class="visually-hidden">{{ t('c_me.md_kind_' + kindOf(it)) }}</span>
                        <span v-if="it.play === 'convert'" class="frame-row-s">{{ t('c_personal.plg_copy_mark') }}</span>
                    </Btn>
                    <Btn v-if="!onMain && (!tv || editing)" size="sm" variant="ghost" class="md-more" :aria-label="t('c_personal.pvm_menu', { name: it.name })" @click="showMenu(it)"><Icon name="grip-vertical" size="sm" /></Btn>
                </li>
            </ul>
            <ul v-else class="frame-list">
                <li v-for="(it, n) in drawn" :key="it.path" class="frame-row" @focusin="reach(n); standOn(it)" @pointerenter="standOn(it)" @contextmenu.prevent="showMenu(it)">
                    <Btn variant="row" class="md-row-btn" data-md-open @click="pick(it)">
                        <span class="frame-mk sp-me" aria-hidden="true"><Icon :name="KIND_ICON[kindOf(it)]" size="sm" /></span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ it.name }}</span>
                            <!-- Lane player-gaps (W-0745): the browser cannot decode this file. It plays from a copy the media worker makes. -->
                            <span class="frame-row-s">{{ t('c_me.md_kind_' + kindOf(it)) }}<template v-if="it.play === 'convert'"> · {{ t('c_personal.plg_copy_mark') }}</template></span>
                        </span>
                    </Btn>
                    <span class="frame-row-end">
                        <Btn v-if="!onMain && (!tv || editing)" size="sm" variant="ghost" :aria-label="t('c_personal.pvm_menu', { name: it.name })" @click="showMenu(it)"><Icon name="grip-vertical" size="sm" /></Btn>
                        <Btn variant="secondary" size="sm" @click="pick(it)"><Icon :name="it.dir ? 'arrow-right' : 'play'" size="sm" />{{ it.dir ? t('c_frame.open') : t('c_me.md_play') }}<span class="visually-hidden"> {{ it.name }}</span></Btn>
                    </span>
                </li>
            </ul>
            <div v-if="items.length > count" ref="end" class="md-end" aria-hidden="true"></div>
        </section>
        <MediaItemMenu v-if="menu" :key="menu.path" :item="menu" :hidden="inPrivate(menu)" :libraries="others" @close="menu = null" @changed="changed" />
    </MePage>
</template>

<style scoped>
.md-note { justify-self: start; }
.md-row-btn.md-up { flex: none; inline-size: 100%; padding-block: var(--space-2); border-block-end: 1px solid var(--gov-border); }
.md-path { display: block; font-weight: 400; }
.md-tiles { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 12rem), 1fr)); gap: var(--space-3); }
[data-screen="tv"] .md-tiles { grid-template-columns: repeat(4, minmax(0, 1fr)); }
.md-tile { position: relative; align-content: start; display: grid; gap: var(--space-1); min-inline-size: 0; }
.md-tile .btn.md-tile-btn { display: grid; grid-template-columns: minmax(0, 1fr); gap: var(--space-1); justify-items: start; text-align: start; inline-size: 100%; padding: var(--space-2); border: 1px solid var(--gov-border); border-radius: var(--radius-lg);
    background: var(--gov-surface-2, var(--gov-surface)); color: var(--gov-fg); font: inherit; cursor: pointer; min-block-size: var(--frame-target, 2.75rem); white-space: normal; }
.md-tile .btn.md-tile-btn:hover { border-color: var(--gov-fg-muted); }
.md-end { block-size: 1px; }
.md-name { font-weight: 600; overflow-wrap: anywhere; }
.md-more { position: absolute; inset-block-start: var(--space-3); inset-inline-end: var(--space-3); background: color-mix(in oklch, var(--gov-surface) 80%, transparent); }
.md-edit { display: grid; gap: var(--space-2); padding-block-end: var(--space-3); border-block-end: 1px solid var(--gov-border); }
.md-row-btn { display: flex; align-items: center; gap: var(--space-3); flex: 1; min-inline-size: 0; background: none; border: 0; padding: 0; color: inherit; font: inherit; text-align: start; cursor: pointer; min-block-size: var(--frame-target, 2.75rem); }
</style>
