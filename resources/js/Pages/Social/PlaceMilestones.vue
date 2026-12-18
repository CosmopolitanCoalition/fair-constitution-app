<script setup>
/**
 * Social/PlaceMilestones — lane milestones (W-0706).
 *
 * The public milestone wall of a place: its own milestones, then the milestones of the places
 * inside it. Both lists are paged and read from the milestone table only. A milestone names a
 * place and a date, never a person. The page has no action. Shown in the one frame.
 */
import { ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

defineOptions({ layout: AppShellV2 });

const props = defineProps({
    place: { type: Object, required: true },
    parent: { type: Object, default: null },
    own: { type: Object, default: () => ({ items: [], next: null }) },
    children: { type: Object, default: () => ({ items: [], next: null }) },
    catalog: { type: Array, default: () => [] },
});

const { t } = useI18n({ useScope: 'global' });
const localeFmt = useLocaleFormat();
const lists = ref({
    own: { items: [...(props.own.items || [])], next: props.own.next },
    children: { items: [...(props.children.items || [])], next: props.children.next },
});
const busy = ref(''), error = ref('');
const when = (iso) => (iso ? localeFmt.date(new Date(iso)) : '');

async function more(list) {
    const cur = lists.value[list];
    if (!cur.next || busy.value) return;
    busy.value = list; error.value = '';
    try {
        const q = new URLSearchParams({ list, cursor: cur.next });
        const r = await fetch(`/jurisdictions/${encodeURIComponent(props.place.slug)}/milestones/data?${q}`, { headers: { Accept: 'application/json' } });
        if (!r.ok) throw new Error();
        const j = await r.json();
        cur.items.push(...(j.items || []));
        cur.next = j.next || null;
    } catch {
        error.value = t('c_personal.mls_load_failed');
    } finally {
        busy.value = '';
    }
}
</script>

<template>
    <CivicPage :title="t('c_personal.mls_wall_title', { place: place.name })" :area="t('c_civic_frame.area_places')">
        <template #intro>{{ t('c_personal.mls_wall_intro') }}</template>
        <template #actions>
            <Link :href="`/jurisdictions/${place.slug}`" class="btn btn--ghost">{{ place.name }}</Link>
            <Link v-if="parent" :href="`/jurisdictions/${parent.slug}/milestones`" class="btn btn--ghost">{{ t('c_personal.mls_up', { place: parent.name }) }}</Link>
        </template>

        <p v-if="error" class="civ-actions" role="alert"><CivicChip tone="bad">{{ error }}</CivicChip></p>

        <FrameCard :title="t('c_personal.mls_own_title')">
            <ul v-if="lists.own.items.length" class="frame-list">
                <li v-for="m in lists.own.items" :key="m.id" class="frame-row">
                    <span class="civ-row-mark" aria-hidden="true"><Icon name="award" size="sm" /></span>
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ m.name_key ? t(m.name_key) : t('c_civic_frame.stage_unknown') }}</span>
                        <span v-if="m.description_key" class="frame-row-s">{{ t(m.description_key) }}</span>
                    </span>
                    <span class="frame-row-end"><CivicChip tone="ok" icon="check">{{ t('c_personal.mls_reached_on', { date: when(m.earned_at) }) }}</CivicChip></span>
                </li>
            </ul>
            <EmptyState v-else icon="award" :title="t('c_personal.mls_own_none')" />
            <div v-if="lists.own.next" class="civ-actions frame-card-foot">
                <button type="button" class="btn btn--secondary btn--sm" :disabled="busy === 'own'" @click="more('own')">{{ t('c_personal.mls_more') }}</button>
            </div>
        </FrameCard>

        <FrameCard :title="t('c_personal.mls_children_title', { place: place.name })">
            <ul v-if="lists.children.items.length" class="frame-list">
                <li v-for="m in lists.children.items" :key="`${m.place.id}-${m.id}`" class="frame-row">
                    <span class="civ-row-mark" aria-hidden="true"><Icon name="map-pin" size="sm" /></span>
                    <span class="frame-row-main">
                        <Link v-if="m.place.slug" :href="`/jurisdictions/${m.place.slug}/milestones`" class="frame-row-t">{{ m.place.name }}</Link>
                        <span v-else class="frame-row-t">{{ m.place.name }}</span>
                        <span class="frame-row-s">{{ m.name_key ? t(m.name_key) : t('c_civic_frame.stage_unknown') }}</span>
                    </span>
                    <span class="frame-row-end"><CivicChip tone="ok" icon="check">{{ t('c_personal.mls_reached_on', { date: when(m.earned_at) }) }}</CivicChip></span>
                </li>
            </ul>
            <EmptyState v-else icon="map-pin" :title="t('c_personal.mls_children_none')" />
            <div v-if="lists.children.next" class="civ-actions frame-card-foot">
                <button type="button" class="btn btn--secondary btn--sm" :disabled="busy === 'children'" @click="more('children')">{{ t('c_personal.mls_more') }}</button>
            </div>
        </FrameCard>

        <FrameCard :title="t('c_personal.mls_catalog_title')">
            <p class="civ-note">{{ t('c_personal.mls_catalog_intro') }}</p>
            <ul class="frame-list">
                <li v-for="c in catalog" :key="c.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t(c.name_key) }}</span>
                        <span class="frame-row-s">{{ t(c.description_key) }}</span>
                    </span>
                </li>
            </ul>
        </FrameCard>
    </CivicPage>
</template>
