<script setup>
/**
 * Community/PlaceRow — the one place row of a Community page, inside the page (redesign polish).
 *
 * The header holds only the space mark, the page title and the header buttons. The place chain is
 * here, once, at the top of the page: it starts at the planet for ordinary use. The levels above the
 * planet (the cosmic address) sit behind "More". When the viewed place is not the viewer's own place,
 * the row also links back to the viewer's place. A page that draws its own place row (the place
 * browser) is listed in OWN_PLACE_ROW_PAGES (lib/spaces.js) and the frame leaves this row out.
 */
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';

const props = defineProps({
    /** { id, name, slug, admLevel } */
    current: { type: Object, required: true },
    /** Root → current: [{ id, name, slug, admLevel }] */
    chain: { type: Array, default: () => [] },
    /** The cosmic address above the planet, as one line. */
    cosmicPrefix: { type: String, default: '' },
    /** The viewer's own place when it differs from the viewed one: { name, slug }. */
    home: { type: Object, default: null },
    /** The place browser: each step opens the list of places inside it, and the row starts at the worlds. */
    browse: { type: Boolean, default: false },
});
const { t } = useI18n({ useScope: 'global' });
/* The planet is the first level shown; anything above it is the cosmic address. */
const steps = computed(() => {
    const list = props.chain.length ? props.chain : [props.current];
    return list.filter((j) => Number(j.admLevel ?? j.adm_level ?? 0) >= 0);
});
const stepHref = (jur) => (props.browse ? `/jurisdictions?parent=${encodeURIComponent(jur.slug)}` : `/jurisdictions/${jur.slug}`);
</script>

<template>
    <nav class="place-row sp-community" :aria-label="t('c_frame.place_row_label', 'Place')">
        <span class="frame-mk place-row-mk" aria-hidden="true"><Icon name="map-pin" size="sm" /></span>
        <ol class="place-row-chain">
            <li v-if="browse"><Link href="/jurisdictions?scope=roots">{{ t('places.worlds') }}</Link></li>
            <li v-for="(jur, i) in steps" :key="jur.id">
                <span v-if="i > 0 || browse" class="place-row-sep" aria-hidden="true">›</span>
                <Link v-if="jur.slug && jur.id !== current.id" :href="stepHref(jur)">{{ jur.name }}</Link>
                <span v-else aria-current="location" class="place-row-here">{{ jur.name }}</span>
            </li>
        </ol>
        <Link v-if="current.slug && !browse" :href="`/jurisdictions?parent=${encodeURIComponent(current.slug)}`" class="btn btn--ghost btn--sm">{{ t('places.places_inside') }}</Link>
        <Link v-if="home?.slug" :href="`/jurisdictions/${home.slug}`" class="btn btn--ghost btn--sm"><Icon name="home" size="sm" />{{ home.name }}</Link>
        <slot />
        <details v-if="cosmicPrefix" class="place-row-more">
            <summary>{{ t('c_frame.place_row_more', 'More') }}</summary>
            <p class="place-row-cosmic">{{ cosmicPrefix }}</p>
        </details>
    </nav>
</template>

<style>
.place-row { display: flex; align-items: center; flex-wrap: wrap; gap: var(--space-2) var(--space-3); margin-block-end: var(--space-3); }
.place-row-mk { inline-size: 1.75rem; block-size: 1.75rem; }
.place-row-chain { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-1) var(--space-2); list-style: none; margin: 0; padding: 0; min-inline-size: 0; }
.place-row-chain li { display: inline-flex; align-items: center; gap: var(--space-2); overflow-wrap: anywhere; }
.place-row-sep { color: var(--gov-fg-muted); }
.place-row-here { font-weight: 600; }
.place-row-more > summary { cursor: pointer; color: var(--gov-fg-muted); min-block-size: var(--frame-target); display: inline-flex; align-items: center; }
.place-row-cosmic { margin: var(--space-1) 0 0; color: var(--gov-fg-muted); font-size: var(--text-sm); overflow-wrap: anywhere; }
</style>
