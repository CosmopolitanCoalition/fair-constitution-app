<script setup>
/**
 * Civic/Journeys — the journeys directory (mockups-v3-wiring Phase 3c;
 * design contract mockups/v3 index.html #journeys-h + fixtures-v2.js).
 *
 * Every guided arc, grouped by interaction class (§7 honest map), each card
 * carrying the viewer's own durable progress (server-side journey_progress,
 * no longer the mockups' localStorage). Planned journeys show honestly as
 * planned — no CTA, never a locked door. Soft-gate rule everywhere: a
 * journey nudges, it never blocks, and a medal grants nothing.
 */
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import { CLASSES, JOURNEYS_BY_ID } from '@/registry/journeys.js';

/* Phase-2 restyle wave: the v3 player chrome (MASTER_PLAN). */
defineOptions({ layout: AppShellV2 });
const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    /** config/cga/journeys.php merged with the viewer's progress. */
    journeys: { type: Array, default: () => [] },
});
const page = usePage();
const signedIn = computed(() => !!page.props.auth?.user);

/* Group by interaction class, in the §7 display order; display data
   (clsLabel, flagship) rides in from the client registry by id. */
const groups = computed(() =>
    CLASSES.map((cls) => ({
        ...cls,
        journeys: props.journeys
            /* 'awarded': the server gives the medal (the two setup journeys); listed like a live one. */
            .filter((j) => j.cls === cls.id && (j.status === 'live' || j.status === 'awarded'))
            .map((j) => ({ ...j, display: JOURNEYS_BY_ID[j.id] ?? null })),
    })).filter((group) => group.journeys.length > 0),
);
</script>

<template>
    <PageScaffold :surface="surface">
        <template #intro>
            {{ t('places.journeys.intro', 'Learn by doing — each journey walks you through one real process, step by step. Finishing one goes on your profile.') }}
        </template>
        <template #about>
            <p>
                {{ t('places.journeys.about_before', 'A journey is a guided arc over the real institutions — you mark off each step as you take it, and completing the whole arc earns a medal on') }}
                <Link href="/civic/record?tab=achievements">{{ t('places.journeys.about_profile', 'your profile') }}</Link>{{ t('places.journeys.about_after', '. A medal never changes a vote, a seat, or what you are allowed to do.') }}
            </p>
        </template>

        <p><Link href="/learn">{{ t('places.journeys.back_learn', '← Learn & help') }}</Link></p>
        <p v-if="!groups.length">{{ t('places.journeys.none', 'No guided journeys are available yet. You can explore the lessons in Learn & help.') }}</p>
        <section v-for="group in groups" :key="group.id" :aria-labelledby="`jcls-${group.id}`">
            <h2 :id="`jcls-${group.id}`">{{ t('c_journeys.class.' + group.id, group.label) }}</h2>

            <div class="role-grid">
                <div v-for="j in group.journeys" :key="j.id" class="card stack" style="gap: var(--space-2)">
                    <div class="cluster" style="justify-content: space-between; align-items: baseline">
                        <h3 style="margin: 0">{{ t('c_journeys.' + j.id + '.title', j.title) }}</h3>
                    </div>

                    <!-- steps-done meter — n of N -->
                    <div class="cluster" style="justify-content: space-between; align-items: baseline">
                        <span v-if="j.completed" class="cc-small">
                            <Icon name="award" size="sm" /> {{ t('places.journeys.complete', 'Journey complete') }}
                        </span>
                        <span v-else-if="signedIn" class="cc-small">{{ t('places.journeys.steps_progress', { done: j.steps_done, total: j.steps_total }) }}</span>
                        <span v-else class="cc-small">{{ t('places.journeys.steps_total', { total: j.steps_total }) }}</span>
                        <StatusBadge v-if="j.status === 'planned'" tone="neutral" icon="clock">
                            {{ t('places.journeys.planned', 'Planned') }}
                        </StatusBadge>
                    </div>
                    <div
                        v-if="signedIn && j.steps_total > 0"
                        class="meter"
                        role="meter"
                        aria-valuemin="0"
                        :aria-valuemax="j.steps_total"
                        :aria-valuenow="j.steps_done"
                        :aria-label="t('places.journeys.progress_aria', { done: j.steps_done, total: j.steps_total })"
                    >
                        <span
                            class="meter-fill"
                            :class="{ 'meter-fill--met': j.completed }"
                            :style="{ 'inline-size': `${Math.round((j.steps_done / j.steps_total) * 100)}%` }"
                        ></span>
                    </div>

                    <!-- planned journeys carry no CTA — honest, never a locked door -->
                    <p v-if="j.status === 'planned'" class="gloss" style="margin: 0">
                        {{ t('places.journeys.planned_note', 'Not live in this world yet — it arrives with a later phase.') }}
                    </p>
                    <div v-else class="cluster">
                        <Btn :as="Link" :href="`/journeys/${j.id}`" variant="secondary" size="sm">
                            {{ j.steps_done > 0 ? t('places.journeys.continue', 'Continue') : t('places.journeys.start', 'Start') }}
                            <Icon name="arrow-right" size="sm" />
                        </Btn>
                        <span v-if="j.completed" class="cc-small">{{ t('places.journeys.on_profile', 'On your profile.') }}</span>
                    </div>
                </div>
            </div>
        </section>
    </PageScaffold>
</template>
