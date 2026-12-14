<script setup>
/**
 * Lane deck-factory (W-0646). The print view of one pitch deck, for a PDF.
 *
 * Every slide is drawn in its order, one slide per landscape page (16 by 9). The Export PDF
 * button opens the print dialog of the browser. There the person chooses "Save as PDF". The PDF
 * is made on the person's own device from this page. No outside service takes part.
 * This page has no menus around it, so only the slides are printed.
 */
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import DeckSlide from '@/Components/Media/DeckSlide.vue';

defineOptions({ layout: null });
const props = defineProps({ deck: Object });
const { t } = useI18n();
const slides = computed(() => props.deck?.slides || []);
const back = computed(() => `/workspace/content/${props.deck.project.id}/decks/${props.deck.id}`);

function exportPdf() {
    window.print();
}
</script>

<template>
    <main class="dck-print">
        <div class="dck-print__bar">
            <h1>{{ deck.name }}</h1>
            <p>{{ t('c_personal.dck_print_intro') }}</p>
            <p>{{ t('c_personal.dck_print_how') }}</p>
            <p class="dck-print__actions">
                <Btn variant="primary" @click="exportPdf">{{ t('c_personal.dck_export_pdf') }}</Btn>
                <Link :href="back">{{ t('c_personal.dck_back_to_deck') }}</Link>
            </p>
            <p>{{ t('c_personal.dck_slide_count', { n: slides.length }) }}</p>
        </div>
        <section v-for="(s, i) in slides" :key="s.id" class="dck-print__page" :aria-label="t('c_personal.dck_slide_n', { n: i + 1 })">
            <DeckSlide :slide="s" />
        </section>
    </main>
</template>

<style>
/* A named page: the landscape size applies to the slides only, and never leaks to the print of
   another page after the person leaves this one (the style stays loaded in the app). */
@page dck-slide { size: 297mm 167mm; margin: 0; }
.dck-print { max-width: 60rem; margin: 0 auto; padding: 1rem; }
.dck-print__bar { margin-bottom: 1.5rem; }
.dck-print__actions { display: flex; gap: 1rem; align-items: center; flex-wrap: wrap; }
.dck-print__page { margin-bottom: 1.5rem; }
@media print {
    html, body { margin: 0 !important; padding: 0 !important; background: #ffffff !important; }
    .dck-print { max-width: none; margin: 0; padding: 0; }
    .dck-print__bar { display: none !important; }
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
