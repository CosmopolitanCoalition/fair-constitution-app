<script setup>
/**
 * Lane deck-factory (W-0646). The present view of one pitch deck.
 *
 * One slide fills the stage. The right arrow, the down arrow and OK move to the next slide. The
 * left arrow and the up arrow move back. Back (or Escape) returns to the deck. This works on a
 * TV remote: the stage keeps its own arrow keys (data-tv-keys="own"), so the TV input of the
 * shell does not move the focus while a deck is shown. The speaker notes can be shown below.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import DeckSlide from '@/Components/Media/DeckSlide.vue';
import { deckKeyMove, deckStep } from '@/lib/deck.js';

const props = defineProps({ deck: Object });
const { t } = useI18n();
const at = ref(0);
const showNotes = ref(false);
const stage = ref(null);
const slides = computed(() => props.deck?.slides || []);
const slide = computed(() => slides.value[at.value] || null);
const back = computed(() => `/workspace/content/${props.deck.project.id}/decks/${props.deck.id}`);

function go(move) {
    if (move === 'exit') { router.visit(back.value); return; }
    at.value = deckStep(at.value, slides.value.length, move);
}

/* The remote keys act before the focus keys of the TV menus. */
function onKey(e) {
    if (document.querySelector('[data-jarvis-card]')) return;
    const el = document.activeElement;
    const typing = !!el?.closest?.('input, textarea, select, [contenteditable="true"]');
    const onControl = !!el && el !== document.body && el !== stage.value && !!el.closest?.('a, button, summary');
    const move = deckKeyMove(e, { typing, onControl });
    if (!move) return;
    e.preventDefault();
    e.stopPropagation();
    go(move);
}

function fullScreen() {
    const el = stage.value;
    if (document.fullscreenElement) document.exitFullscreen?.().catch(() => {});
    else el?.requestFullscreen?.().catch(() => {});
}

onMounted(() => {
    window.addEventListener('keydown', onKey, true);
    stage.value?.focus();
});
onBeforeUnmount(() => window.removeEventListener('keydown', onKey, true));
</script>

<template>
    <div class="dck-present" data-tv-keys="own">
        <p class="cluster">
            <Link :href="back">{{ t('c_personal.dck_back_to_deck') }}</Link>
            <span class="muted">{{ t('c_personal.dck_keys_hint') }}</span>
        </p>
        <div ref="stage" class="dck-present__stage" tabindex="0" :aria-label="t('c_personal.dck_stage_label', { name: deck.name })" :aria-roledescription="t('c_personal.dck_slide_role')">
            <DeckSlide v-if="slide" :slide="slide" />
            <p v-else>{{ t('c_personal.dck_empty') }}</p>
        </div>
        <p class="dck-present__where" role="status">{{ t('c_personal.dck_where', { n: slides.length ? at + 1 : 0, total: slides.length }) }}</p>
        <div class="cluster">
            <Btn variant="secondary" :disabled="at === 0" @click="go('back')">{{ t('c_personal.dck_previous') }}</Btn>
            <Btn variant="primary" :disabled="at >= slides.length - 1" @click="go('next')">{{ t('c_personal.dck_next') }}</Btn>
            <Btn variant="ghost" :pressed="showNotes" @click="showNotes = !showNotes">{{ t('c_personal.dck_show_notes') }}</Btn>
            <Btn variant="ghost" @click="fullScreen">{{ t('c_personal.dck_full_screen') }}</Btn>
        </div>
        <section v-if="showNotes && slide" aria-labelledby="dck-pnotes">
            <h2 id="dck-pnotes">{{ t('c_personal.dck_notes') }}</h2>
            <p class="dck-present__notes">{{ slide.notes || t('c_personal.dck_no_notes') }}</p>
        </section>
    </div>
</template>

<style scoped>
.dck-present { display: grid; gap: var(--space-3, 0.75rem); }
.dck-present__stage { max-width: min(100%, calc((100vh - 12rem) * 16 / 9)); width: 100%; margin: 0 auto; background: #000000; }
.dck-present__stage:focus-visible { outline: 3px solid var(--gov-focus, #ffbf47); outline-offset: 2px; }
.dck-present__stage:fullscreen { max-width: none; display: flex; align-items: center; justify-content: center; }
.dck-present__stage:fullscreen > * { width: min(100vw, calc(100vh * 16 / 9)); }
.dck-present__where { text-align: center; margin: 0; }
.dck-present__notes { white-space: pre-line; }
</style>
