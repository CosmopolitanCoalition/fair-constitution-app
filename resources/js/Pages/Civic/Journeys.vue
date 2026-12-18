<script setup>
/**
 * Civic/Journeys — the guided walks of civic procedures in the one frame (lane R4).
 *
 * Every journey that runs in this world, grouped by its kind, each row with the
 * viewer's own saved progress (journey_progress on the server). A journey guides;
 * it never blocks, and a medal grants nothing. Props are unchanged.
 */
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { CLASSES, JOURNEYS_BY_ID } from '@/registry/journeys.js';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    /** config/cga/journeys.php merged with the viewer's progress. */
    journeys: { type: Array, default: () => [] },
});
const page = usePage();
const signedIn = computed(() => !!page.props.auth?.user);

/* Group by kind, in the registry's display order. Only journeys that run in this
   world are listed ('awarded': the server gives the medal; listed like a live one). */
const groups = computed(() =>
    CLASSES.map((cls) => ({
        ...cls,
        journeys: props.journeys
            .filter((j) => j.cls === cls.id && (j.status === 'live' || j.status === 'awarded'))
            .map((j) => ({ ...j, display: JOURNEYS_BY_ID[j.id] ?? null })),
    })).filter((group) => group.journeys.length > 0),
);

const pct = (j) => (j.steps_total ? Math.round((j.steps_done / j.steps_total) * 100) : 0);
</script>

<template>
    <CivicPage :surface="surface" :area="t('c_civic_frame.area_learning')">
        <template #intro>
            {{ t('places.journeys.intro', 'Learn by doing — each journey walks you through one real process, step by step. Finishing one goes on your profile.') }}
        </template>
        <template #actions>
            <Link href="/learn" class="btn btn--ghost">{{ t('c_civic_frame.ra_jy_learn') }}</Link>
            <Link v-if="signedIn" href="/civic/record?tab=achievements" class="btn btn--ghost">{{ t('c_civic_frame.ra_jy_medals') }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_civic_frame.ra_jy_about') }}</p>
        </template>

        <FrameCard v-if="!groups.length" :title="t('c_civic_frame.ra_jy_title')">
            <EmptyState icon="list-checks" :title="t('c_civic_frame.ra_jy_none_title')" :body="t('places.journeys.none', 'No guided journeys are available yet. You can explore the lessons in Learn & help.')">
                <Link href="/learn" class="btn btn--secondary">{{ t('c_civic_frame.ra_jy_learn') }}</Link>
            </EmptyState>
        </FrameCard>

        <FrameCard v-for="group in groups" :key="group.id" :title="t('c_journeys.class.' + group.id, group.label)">
            <ul class="frame-list">
                <li v-for="j in group.journeys" :key="j.id">
                    <Link :href="`/journeys/${j.id}`" class="frame-row ra-row">
                        <span class="civ-row-mark" aria-hidden="true"><Icon :name="j.completed ? 'award' : 'list-checks'" size="sm" /></span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ t('c_journeys.' + j.id + '.title', j.title) }}</span>
                            <span v-if="signedIn && !j.completed" class="frame-row-s">{{ t('places.journeys.steps_progress', { done: j.steps_done, total: j.steps_total }) }}</span>
                            <span v-else-if="!signedIn" class="frame-row-s">{{ t('places.journeys.steps_total', { total: j.steps_total }) }}</span>
                            <span
                                v-if="signedIn && j.steps_total > 0 && !j.completed"
                                class="meter ra-meter"
                                role="meter"
                                aria-valuemin="0"
                                :aria-valuemax="j.steps_total"
                                :aria-valuenow="j.steps_done"
                                :aria-label="t('places.journeys.progress_aria', { done: j.steps_done, total: j.steps_total })"
                            ><span class="meter-fill" :style="{ 'inline-size': `${pct(j)}%` }"></span></span>
                        </span>
                        <span class="frame-row-end ra-end">
                            <CivicChip v-if="j.completed" tone="ok" icon="award">{{ t('places.journeys.complete', 'Journey complete') }}</CivicChip>
                            <span v-else class="civ-note">{{ j.steps_done > 0 ? t('places.journeys.continue', 'Continue') : t('places.journeys.start', 'Start') }}</span>
                            <Icon name="chevron-right" size="sm" class="civ-row-chev" />
                        </span>
                    </Link>
                </li>
            </ul>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.ra-row { flex-wrap: wrap; }
.ra-meter { display: block; margin-block-start: var(--space-2); max-inline-size: 16rem; }
.ra-end { display: flex; align-items: center; gap: var(--space-2); }
.frame-row-main { min-inline-size: 0; overflow-wrap: anywhere; flex: 1 1 14rem; }
</style>
