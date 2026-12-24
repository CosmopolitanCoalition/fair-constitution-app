<script setup>
/**
 * Lane deck-factory (W-0646). One slide of a pitch deck, drawn in its layout.
 *
 * The slide is a 16 by 9 box. Text sizes follow the width of the box, so the same slide reads
 * the same in the editor, in the present view on a TV and on a printed page.
 * Every text is plain text and is shown escaped. A text from a model is never read as markup.
 */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { deckColumns, deckLines } from '@/lib/deck.js';

const props = defineProps({ slide: { type: Object, required: true } });
const { t } = useI18n();
const layout = computed(() => props.slide.layout || 'statement');
const lines = computed(() => deckLines(props.slide.body));
const columns = computed(() => deckColumns(props.slide.body));
</script>

<template>
    <div class="dck-slide" :class="`dck-slide--${layout}`">
        <div class="dck-slide__in">
            <template v-if="layout === 'title'">
                <div class="dck-slide__center">
                    <p class="dck-slide__title">{{ slide.heading }}</p>
                    <p v-if="slide.body" class="dck-slide__sub">{{ slide.body }}</p>
                </div>
            </template>
            <template v-else-if="layout === 'two_columns'">
                <p class="dck-slide__heading">{{ slide.heading }}</p>
                <div class="dck-slide__cols">
                    <ul><li v-for="(l, i) in columns[0]" :key="`a${i}`">{{ l }}</li></ul>
                    <ul><li v-for="(l, i) in columns[1]" :key="`b${i}`">{{ l }}</li></ul>
                </div>
            </template>
            <template v-else-if="layout === 'picture_text'">
                <p class="dck-slide__heading">{{ slide.heading }}</p>
                <div class="dck-slide__pic">
                    <img v-if="slide.picture_url" :src="slide.picture_url" :alt="t('c_personal.dck_picture_alt', { heading: slide.heading || '' })">
                    <div v-else class="dck-slide__nopic" aria-hidden="true" />
                    <p class="dck-slide__body">{{ slide.body }}</p>
                </div>
            </template>
            <template v-else-if="layout === 'numbers'">
                <p class="dck-slide__heading">{{ slide.heading }}</p>
                <ul class="dck-slide__numbers">
                    <li v-for="(l, i) in lines" :key="i">{{ l }}</li>
                </ul>
            </template>
            <template v-else-if="layout === 'ask'">
                <div class="dck-slide__center">
                    <p class="dck-slide__title">{{ slide.heading }}</p>
                    <p v-if="slide.body" class="dck-slide__body">{{ slide.body }}</p>
                </div>
            </template>
            <template v-else>
                <p class="dck-slide__heading">{{ slide.heading }}</p>
                <p class="dck-slide__statement">{{ slide.body }}</p>
            </template>
            <img v-if="slide.picture_url && layout !== 'picture_text'" class="dck-slide__corner" :src="slide.picture_url" :alt="t('c_personal.dck_picture_alt', { heading: slide.heading || '' })">
        </div>
    </div>
</template>

<style scoped>
.dck-slide {
    container-type: inline-size;
    position: relative;
    aspect-ratio: 16 / 9;
    width: 100%;
    overflow: hidden;
    box-sizing: border-box;
    background: #ffffff;
    color: #111111;
    border: 1px solid var(--gov-border);
}
/* The text sizes follow the width of the slide box (cqw is one hundredth of that width). */
.dck-slide__in {
    position: absolute;
    inset: 0;
    box-sizing: border-box;
    padding: 5% 6%;
    display: flex;
    flex-direction: column;
    font-size: 1rem;
    font-size: 2.6cqw;
    line-height: 1.3;
}
.dck-slide p, .dck-slide ul { margin: 0; }
.dck-slide__heading { font-weight: 700; font-size: 1.8em; margin-bottom: 0.6em !important; }
.dck-slide__center { margin: auto 0; text-align: center; }
.dck-slide__title { font-weight: 700; font-size: 2.6em; line-height: 1.15; }
.dck-slide__sub, .dck-slide__body, .dck-slide__statement { white-space: pre-line; }
.dck-slide__sub { margin-top: 0.8em !important; font-size: 1.1em; }
.dck-slide__statement { font-size: 1.4em; }
.dck-slide--ask .dck-slide__body { margin-top: 0.8em !important; font-size: 1.3em; }
.dck-slide__cols { display: grid; grid-template-columns: 1fr 1fr; gap: 6%; }
.dck-slide__cols ul, .dck-slide__numbers { padding-inline-start: 1.2em; }
.dck-slide__numbers { list-style: none; padding-inline-start: 0; display: grid; grid-template-columns: repeat(auto-fit, minmax(30%, 1fr)); gap: 0.6em; }
.dck-slide__numbers li { font-size: 1.5em; font-weight: 700; }
.dck-slide__pic { display: grid; grid-template-columns: 45% 1fr; gap: 5%; flex: 1; min-height: 0; }
.dck-slide__pic img, .dck-slide__nopic { width: 100%; height: 100%; object-fit: cover; min-height: 0; }
.dck-slide__nopic { background: #eeeeee; }
.dck-slide__corner { position: absolute; inset-inline-end: 4%; bottom: 6%; width: 22%; max-height: 35%; object-fit: contain; }
</style>
