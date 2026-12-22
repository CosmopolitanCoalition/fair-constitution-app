<script setup>
/**
 * Frame/CommunityHome — the Community space home (lane F1, GET /spaces/community).
 * The person's places from the neighbourhood to the planet, their offices (the derived roles,
 * read now and never stored) with the pages each office works on, and the open elections in
 * their places. Work row W-0866: an office card lists the open work of the office first (an open
 * floor vote names its bill and opens the chamber-vote flow at the step where the member votes). A person with no confirmed home sees the step that sets it.
 */
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import SpacePages from '@/Components/Frame/SpacePages.vue';
// Lane GF4: the ballot guide while a race is open to the person, and the way to every guide.
// Work row W-0868: the guide of an office the person gained.
import FlowOffers from '@/Components/Flows/FlowOffers.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import { referenceLabel } from '@/lib/referenceLabels.js';
import { PAGES, pageHref } from '@/registry/surfaces.js';
import { SET_HOME_HREF } from '@/lib/spaces.js';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
const lf = useLocaleFormat(); // dates and numbers in the app language

const props = defineProps({
    places: { type: Object, default: () => ({ current: null, chain: [] }) },
    offices: { type: Array, default: () => [] },
    elections: { type: Array, default: () => [] },
    /* Work row W-0866: the open work of each office, by office id (OfficeWork). */
    work: { type: Object, default: () => ({}) },
});
const { t } = useI18n({ useScope: 'global' });

/* The chain from the planet down to the person's own place. */
const chain = computed(() => [...(props.places?.chain ?? [])].sort((a, b) => (a.adm_level ?? 0) - (b.adm_level ?? 0)));
/* Each office with the registry pages its holders work on. */
const officeCards = computed(() => props.offices.map((id) => ({
    id,
    /* The office name in plain words from the catalogue (c_references.role.*); an unknown id reads as a civic role, never the code. */
    label: referenceLabel(id, { translate: (key, fallback) => t(key, fallback) }),
    pages: PAGES.filter((p) => p.href && !p.href.startsWith('tour:') && Array.isArray(p.roles) && p.roles.includes(id)).slice(0, 6),
    work: Array.isArray(props.work?.[id]) ? props.work[id] : [],
})));
/* One open work row in plain words: the bill by its title, a vote with no bill title as a floor vote. */
const workText = (row) => (row.title ? t('c_frame.civ_work_vote_bill', { title: row.title }) : t('c_frame.civ_work_vote'));
const fmt = (iso) => (iso ? lf.date(iso, { day: 'numeric', month: 'short', year: 'numeric' }) : '');
</script>

<template>
    <div class="frame-page">
        <SpaceHead space="community" :title="t('c_frame.civ_title')" :intro="t('c_frame.civ_intro')" />

        <FrameCard :title="t('c_frame.civ_places')" more="/jurisdictions" :more-label="t('c_frame.open')">
            <ol v-if="chain.length" class="frame-places">
                <li v-for="(j, i) in chain" :key="j.id">
                    <Icon v-if="i > 0" name="chevron-right" size="sm" />
                    <Link :href="'/jurisdictions/' + j.slug" class="frame-place" :aria-current="places.current && j.id === places.current.id ? 'true' : undefined">
                        <span>{{ j.name }}</span>
                    </Link>
                </li>
            </ol>
            <EmptyState v-else icon="map-pin" :title="t('c_frame.civ_no_home')" :body="t('c_frame.civ_no_home_body')">
                <Link :href="SET_HOME_HREF" class="btn btn--primary btn--sm">{{ t('c_frame.civ_set_home') }}</Link>
            </EmptyState>
        </FrameCard>

        <p><Link :href="pageHref('home')" class="btn btn--primary">{{ t('c_frame.pg_civ_today') }}</Link></p>

        <FlowOffers space="community" heading-id="community-offers-h" />

        <section>
            <h2 class="frame-card-head">{{ t('c_frame.civ_offices') }}</h2>
            <div v-if="officeCards.length" class="frame-grid">
                <FrameCard v-for="o in officeCards" :key="o.id" :title="o.label">
                    <ul v-if="o.work.length" class="frame-list" :aria-label="t('c_frame.civ_work')">
                        <li v-for="row in o.work" :key="row.vote_id">
                            <Link :href="row.href" class="frame-row">
                                <span class="frame-row-main">
                                    <span class="frame-row-t">{{ workText(row) }}</span>
                                    <span class="frame-row-s">{{ row.place ? t('c_frame.civ_work_cast_in', { place: row.place }) : t('c_frame.civ_work_cast') }}</span>
                                </span>
                                <Icon name="chevron-right" size="sm" />
                            </Link>
                        </li>
                    </ul>
                    <ul v-if="o.pages.length" class="frame-list">
                        <li v-for="p in o.pages" :key="p.id">
                            <Link :href="p.href" class="frame-row"><span class="frame-row-t">{{ t(p.labelKey, p.label) }}</span><Icon name="chevron-right" size="sm" /></Link>
                        </li>
                    </ul>
                </FrameCard>
            </div>
            <EmptyState v-else icon="landmark" :title="t('c_frame.civ_no_office')" :body="t('c_frame.civ_no_office_body')">
                <Link href="/elections" class="btn btn--ghost btn--sm">{{ t('c_frame.pg_civ_elections') }}</Link>
            </EmptyState>
        </section>

        <FrameCard :title="t('c_frame.civ_elections')" more="/elections" :more-label="t('c_frame.open')">
            <ul v-if="elections.length" class="frame-list">
                <li v-for="e in elections" :key="e.id">
                    <Link :href="'/elections/' + e.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ e.place }} · {{ t('c_frame.civ_kind_' + e.kind) }}</span>
                            <span class="frame-row-s">{{ t('c_frame.civ_status_' + e.status) }}<template v-if="e.closes_at"> · {{ t('c_frame.civ_closes', { date: fmt(e.closes_at) }) }}</template></span>
                        </span>
                        <Icon name="chevron-right" size="sm" />
                    </Link>
                </li>
            </ul>
            <EmptyState v-else icon="vote" :title="t('c_frame.civ_no_elections')" :body="t('c_frame.civ_no_elections_body')" />
            <FlowLaunchCards surface="community.home" />
        </FrameCard>

        <FrameCard :title="t('c_flow_launch.title')" mark="graduation-cap" space="community" more="/learn/flows" :more-label="t('c_flow_launch.home_open')">
            <p>{{ t('c_flow_launch.home_body') }}</p>
        </FrameCard>

        <SpacePages space="community" />
    </div>
</template>
