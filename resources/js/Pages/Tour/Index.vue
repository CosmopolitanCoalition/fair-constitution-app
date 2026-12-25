<script setup>
/**
 * Tour/Index — the guided tour overview in the one frame (lane R4).
 *
 * The tour mode lives in composables/useTour.js and ShellV2/TourBar. This page is
 * its door: "Start the tour" arms the mode at stop 1, the first-visit track is the
 * short walk, and the complete walk lists every stop grouped by act. Every link uses
 * tourHref(i), so the index and the bar never drift on step numbers. Public route
 * (/tour), no surface prop.
 */
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { TOUR, FIRST_VISIT, tourStartHref } from '@/registry/surfaces.js';
import { tourHref } from '@/composables/useTour.js';

defineOptions({ layout: AppShellV2 });

const { t } = useI18n();

/* Group TOUR by `act`, keeping order and each stop's global index (tourHref needs
   the index so ?step=N is the true position). */
const acts = computed(() => {
    const order = [];
    const groups = {};
    TOUR.forEach((stop, i) => {
        if (!groups[stop.act]) {
            groups[stop.act] = [];
            order.push(stop.act);
        }
        groups[stop.act].push({ ...stop, i });
    });
    return order.map((act) => ({ act, stops: groups[act] }));
});

/* The first-visit walk: each href resolved to its TOUR stop; a href that is not a
   stop is skipped, so the track never points at a dead step. */
const firstVisit = computed(() => {
    const byHref = {};
    TOUR.forEach((stop, i) => {
        byHref[stop.href] = { ...stop, i };
    });
    return FIRST_VISIT.map((href) => byHref[href]).filter(Boolean);
});

/* A tour act heading through the c_tour catalog (registry text is the fallback). */
const actKey = (act) => 'c_tour.act.' + act.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '');
</script>

<template>
    <CivicPage :title="t('c_front.index.title', 'Walk the whole thing, in order')" :area="t('c_civic_frame.area_learning')">
        <template #intro>
            {{ t('c_front.index.intro_a', { stops: TOUR.length, acts: acts.length, count: acts.length }) }} {{ t('c_front.index.intro_backnext', 'Back / Next') }} {{ t('c_front.index.intro_b', 'bar rides along at the top of every screen, so you can step through the whole experience and iterate as you go. Jump in anywhere.') }}
        </template>
        <template #actions>
            <a class="btn btn--primary" :href="tourStartHref()">
                {{ t('c_front.index.start_tour', 'Start the tour') }} <Icon name="arrow-right" size="sm" />
            </a>
            <Link href="/journeys" class="btn btn--ghost">{{ t('c_civic_frame.ra_rx_journeys') }}</Link>
            <!-- Lane T1: the grand tour of the guides: every guide played one after another with a voice. -->
            <Link href="/tour/flows" class="btn btn--ghost">{{ t('c_flow_tour.title') }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_front.index.lr_note', 'The tour never traps you. Each screen is the real page, fully usable, with the Back / Next bar added on top. Leave the tour any time from the normal menu, or come back here for the full list.') }}</p>
        </template>

        <!-- The first-visit track -->
        <FrameCard :title="t('c_front.index.first_visit_h', 'First visit: ten stops')">
            <p class="civ-note">
                {{ t('c_front.index.first_visit_body', 'The short version, the way a real arrival goes: a friend\'s invite, a live room, home, the living world, and your first ballot. About ten minutes.') }}
            </p>
            <ol class="frame-list ra-gap">
                <li v-for="(o, n) in firstVisit" :key="`fv-${o.i}`">
                    <Link class="frame-row" :href="tourHref(o.i)">
                        <span class="civ-row-mark" aria-hidden="true">{{ n + 1 }}</span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ t('c_tour.stop.' + o.i + '.title', o.title) }}</span>
                            <span class="frame-row-s">{{ t('c_tour.stop.' + o.i + '.blurb', o.blurb) }}</span>
                        </span>
                        <Icon name="chevron-right" size="sm" class="civ-row-chev" />
                    </Link>
                </li>
            </ol>
        </FrameCard>

        <!-- The complete walk, act by act -->
        <h2 class="civ-section-title ra-walk">{{ t('c_front.index.complete_walkthrough', 'The complete walkthrough') }}</h2>
        <FrameCard v-for="g in acts" :key="g.act" :title="t(actKey(g.act), g.act)">
            <ol class="frame-list">
                <li v-for="o in g.stops" :key="`stop-${o.i}`">
                    <Link class="frame-row" :href="tourHref(o.i)">
                        <span class="civ-row-mark" aria-hidden="true">{{ o.i + 1 }}</span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ t('c_tour.stop.' + o.i + '.title', o.title) }}</span>
                            <span class="frame-row-s">{{ t('c_tour.stop.' + o.i + '.blurb', o.blurb) }}</span>
                        </span>
                        <Icon name="chevron-right" size="sm" class="civ-row-chev" />
                    </Link>
                </li>
            </ol>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.ra-gap { margin-block-start: var(--space-3); }
.ra-walk { margin-block-start: var(--space-6); }
.frame-list { margin: 0; padding: 0; }
.civ-row-mark { font-variant-numeric: tabular-nums; font-weight: 600; }
.frame-row-main { min-inline-size: 0; overflow-wrap: anywhere; }
</style>
