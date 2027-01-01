<script setup>
/**
 * Map/MapEntryCard — W-1116. One map entry as a reader sees it, or the plain line that nothing shows.
 * `entry` is one answer of App\Services\Atlas\MapChoices.
 */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { languageName } from '@/lib/messageLanguage';
import { listText } from '@/lib/listText.js';
import { distanceShown, isImperial } from '@/lib/units.js';

const props = defineProps({
    entry: { type: Object, default: null },
    title: { type: String, required: true },
    level: { type: Number, default: 4 },
});
const { t, locale } = useI18n();
const kinds = computed(() => [props.entry?.kind].flat().filter(Boolean).map((k) => t('c_personal.mpc_kind_' + k)));
const where = computed(() => (props.entry?.place
    ? t('c_personal.mpc_see_area', { place: props.entry.place.name })
    : (isImperial() ? t('c_personal.mpc_see_square_mi', { n: distanceShown(props.entry?.square?.km) }) : t('c_personal.mpc_see_square', { km: props.entry?.square?.km }))));
</script>

<template>
    <article class="map-entry">
        <component :is="'h' + level" class="map-entry-h">{{ title }}</component>
        <p v-if="!entry" class="frame-row-s">{{ t('c_personal.mpc_see_nothing') }}</p>
        <div v-else class="map-entry-body">
            <img v-if="entry.picture" class="map-entry-pic" :src="entry.picture" :alt="t('c_personal.mpc_field_picture')" />
            <div>
                <p class="frame-row-t">{{ entry.name || t('c_personal.mpc_noname_' + entry.type) }}</p>
                <p class="frame-row-s">{{ where }}</p>
                <p v-if="entry.box" class="frame-row-s">{{ t('c_personal.mpl_from_box', { name: entry.box }) }}</p>
                <p v-if="kinds.length" class="frame-row-s">{{ listText(kinds) }}</p>
                <p v-if="entry.community" class="frame-row-s">{{ t('c_personal.mpc_see_community', { name: entry.community }) }}</p>
                <p v-if="entry.services" class="frame-row-s">{{ t('c_personal.mpc_see_services', { list: listText(entry.services) }) }}</p>
                <p v-if="entry.languages" class="frame-row-s">{{ t('c_personal.mpc_see_languages', { list: listText(entry.languages.map((c) => languageName(c, locale))) }) }}</p>
                <p v-if="entry.note" class="map-entry-note" dir="auto">{{ entry.note }}</p>
                <p v-if="entry.card || entry.address" class="map-entry-link"><a :href="entry.card || entry.address">{{ entry.card ? t('c_personal.mpc_open_card') : entry.address }}</a></p>
            </div>
        </div>
    </article>
</template>

<style scoped>
.map-entry { border: 1px solid var(--gov-border); border-radius: var(--radius-md); padding: var(--space-3); }
.map-entry-h { margin-block: 0 var(--space-2); font-size: var(--text-sm, 0.875rem); }
.map-entry-body { display: flex; gap: var(--space-3); align-items: flex-start; }
.map-entry-body p { margin-block: 0 var(--space-1, 0.25rem); overflow-wrap: anywhere; }
.map-entry-pic { inline-size: 3rem; block-size: 3rem; border-radius: 50%; object-fit: cover; flex: none; }
.map-entry-link a { display: inline-flex; align-items: center; min-block-size: var(--target-min, 2.75rem); }
</style>
