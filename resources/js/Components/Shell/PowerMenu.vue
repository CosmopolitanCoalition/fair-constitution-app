<script setup>
/**
 * The power button of a remote on the screen of a box opens this small menu in the middle of the screen
 * (operator, 2026-12-31). The helper of the box hears the button and does the choice (scripts/ops/box_control.py).
 * The box takes a choice only for a short time after a real press, so the menu closes by itself.
 */
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import { boxScreen } from '@/lib/boxScreen.js';
import { csrfFetch } from '@/lib/csrf';

const { t } = useI18n({ useScope: 'global' });
const KEYS = ['Power', 'PowerOff', 'Standby', 'Sleep', 'Suspend'];
const CLOSE = 60000;
const box = ref(null), open = ref(false), sleep = ref(false), doing = ref(null), failed = ref(false);
let shut = null, taken = 0, before = null;

async function press() {
    // The second press puts the menu away.
    if (open.value) { if (!doing.value) close(); return; }
    // The box writes the press a moment after the key.
    for (let n = 0; n < 5; n++) {
        await new Promise(r => setTimeout(r, 150));
        try {
            const r = await fetch('/api/box-control/power', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            const j = r.ok ? await r.json() : null;
            if (j && j.age !== null && j.age <= 5) { show(j); return; }
        } catch { /* the next look asks again */ }
    }
}
async function show(j) {
    if (open.value) return;
    sleep.value = j.sleep; doing.value = null; failed.value = false; open.value = true;
    before = document.activeElement;
    await nextTick();
    box.value?.showModal();
    box.value?.querySelector('[data-cancel]')?.focus();
    clearTimeout(shut);
    shut = setTimeout(close, CLOSE);
}
function close() {
    clearTimeout(shut);
    if (box.value?.open) box.value.close();
    open.value = false;
    before?.focus?.();
}
async function choose(what) {
    if (doing.value) return;
    doing.value = what; failed.value = false;
    clearTimeout(shut);
    let ok = false;
    try { ok = (await csrfFetch('/api/box-control/power', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ do: what }) })).ok; } catch { /* told below */ }
    // A box that sleeps goes on here when it wakes. Then the menu is over.
    if (ok) shut = setTimeout(close, what === 'sleep' ? 4000 : CLOSE);
    else { doing.value = null; failed.value = true; shut = setTimeout(close, 8000); }
}
/* A shared screen shows its people. A screen that one person signed in to signs that person out. */
async function change() {
    let shared = false;
    try { const r = await fetch('/display/people', { headers: { Accept: 'application/json' }, credentials: 'same-origin' }); shared = r.ok && !!(await r.json()).kiosk; } catch { /* sign out */ }
    close();
    if (shared) router.visit('/display'); else router.post('/logout');
}
function move(e) {
    const step = e.key === 'ArrowDown' ? 1 : e.key === 'ArrowUp' ? -1 : 0;
    if (!step || e.defaultPrevented) return;
    e.preventDefault();
    const all = [...box.value.querySelectorAll('button')];
    all[Math.max(0, Math.min(all.length - 1, all.indexOf(document.activeElement) + step))]?.focus();
}
function onKey(e) {
    if (!KEYS.includes(e.key) && !['Power', 'Sleep'].includes(e.code)) return;
    e.preventDefault();
    e.stopPropagation();
    if (e.repeat || Date.now() - taken < 400) return;
    taken = Date.now();
    press();
}
onMounted(() => { if (boxScreen() !== null) window.addEventListener('keydown', onKey, true); });
onBeforeUnmount(() => { window.removeEventListener('keydown', onKey, true); clearTimeout(shut); });
</script>

<template>
    <dialog v-if="open" ref="box" class="pw" aria-labelledby="pw-title" data-power-menu @cancel.prevent="close" @keydown="move" @click.self="close">
        <h2 id="pw-title">{{ doing ? t(`c_loading.pw_doing_${doing}`) : t('c_loading.pw_title') }}</h2>
        <p v-if="failed" role="alert">{{ t('c_loading.pw_failed') }}</p>
        <div v-if="!doing">
            <button v-if="sleep" type="button" @click="choose('sleep')"><Icon name="moon" />{{ t('c_loading.pw_sleep') }}</button>
            <button type="button" @click="choose('restart')"><Icon name="refresh-cw" />{{ t('c_loading.pw_restart') }}</button>
            <button type="button" @click="choose('off')"><Icon name="power" />{{ t('c_loading.pw_off') }}</button>
            <button type="button" @click="change"><Icon name="users" />{{ t('c_loading.pw_switch') }}</button>
            <button type="button" data-cancel @click="close"><Icon name="x" />{{ t('c_loading.pw_cancel') }}</button>
        </div>
    </dialog>
</template>

<style scoped>
.pw { margin: auto; inline-size: min(22rem, 90vw); padding: 1.25rem; border: 1px solid var(--gov-border); border-radius: 1.25rem; background: var(--gov-surface); color: var(--gov-fg-strong); box-shadow: var(--shadow-lg); }
.pw::backdrop { background: color-mix(in oklch, var(--cc-black) 60%, transparent); }
.pw h2 { margin: 0 0 .75rem; font-size: 1.25rem; text-align: center; }
.pw p { margin: 0 0 .75rem; text-align: center; }
.pw div { display: grid; gap: .5rem; }
.pw button { display: flex; align-items: center; gap: .9rem; min-block-size: 3.25rem; padding: .5rem 1.1rem; border: 1px solid var(--gov-border); border-radius: .9rem; background: transparent; color: inherit; font: inherit; font-size: 1.1rem; cursor: pointer; }
.pw button:hover { background: color-mix(in oklch, currentColor 10%, transparent); }
.pw button:focus-visible { outline: 3px solid var(--cc-gold-400); outline-offset: 2px; }
</style>
