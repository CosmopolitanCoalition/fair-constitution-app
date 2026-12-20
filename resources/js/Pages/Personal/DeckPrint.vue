<script setup>
/**
 * Lane deck-factory (W-0646). The print view of one pitch deck, for a PDF.
 *
 * Every slide is drawn in its order, one slide per landscape page (16 by 9). The Export PDF
 * button opens the print dialog of the browser. There the person chooses "Save as PDF". The PDF
 * is made on the person's own device from this page. No outside service takes part.
 * This page has no menus around it, and the head card is hidden in print, so only the slides
 * are printed.
 */
import { computed } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import DeckSlide from '@/Components/Media/DeckSlide.vue';

defineOptions({ layout: null });
const props = defineProps({ deck: Object, no_file: Boolean });
const { t } = useI18n();
const slides = computed(() => props.deck?.slides || []);
const back = computed(() => `/workspace/content/${props.deck.project.id}/decks/${props.deck.id}`);

function exportPdf() {
    window.print();
}
</script>

<template>
    <Head :title="deck.name" />
    <main class="dck-print">
        <header class="frame-card dck-print__bar">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="file-text" size="sm" /></span><h1>{{ deck.name }}</h1></div>
            <p>{{ t('c_personal.dck_print_intro') }}</p>
            <p>{{ t('c_personal.dck_print_how') }}</p>
            <p v-if="no_file" role="status" class="settings-notice"><Icon name="info" size="sm" /> {{ t('c_personal.dck_pdf_file_none') }}</p>
            <p class="dck-print__count"><span class="frame-chip frame-chip--muted"><Icon name="image" size="sm" />{{ t('c_personal.dck_slide_count', { n: slides.length }) }}</span></p>
            <div class="frame-card-foot">
                <Btn variant="primary" :disabled="!slides.length" @click="exportPdf"><Icon name="file-text" size="sm" />{{ t('c_personal.dck_export_pdf') }}</Btn>
                <a v-if="slides.length && !no_file" :href="`${back}/pdf`" class="btn btn--ghost" download><Icon name="arrow-down" size="sm" />{{ t('c_personal.dck_pdf_file') }}</a>
                <Link :href="back" class="btn btn--ghost"><Icon name="arrow-left" size="sm" />{{ t('c_personal.dck_back_to_deck') }}</Link>
            </div>
        </header>
        <p v-if="!slides.length" class="dck-print__empty">{{ t('c_personal.dck_empty') }}</p>
        <section v-for="(s, i) in slides" :key="s.id" class="dck-print__page" :aria-label="t('c_personal.dck_slide_n', { n: i + 1 })">
            <DeckSlide :slide="s" />
        </section>
    </main>
</template>

<style>
/* A named page: the landscape size applies to the slides only, and never leaks to the print of
   another page after the person leaves this one (the style stays loaded in the app). */
@page dck-slide { size: 297mm 167mm; margin: 0; }
.dck-print { max-inline-size: 60rem; margin: 0 auto; padding: var(--space-4); display: grid; gap: var(--space-5); }
.dck-print__bar h1 { margin: 0; font-size: var(--text-2xl); flex: 1; overflow-wrap: anywhere; }
.dck-print__bar p { margin: 0 0 var(--space-2); overflow-wrap: anywhere; }
.dck-print__count { margin: 0; }
.dck-print__empty { margin: 0; }
.dck-print :is(a, button):focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: var(--focus-ring-offset, 2px); }
@media (max-width: 40rem) { .dck-print { padding: var(--space-2); } }
@media print {
    html, body { margin: 0 !important; padding: 0 !important; background: none !important; }
    .dck-print { display: block; max-inline-size: none; margin: 0; padding: 0; }
    .dck-print__bar, .dck-print__empty { display: none !important; }
    .dck-print__page {
        page: dck-slide;
        width: 297mm; height: 167mm; margin: 0; overflow: hidden;
        break-after: page; page-break-after: always; break-inside: avoid; page-break-inside: avoid;
        -webkit-print-color-adjust: exact; print-color-adjust: exact;
    }
    .dck-print__page:last-child { break-after: auto; page-break-after: auto; }
    .dck-print__page .dck-slide { width: 297mm; height: 167mm; border: 0; aspect-ratio: auto; }
}
</style>
