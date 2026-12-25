<script setup>
/**
 * Lane deck-factory (W-0646). The present view of one pitch deck: a full-screen page.
 *
 * One slide fills the screen. It has no menus around it.
 *
 * - TV remote and keyboard: Right, PageDown, Space and OK (Enter) move to the next slide. Left,
 *   PageUp and Up move back. Home and End go to the first and the last slide. Back (or Escape)
 *   returns to the editor. Down moves the focus to the buttons at the foot; there Left and Right
 *   move between the buttons, OK presses one, and Up returns to the slide. So the remote reaches
 *   every control. The page keeps its own arrow keys (data-tv-keys="own"), so the TV input of the
 *   app does not move the focus while a deck is shown.
 * - Touch: swipe left for the next slide, right for the previous one. The Previous, Next and Exit
 *   buttons are large and always shown on a touch screen.
 * - Mouse: the buttons fade when the mouse rests, and come back on any move, key or focus. They
 *   never need a hover.
 *
 * The place is said in words: "Slide 3 of 12". The speaker notes can be shown under the slide.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import DeckSlide from '@/Components/Media/DeckSlide.vue';
import { deckKeyMove, deckStep } from '@/lib/deck.js';

defineOptions({ layout: null });
const props = defineProps({ deck: Object });
const { t } = useI18n();
const at = ref(0);
const showNotes = ref(false);
const root = ref(null);
const stage = ref(null);
const bar = ref(null);
const slides = computed(() => props.deck?.slides || []);
const slide = computed(() => slides.value[at.value] || null);
const back = computed(() => `/workspace/content/${props.deck.project.id}/decks/${props.deck.id}`);
const where = computed(() => t('c_personal.dck_where', { n: slides.value.length ? at.value + 1 : 0, total: slides.value.length }));

/* The buttons show on touch always; with a mouse they fade after a rest and come back on a move. */
const touch = ref(typeof window !== 'undefined' && !!window.matchMedia?.('(pointer: coarse)').matches);
const awake = ref(true);
let restTimer = null;
function wake() {
    awake.value = true;
    clearTimeout(restTimer);
    if (touch.value) return;
    restTimer = setTimeout(() => {
        // The buttons stay while one of them has the focus.
        if (!bar.value?.contains(document.activeElement)) awake.value = false;
    }, 3000);
}

function go(move) {
    if (move === 'exit') { router.visit(back.value); return; }
    at.value = deckStep(at.value, slides.value.length, move);
}

/* The enabled buttons of the foot, in order, for the remote's Left and Right. */
const barButtons = () => [...(bar.value?.querySelectorAll('button:not([disabled])') || [])];

/* The remote keys act before the focus keys of the TV menus. */
function onKey(e) {
    if (document.querySelector('[data-jarvis-card]')) return;
    wake();
    const el = document.activeElement;
    const inBar = !!el && !!bar.value?.contains(el);
    if (inBar && !e.ctrlKey && !e.altKey && !e.metaKey) {
        if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
            const list = barButtons();
            const i = list.indexOf(el);
            const next = list[Math.min(Math.max(0, i + (e.key === 'ArrowRight' ? 1 : -1)), list.length - 1)];
            e.preventDefault(); e.stopPropagation();
            next?.focus();
            return;
        }
        if (e.key === 'ArrowUp') { e.preventDefault(); e.stopPropagation(); stage.value?.focus(); return; }
        if (e.key === 'ArrowDown') { e.preventDefault(); e.stopPropagation(); return; }
    } else if (e.key === 'ArrowDown' && !e.ctrlKey && !e.altKey && !e.metaKey && el?.closest?.('input, textarea, select, [contenteditable="true"]') == null) {
        // Down from the slide moves the focus to the buttons, so a remote reaches them.
        e.preventDefault(); e.stopPropagation();
        const list = barButtons();
        (list.find(b => b.dataset.deckNext !== undefined) || list[0])?.focus();
        return;
    }
    const typing = !!el?.closest?.('input, textarea, select, [contenteditable="true"]');
    const onControl = !!el && el !== document.body && el !== stage.value && !!el.closest?.('a, button, summary');
    const move = deckKeyMove(e, { typing, onControl });
    if (!move) return;
    e.preventDefault();
    e.stopPropagation();
    go(move);
}

/* A swipe on the slide: left for the next slide, right for the previous one. */
let swipe = null;
function onDown(e) {
    if (e.pointerType === 'mouse') return;
    touch.value = true;
    swipe = { x: e.clientX, y: e.clientY };
}
function onUp(e) {
    if (!swipe) return;
    const dx = e.clientX - swipe.x, dy = e.clientY - swipe.y;
    swipe = null;
    if (Math.abs(dx) < 48 || Math.abs(dx) < Math.abs(dy)) return;
    const rtl = document.documentElement.dir === 'rtl';
    go((dx < 0) !== rtl ? 'next' : 'back');
}
function onPointerMove(e) {
    if (e.pointerType === 'mouse') touch.value = false; else touch.value = true;
    wake();
}

function fullScreen() {
    const el = root.value;
    if (document.fullscreenElement) document.exitFullscreen?.().catch(() => {});
    else el?.requestFullscreen?.().catch(() => {});
}

onMounted(async () => {
    window.addEventListener('keydown', onKey, true);
    await nextTick();
    stage.value?.focus();
    wake();
});
onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKey, true);
    clearTimeout(restTimer);
});
</script>

<template>
    <Head :title="deck.name" />
    <main ref="root" class="dck-present" :class="{ 'is-resting': !awake && !touch, 'is-touch': touch }" data-tv-keys="own"
        @pointermove="onPointerMove" @pointerdown="onPointerMove" @focusin="wake">
        <h1 class="visually-hidden">{{ deck.name }}</h1>
        <div ref="stage" class="dck-present__stage" role="group" tabindex="0" :aria-label="t('c_personal.dck_stage_label', { name: deck.name })" :aria-roledescription="t('c_personal.dck_slide_role')"
            @pointerdown="onDown" @pointerup="onUp" @pointercancel="swipe = null">
            <div v-if="slide" class="dck-present__slide"><DeckSlide :slide="slide" /></div>
            <p v-else class="dck-present__empty">{{ t('c_personal.dck_empty') }}</p>
        </div>

        <section tabindex="0" v-if="showNotes && slide" class="dck-present__notes" aria-labelledby="dck-pnotes">
            <h2 id="dck-pnotes">{{ t('c_personal.dck_notes') }}</h2>
            <p>{{ slide.notes || t('c_personal.dck_no_notes') }}</p>
        </section>

        <div ref="bar" class="dck-present__bar" role="group" :aria-label="t('c_me_content.dck_present_controls')">
            <Btn variant="secondary" class="dck-present__big" :disabled="at === 0" @click="go('back')"><Icon name="chevron-left" size="sm" />{{ t('c_personal.dck_previous') }}</Btn>
            <p class="dck-present__where" role="status" aria-live="polite">{{ where }}</p>
            <Btn variant="primary" class="dck-present__big" data-deck-next :disabled="at >= slides.length - 1" @click="go('next')">{{ t('c_personal.dck_next') }}<Icon name="chevron-right" size="sm" /></Btn>
            <span class="dck-present__more">
                <Btn variant="ghost" :pressed="showNotes" @click="showNotes = !showNotes"><Icon name="file-text" size="sm" />{{ t('c_personal.dck_show_notes') }}</Btn>
                <Btn variant="ghost" @click="fullScreen">{{ t('c_personal.dck_full_screen') }}</Btn>
                <Btn variant="secondary" class="dck-present__big" @click="go('exit')"><Icon name="x" size="sm" />{{ t('c_me_content.dck_exit') }}</Btn>
            </span>
            <p class="dck-present__hint">{{ t('c_me_content.dck_keys_hint') }}</p>
        </div>
    </main>
</template>

<style scoped>
/* The whole screen: the slide in the middle, the notes under it when shown, the buttons at the foot. */
.dck-present {
    position: fixed; inset: 0; z-index: 1;
    display: grid; grid-template-rows: minmax(0, 1fr) auto auto;
    background: var(--gov-bg); color: var(--gov-fg);
}
.dck-present__stage { display: flex; align-items: center; justify-content: center; min-block-size: 0; padding: var(--space-3); touch-action: pan-y; }
.dck-present__stage:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: calc(-1 * var(--space-2)); }
/* The slide keeps 16 by 9 and fits the space left by the buttons. */
.dck-present__slide { inline-size: min(100%, calc((100dvh - 10rem) * 16 / 9)); }
.dck-present__empty { font-size: var(--text-xl); }
.dck-present__notes { max-block-size: 30dvh; overflow: auto; padding: var(--space-3) var(--space-5); border-block-start: 1px solid var(--gov-border); background: var(--gov-surface); }
.dck-present__notes h2 { margin: 0 0 var(--space-2); font-size: var(--text-lg); }
.dck-present__notes p { margin: 0; white-space: pre-line; overflow-wrap: anywhere; }
.dck-present__bar {
    display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: var(--space-2) var(--space-3);
    padding: var(--space-2) var(--space-4); background: var(--gov-surface); border-block-start: 1px solid var(--gov-border);
    transition: opacity 0.3s ease;
}
.dck-present__where { margin: 0; font-weight: 600; font-size: var(--text-lg); min-inline-size: 8rem; text-align: center; }
.dck-present__more { display: flex; flex-wrap: wrap; gap: var(--space-2); }
.dck-present__hint { flex-basis: 100%; margin: 0; text-align: center; font-size: var(--text-sm); color: var(--gov-fg-muted); }
.dck-present__big { min-block-size: var(--frame-target, 2.75rem); }
.dck-present :is(button, [tabindex]):focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: var(--focus-ring-offset, 2px); }
/* A mouse at rest: the buttons fade. Any move, key or focus brings them back. */
.dck-present.is-resting .dck-present__bar { opacity: 0; }
.dck-present.is-resting .dck-present__bar:focus-within { opacity: 1; }
.dck-present.is-resting { cursor: none; }
/* Touch: large buttons, always shown; the keyboard hint is left out. */
.dck-present.is-touch .dck-present__big { min-block-size: 3.5rem; min-inline-size: 7rem; font-size: var(--text-lg); }
.dck-present.is-touch .dck-present__hint { display: none; }
/* TV: read from across the room, a thick focus ring. */
[data-screen="tv"] .dck-present :is(button, [tabindex]):focus-visible { outline-width: 5px; outline-color: var(--gov-gold); }
[data-screen="tv"] .dck-present__big { min-block-size: 3.5rem; font-size: var(--text-lg); }
@media (prefers-reduced-motion: reduce) { .dck-present__bar { transition: none; } }
@media (max-width: 40rem) {
    .dck-present__stage { padding: var(--space-2); }
    .dck-present__bar { padding: var(--space-2); }
    .dck-present__where { order: -1; flex-basis: 100%; }
}
</style>
