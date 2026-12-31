<script setup>
/** The buttons of a Windows remote on the screen of a box (lib/remoteButtons.js). It draws nothing. */
import { onBeforeUnmount, onMounted } from 'vue';
import { router } from '@inertiajs/vue3';
import { useAssistant } from '@/composables/useAssistant';
import { SEARCH_EVENT, SEARCH_PAGE } from '@/lib/frameSearch.js';
import { closePlayer, player } from '@/lib/player.js';
import { BUTTON_PAGES, metaAlone, remoteButton } from '@/lib/remoteButtons.js';

const { open: openAssistant } = useAssistant();
const alone = metaAlone();

/* A film goes on in the small window while another part of the screen is used. */
function aside() { if (player.item && player.full) { player.full = false; player.mini = true; } }
/* The part on top closes the way Escape closes it. */
function escape() {
    (document.activeElement || document.body).dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', code: 'Escape', bubbles: true, cancelable: true }));
    document.querySelector('dialog[open]')?.close();
}
function run(what) {
    if (what === 'large') { if (player.item) { player.mini = false; player.full = true; } return; }
    if (what === 'small') { aside(); return; }
    if (what === 'close') { if (player.item) { player.full = false; closePlayer(); } else escape(); return; }
    if (what === 'back') { if (player.item && player.full) escape(); else window.history.back(); return; }
    if (what === 'top') { window.scrollTo({ top: 0 }); document.getElementById('main')?.scrollTo({ top: 0 }); return; }
    aside();
    if (what === 'menu') { document.querySelector('.frame-space-link[aria-current="true"], .frame-space-link')?.focus(); return; }
    if (what === 'assistant') { openAssistant(); return; }
    if (what === 'search') { if (window.dispatchEvent(new CustomEvent(SEARCH_EVENT, { cancelable: true }))) router.visit(SEARCH_PAGE); return; }
    if (what === 'notices') {
        const bell = document.querySelector('.frame-bell');
        if (bell) { bell.open = !bell.open; bell.querySelector('summary')?.focus(); } else router.visit('/settings/notifier');
        return;
    }
    if (BUTTON_PAGES[what]) router.visit(BUTTON_PAGES[what]);
}
function onKey(e) {
    const what = alone(e) ?? (e.type === 'keydown' ? remoteButton(e) : null);
    if (!what) return;
    e.preventDefault();
    e.stopPropagation();
    if (!e.repeat) run(what);
}
onMounted(() => { window.addEventListener('keydown', onKey, true); window.addEventListener('keyup', onKey, true); });
onBeforeUnmount(() => { window.removeEventListener('keydown', onKey, true); window.removeEventListener('keyup', onKey, true); });
</script>

<template><!-- keys only --></template>
