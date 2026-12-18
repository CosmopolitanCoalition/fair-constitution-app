<script setup>
/**
 * Personal/DisplayScreens — lane layouts-undo (W-0734, W-0735). The screens of a display: one, two,
 * three, four, six or eight tiles. Each tile holds a page of this node, a connected service or the
 * assistant panel. A layout is offered only when its tiles are big enough on this screen. The layout is
 * kept for this display, and a spoken change ("quad layout", "put the calendar on screen 2") shows
 * here within a few seconds. Each tile keeps its own focus; the TV remote moves between tiles with the
 * channel keys, and Alt with an arrow or a number does the same on a keyboard.
 * Lane R2: the page sits in the one frame (Household space); the tiles take the rest of the screen.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import Icon from '@/Components/Ui/Icon.vue';
import HomeIcon from '@/Components/Household/HomeIcon.vue';
import HhStatus from '@/Components/Household/HhStatus.vue';
import '../../../css/cga/household.css';
import Btn from '@/Components/Ui/Btn.vue';
import { csrfFetch } from '@/lib/csrf';
import { fits, gridStyle, sameLayout, tileForKey, tileStyle } from '@/lib/screenLayouts';

const props = defineProps({
    layout: { type: String, default: 'single' },
    tiles: { type: Array, default: () => [] },
    focus: { type: Number, default: 0 },
    can_go_back: Boolean,
    guest: Boolean,
    ready: Boolean,
    layouts: { type: Array, default: () => [] },
    tile_min: { type: Object, default: () => ({ w: 320, h: 220 }) },
    choices: { type: Array, default: () => [] },
    poll_seconds: { type: Number, default: 3 },
});
const { t } = useI18n();

const state = ref({ layout: props.layout, tiles: props.tiles, focus: props.focus, can_go_back: props.can_go_back, choices: props.choices });
const error = ref('');
const said = ref('');
const busy = ref(false);
const grid = ref(null);
const frames = ref([]);
const size = ref({ w: 0, h: 0 });

const current = computed(() => props.layouts.find(l => l.id === state.value.layout) ?? props.layouts[0]);
const offered = computed(() => props.layouts.map(l => ({ ...l, fits: fits(l, size.value.w, size.value.h, props.tile_min) })));
const tooBig = computed(() => offered.value.filter(l => !l.fits));
const layoutName = id => t(`c_personal.lay_layout_${id}`);
const tileName = tile => (tile.kind === 'page' && tile.page ? t(`c_personal.scp_page_${tile.page}`) : tile.label);
const choiceName = c => (c.kind === 'page' && c.page ? t(`c_personal.scp_page_${c.page}`) : (c.kind === 'assistant' ? t('c_personal.lay_assistant') : c.label));

/* The real size of the area the tiles fill. The top of the grid stays, and the tiles take the rest of the window. */
function measure() {
    if (!grid.value) return;
    const top = grid.value.getBoundingClientRect().top;
    // Lane R2: the tiles end where the frame's main area ends, above the touch bar of a small screen.
    const main = grid.value.closest('main');
    const bottom = Math.min(window.innerHeight, main ? main.getBoundingClientRect().bottom : window.innerHeight);
    const h = Math.max(0, Math.floor(bottom - Math.max(0, top) - 16));
    grid.value.style.height = `${h}px`;
    size.value = { w: Math.floor(grid.value.clientWidth), h };
}

async function send(path, method, data = null) {
    const r = await csrfFetch(path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data === null ? undefined : JSON.stringify(data) });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}
function take(j) {
    if (!j || !j.tiles) return;
    if (!sameLayout(state.value, j)) state.value = { layout: j.layout, tiles: j.tiles, focus: j.focus, can_go_back: j.can_go_back, choices: j.choices ?? state.value.choices };
    else state.value.can_go_back = j.can_go_back;
}
async function act(path, method, data = null) {
    if (busy.value) return;
    busy.value = true; error.value = ''; said.value = '';
    try { take(await send(path, method, data)); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

const setLayout = id => act('/display/layout', 'PUT', { layout: id, width: size.value.w || null, height: size.value.h || null });
const back = () => act('/display/layout/back', 'POST');
const close = n => act(`/display/layout/tiles/${n}`, 'DELETE');
const place = (n, choice) => { if (choice) act(`/display/layout/tiles/${n}`, 'PUT', { choice }); };
async function undo() {
    error.value = ''; said.value = '';
    try { said.value = (await send('/display/undo', 'POST')).said; } catch (e) { error.value = e.message; }
}

/* The focus and the TV remote move to one tile. The page inside keeps its own focus. */
function focusTile(i, tell = true) {
    if (i === null || i < 0 || i >= state.value.tiles.length) return;
    state.value.focus = i;
    nextTick(() => frames.value[i]?.focus());
    if (tell) send('/display/layout/focus', 'PUT', { tile: i + 1 }).catch(() => {});
}
const onKey = e => {
    const i = tileForKey(e, state.value.focus, state.value.tiles.length);
    if (i !== null) { e.preventDefault(); focusTile(i); }
};
/* A page in a tile of this node hears the same keys, so the remote moves between tiles from inside a tile. */
function hook(el, i) {
    if (!el) return;
    frames.value[i] = el;
    try {
        const w = el.contentWindow;
        if (w && !w.__layHooked) { w.addEventListener('keydown', onKey); w.__layHooked = true; }
    } catch { /* A service on another address keeps its keys to itself. */ }
}
const frameKey = (tile, i) => `${i}:${tile.kind}:${tile.href ?? ''}`;

let timer = null;
let resizeTimer = null;
let alive = true;
async function poll() {
    try {
        const r = await fetch('/display/layout', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (r.ok) take(await r.json());
    } catch { /* Keep what is shown. */ }
    if (alive) timer = setTimeout(poll, Math.max(1, props.poll_seconds) * 1000);
}
function reportSize() {
    measure();
    if (!props.guest && size.value.w && size.value.h) send('/display/layout/viewport', 'PUT', { width: size.value.w, height: size.value.h }).then(take).catch(() => {});
}
const onResize = () => { clearTimeout(resizeTimer); resizeTimer = setTimeout(reportSize, 300); };
onMounted(() => {
    reportSize();
    window.addEventListener('resize', onResize);
    window.addEventListener('keydown', onKey);
    poll();
});
onBeforeUnmount(() => {
    alive = false;
    clearTimeout(timer); clearTimeout(resizeTimer);
    window.removeEventListener('resize', onResize);
    window.removeEventListener('keydown', onKey);
});
</script>

<template>
    <div class="frame-page hh-page lay-page">
        <SpaceHead space="household" :title="t('c_personal.lay_title')" :intro="t('c_personal.lay_intro')" />

        <HhStatus :info="!ready ? t('c_personal.lay_not_ready') : (guest ? t('c_personal.lay_guest') : '')" :error="error" :notice="said" />

        <div v-if="!guest" class="lay-bar" role="toolbar" :aria-label="t('c_personal.lay_layouts')">
            <Btn v-for="l in offered" :key="l.id" :variant="l.id === state.layout ? 'primary' : 'secondary'" :disabled="!l.fits || busy"
                :aria-pressed="l.id === state.layout" @click="setLayout(l.id)"><HomeIcon name="layout" />{{ layoutName(l.id) }}</Btn>
            <Btn variant="ghost" :disabled="!state.can_go_back || busy" @click="back"><Icon name="arrow-left" />{{ t('c_personal.lay_back') }}</Btn>
            <Btn variant="ghost" @click="undo"><HomeIcon name="undo" />{{ t('c_personal.lay_undo') }}</Btn>
        </div>
        <p v-if="!guest && tooBig.length" class="hh-note">{{ t('c_personal.lay_too_big', { names: tooBig.map(l => layoutName(l.id)).join(', ') }) }}</p>
        <p v-if="!guest" class="hh-note"><HomeIcon name="mic" /> {{ t('c_personal.lay_say') }}</p>

        <div ref="grid" class="lay-grid" :style="gridStyle(current)">
            <section v-for="(tile, i) in state.tiles" :key="i" class="lay-tile" :class="{ on: i === state.focus }" :style="tileStyle(state.layout, i)"
                :aria-label="t('c_personal.lay_tile', { n: i + 1 })" @pointerdown="i !== state.focus && focusTile(i)">
                <header class="lay-head">
                    <span class="lay-num" aria-hidden="true">{{ i + 1 }}</span>
                    <span class="lay-name">{{ tile.kind === 'empty' ? t('c_personal.lay_empty') : (tile.kind === 'assistant' ? t('c_personal.lay_assistant') : tileName(tile)) }}</span>
                    <select v-if="!guest" class="select lay-pick" :aria-label="t('c_personal.lay_pick', { n: i + 1 })" value="" @change="place(i + 1, $event.target.value); $event.target.value = ''">
                        <option value="">{{ t('c_personal.lay_pick_short') }}</option>
                        <option v-for="c in state.choices" :key="c.key" :value="c.key">{{ choiceName(c) }}</option>
                    </select>
                    <Btn v-if="!guest" variant="ghost" size="sm" :aria-label="t('c_personal.lay_close', { n: i + 1 })" :title="t('c_personal.lay_close', { n: i + 1 })" @click="close(i + 1)"><Icon name="x" /></Btn>
                </header>
                <iframe v-if="tile.kind === 'page' || tile.kind === 'assistant'" :key="frameKey(tile, i)" :ref="el => hook(el, i)" class="lay-frame" :src="tile.href"
                    :title="tile.kind === 'assistant' ? t('c_personal.lay_assistant') : tileName(tile)" @load="hook($event.target, i)" />
                <template v-else-if="tile.kind === 'connection'">
                    <iframe :key="frameKey(tile, i)" :ref="el => { if (el) frames[i] = el; }" class="lay-frame" :src="tile.href" :title="tile.label"
                        sandbox="allow-scripts allow-same-origin allow-forms allow-popups" referrerpolicy="no-referrer" />
                    <p class="lay-note">{{ t('c_personal.lay_outside_note') }} <a :href="tile.href" target="_blank" rel="noopener noreferrer">{{ t('c_personal.lay_outside_open') }}</a></p>
                </template>
                <p v-else class="lay-blank">{{ t('c_personal.lay_empty_note') }}</p>
            </section>
        </div>
    </div>
</template>

<style scoped>
.lay-page { gap: var(--space-3); }
.lay-bar { display: flex; flex-wrap: wrap; gap: var(--space-2); }
.lay-bar .btn { display: inline-flex; align-items: center; gap: var(--space-2); }
.lay-grid { display: grid; gap: var(--space-2); min-block-size: 16rem; }
.lay-tile { display: flex; flex-direction: column; min-inline-size: 0; min-block-size: 0; border: 2px solid var(--gov-border); border-radius: var(--radius-lg); overflow: hidden; background: var(--gov-surface); }
.lay-tile.on { border-color: var(--gov-gold); box-shadow: 0 0 0 2px var(--gov-gold); }
.lay-head { display: flex; align-items: center; gap: var(--space-2); padding: var(--space-1) var(--space-2); border-block-end: 1px solid var(--gov-border); }
.lay-num { font-weight: 700; min-inline-size: 1.75rem; block-size: 1.75rem; display: grid; place-items: center; border-radius: var(--radius-full); background: var(--gov-surface-2, var(--gov-bg)); }
.lay-tile.on .lay-num { background: var(--gov-gold); color: var(--gov-bg); }
.lay-name { flex: 1 1 auto; min-inline-size: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-weight: 600; }
.lay-pick { max-inline-size: 12rem; min-block-size: var(--frame-target); }
.lay-frame { flex: 1 1 auto; inline-size: 100%; min-block-size: 0; border: 0; background: var(--gov-surface); }
.lay-note { margin: 0; padding: var(--space-1) var(--space-2); font-size: var(--text-sm); color: var(--gov-fg-muted); }
.lay-blank { margin: auto; padding: var(--space-4); text-align: center; color: var(--gov-fg-muted); }
</style>
