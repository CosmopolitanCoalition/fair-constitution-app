<script setup>
/**
 * Community/CivicPage — the page of a Community screen in the one frame (lane R4).
 *
 * The frame already shows the space, the page name, the person and the place chain
 * (planet to neighbourhood). This draws the rest of the page head the design gives
 * every space page (public/design/frame): the eyebrow (the Community mark, then the
 * area in plain words), the one h1, one intro line and the actions. The #about slot
 * goes to the Learn drawer, as PageScaffold does. It never shows a role and never a
 * second bar or back row.
 *
 *   <CivicPage :surface="surface" :title="...">
 *       <template #intro>One line.</template>
 *       <template #actions><Btn ...>…</Btn></template>
 *       …cards…
 *   </CivicPage>
 */
import { computed, inject } from 'vue';
import { Head } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import LearnContent from '@/Components/Surface/LearnContent.vue';
import ReferenceText from '@/Components/Ui/ReferenceText.vue';
import '../../../css/cga/community.css';

const props = defineProps({
    /** SurfaceMeta record; falls back to the frame's surface page prop. */
    surface: { type: Object, default: null },
    /** The h1 and the window title. */
    title: { type: String, default: null },
    /** The area in plain words; the default is read from the surface module. False: no area (the page title already names it). */
    area: { type: [String, Boolean], default: null },
});

const { t } = useI18n({ useScope: 'global' });
const injected = inject('cga:surface', null);
const meta = computed(() => props.surface ?? injected?.value ?? null);
const frameTitle = inject('cga:page-title', null);
const pageTitle = computed(() => props.title || meta.value?.title || frameTitle?.value || '');

/* The surface module is a code word ('electoral', 'jurisdictions'); the eyebrow says the area in plain words. */
const AREAS = {
    civic: () => t('c_civic_frame.area_civic'),
    shared: () => t('c_civic_frame.area_civic'),
    electoral: () => t('c_civic_frame.area_elections'),
    elections: () => t('c_civic_frame.area_elections'),
    jurisdictions: () => t('c_civic_frame.area_places'),
    legislature: () => t('c_civic_frame.area_chamber'),
    'legislature-home': () => t('c_civic_frame.area_chamber'),
    executive: () => t('c_civic_frame.area_executive'),
    judiciary: () => t('c_civic_frame.area_courts'),
    system: () => t('c_civic_frame.area_records'),
    social: () => t('c_civic_frame.area_square'),
    'live-rooms': () => t('c_civic_frame.area_rooms'),
    education: () => t('c_civic_frame.area_learning'),
    learn: () => t('c_civic_frame.area_learning'),
    support: () => t('c_civic_frame.area_help'),
    market: () => t('c_civic_frame.area_market'),
    economy: () => t('c_civic_frame.area_money'),
};
const areaLabel = computed(() => {
    if (props.area === false) return '';
    if (props.area) return props.area;
    const mod = meta.value?.module ?? '';
    return Object.prototype.hasOwnProperty.call(AREAS, mod) ? AREAS[mod]() : '';
});
</script>

<template>
    <Head :title="pageTitle" />
    <div class="frame-page civ-page">
        <header class="frame-page-head sp-community">
            <div class="frame-ph-text">
                <p class="frame-eyebrow">
                    <span class="frame-dotmark" aria-hidden="true"></span>
                    <span>{{ t('c_frame.space_community') }}</span>
                    <template v-if="areaLabel"><span class="civ-eyebrow-sep" aria-hidden="true">›</span><span>{{ areaLabel }}</span></template>
                </p>
                <h1 tabindex="-1">{{ pageTitle }}</h1>
                <p v-if="$slots.intro" class="frame-intro"><ReferenceText><slot name="intro" /></ReferenceText></p>
            </div>
            <div v-if="$slots.actions" class="frame-card-foot civ-actions"><slot name="actions" /></div>
        </header>

        <LearnContent v-if="$slots.about">
            <ReferenceText><slot name="about" /></ReferenceText>
        </LearnContent>

        <slot />
    </div>
</template>
