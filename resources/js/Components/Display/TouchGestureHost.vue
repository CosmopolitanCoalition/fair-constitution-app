<script setup>
/* Touch on a display (W-0740, lane display-box). Mounted once in the screen bar of a kiosk display.
   A swipe from the top edge shows or hides the quick bar: the header of the frame, with the search,
   the messages, the assistant and the open apps. A swipe from the bottom edge shows or hides the
   navigation bar: the five spaces, in each of their forms. A long press on an open app (a tab of a tab group) opens
   a small menu with Close. Only a finger or a pen makes a gesture; a mouse keeps its clicks.
   The keyboard keeps its own keys for the same actions: Alt with the down arrow and Alt with the up
   arrow flip the bars, and the menu key on an open app opens the same menu (lib/touchGestures.js).
   The edge size follows the screen size and the setting. The press time is the setting. */
import { nextTick, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useDisplayShell } from '@/composables/useDisplayShell';
import { createEdgeSwipe, createLongPress, keyIntent, toggleBars, touchSettings } from '@/lib/touchGestures.js';

const { t } = useI18n();
const shell = useDisplayShell(t('c_personal.failed'));
const settings = ref(touchSettings({}));
const bars = reactive({ quick: true, nav: true });
const menu = ref(null); // { href, group, label, x, y }
const closeBtn = ref(null);

const viewport = () => ({ width: window.innerWidth, height: window.innerHeight });
const KEY = 'cga.dbx.bars';

/* The bars are kept for the visit of this tab, so a page change does not bring a hidden bar back. */
function applyBars() {
    const root = document.documentElement;
    root.dataset.dbxQuick = bars.quick ? 'shown' : 'hidden';
    root.dataset.dbxNav = bars.nav ? 'shown' : 'hidden';
    try { sessionStorage.setItem(KEY, JSON.stringify(bars)); } catch { /* Private mode keeps no copy. */ }
}
function flip(edge) {
    Object.assign(bars, toggleBars(bars, edge));
    applyBars();
}

const swipe = createEdgeSwipe({ viewport, settings: () => settings.value, onEdge: flip });
const press = createLongPress({ viewport, settings: () => settings.value, onLongPress: (item, at) => openMenu(item, at) });

/* An open app is an element marked data-open-app with its address, in a group marked data-open-app-group. */
function appOf(target) {
    const el = target?.closest?.('[data-open-app]');
    return el ? { href: el.getAttribute('data-open-app'), group: el.getAttribute('data-open-app-group'), label: (el.textContent || '').trim() } : null;
}

async function openMenu(item, at) {
    if (!item?.href) return;
    const w = window.innerWidth, h = window.innerHeight;
    menu.value = { ...item, x: Math.min(Math.max(8, at.x), w - 220), y: Math.min(Math.max(8, at.y), h - 140) };
    await nextTick();
    closeBtn.value?.focus();
}
function hideMenu() { menu.value = null; }
async function closeApp() {
    const m = menu.value;
    menu.value = null;
    const group = shell.groups.value.find(g => g.id === m?.group);
    if (group) await shell.removeTab(group, m.href);
}

/* After a pointer is taken for a scroll, the touch events end the same swipe. */
let waitTouch = false;
/* The browser has a long press of its own. On a real touch screen it can take the finger away before the set time.
   The press on an open app then counts from the browser's own long press. */
let native = null; // { item, point } of the browser's long press on an open app
const onDown = e => { waitTouch = false; native = null; swipe.down(e); press.down(e, appOf(e.target)); };
const onMove = e => { swipe.move(e); press.move(e); };
const onUp = e => { swipe.up(e); press.up(); };
const onCancel = () => {
    const taken = press.pressing ? native : null;
    native = null;
    press.cancel();
    waitTouch = swipe.trackId !== null;
    if (taken) openMenu(taken.item, taken.point);
};
/* While a finger from an edge moves a bar, the page under it does not scroll. */
const onTouchMove = e => { if (swipe.trackId !== null && e.cancelable) e.preventDefault(); };
const onTouchEnd = e => {
    if (!waitTouch || swipe.trackId === null) return;
    waitTouch = false;
    const touch = e.changedTouches?.[0];
    if (touch) swipe.up({ pointerId: swipe.trackId, clientX: touch.clientX, clientY: touch.clientY });
    else swipe.cancel();
};
/* The tap that ends a long press does not also open the app. */
const onClick = e => { if (press.swallowClick()) { e.preventDefault(); e.stopPropagation(); } };
/* The browser's own long-press menu does not open over an open app. */
const onContext = e => {
    const item = appOf(e.target);
    if (!item || e.pointerType === 'mouse') return;
    e.preventDefault();
    native = { item, point: { x: e.clientX, y: e.clientY } };
};
const onKey = e => {
    const app = appOf(document.activeElement);
    const intent = keyIntent(e, { onOpenApp: !!app });
    if (!intent) return;
    e.preventDefault();
    if (intent === 'menu') {
        const r = document.activeElement.getBoundingClientRect();
        openMenu(app, { x: r.left, y: r.bottom });
    } else flip(intent);
};
const onMenuKey = e => { if (e.key === 'Escape') { e.preventDefault(); hideMenu(); } };

async function loadSettings() {
    try {
        const r = await fetch('/display/box/touch', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (r.ok) settings.value = touchSettings(await r.json());
    } catch { /* The defaults stay. */ }
}

const opts = { capture: true, passive: true };
onMounted(() => {
    try { Object.assign(bars, toggleBars(JSON.parse(sessionStorage.getItem(KEY) || '{}'), null)); } catch { /* Both bars show. */ }
    applyBars();
    window.addEventListener('pointerdown', onDown, opts);
    window.addEventListener('pointermove', onMove, opts);
    window.addEventListener('pointerup', onUp, opts);
    window.addEventListener('pointercancel', onCancel, opts);
    window.addEventListener('touchmove', onTouchMove, { capture: true, passive: false });
    window.addEventListener('touchend', onTouchEnd, opts);
    window.addEventListener('click', onClick, true);
    window.addEventListener('contextmenu', onContext, true);
    window.addEventListener('keydown', onKey, true);
    shell.load();
    loadSettings();
});
onBeforeUnmount(() => {
    window.removeEventListener('pointerdown', onDown, opts);
    window.removeEventListener('pointermove', onMove, opts);
    window.removeEventListener('pointerup', onUp, opts);
    window.removeEventListener('pointercancel', onCancel, opts);
    window.removeEventListener('touchmove', onTouchMove, { capture: true });
    window.removeEventListener('touchend', onTouchEnd, opts);
    window.removeEventListener('click', onClick, true);
    window.removeEventListener('contextmenu', onContext, true);
    window.removeEventListener('keydown', onKey, true);
    delete document.documentElement.dataset.dbxQuick;
    delete document.documentElement.dataset.dbxNav;
});
</script>

<template>
    <Teleport to="body">
        <div v-if="menu" class="dbx-scrim" aria-hidden="true" @click="hideMenu"></div>
        <div v-if="menu" class="dbx-menu" role="menu" data-tv-layer :aria-label="t('c_personal.dbx_app_menu', { name: menu.label })"
             :style="{ left: menu.x + 'px', top: menu.y + 'px' }" @keydown="onMenuKey">
            <button ref="closeBtn" type="button" role="menuitem" class="dbx-menu-btn" @click="closeApp">{{ t('c_personal.dbx_app_close') }}</button>
            <button type="button" role="menuitem" class="dbx-menu-btn" @click="hideMenu">{{ t('c_personal.dbx_app_cancel') }}</button>
        </div>
        <div class="visually-hidden" role="status" aria-live="polite">{{ bars.quick ? '' : t('c_personal.dbx_quick_hidden') }} {{ bars.nav ? '' : t('c_personal.dbx_nav_hidden') }}</div>
    </Teleport>
</template>

<style>
/* A finger that starts on the header moves the bar and never the page, also when the box is busy and the page answers late. */
html[data-dbx-quick] .app-shell--frame > .app-header { touch-action: none; }
/* The bars a swipe hid: the header of the frame, and the navigation (a bar, a row or a rail). The page takes their room. */
html[data-dbx-quick="hidden"] { --frame-head-h: 0rem; }
html[data-dbx-quick="hidden"] .app-shell--frame > .app-header { display: none; }
html[data-dbx-nav="hidden"] { --frame-foot-h: 0rem; }
html[data-dbx-nav="hidden"] .app-shell--frame > .shell-dock { display: none; }
html[data-dbx-nav="hidden"] .app-shell.app-shell--v2.app-shell--frame { --shell-rail-w: 0rem; padding-inline-start: 0; }
/* An open app takes a long press without the browser selecting its text or opening its own menu. */
[data-open-app] { -webkit-touch-callout: none; user-select: none; }
.dbx-scrim { position: fixed; inset: 0; z-index: 6000; background: transparent; }
.dbx-menu { position: fixed; z-index: 6001; display: flex; flex-direction: column; gap: 0.25rem; min-inline-size: 12rem; padding: 0.4rem;
    border-radius: 0.75rem; border: 2px solid var(--gov-border-strong, currentColor); background: var(--gov-surface, Canvas); color: inherit;
    box-shadow: 0 0.5rem 1.5rem rgb(0 0 0 / 0.35); }
.dbx-menu-btn { min-block-size: 3rem; padding: 0.5rem 1rem; border: 0; border-radius: 0.5rem; background: transparent; color: inherit; font: inherit; text-align: start; cursor: pointer; }
.dbx-menu-btn:hover, .dbx-menu-btn:focus-visible { background: var(--gov-surface-raised); outline: 3px solid var(--gov-focus, Highlight); }
</style>
