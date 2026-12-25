<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Jurisdictions/Home — a PLACE's own page (operator 2026-09-10: the front
 * door, not the map). /jurisdictions/{slug} lands here; the full-bleed map
 * viewer lives at /jurisdictions/{slug}/map.
 *
 * In the one frame (lane R4): the frame's header carries the place chain
 * (planet to neighbourhood, jurisdictionContext), so this page draws no
 * breadcrumb and no second rail. The place's tools
 * (App\Support\JurisdictionContext::tools, one server list) are rows in three
 * cards: its government, take part, and this place. A tool whose institution
 * does not exist yet is a row that says so in words, never hidden. Every query
 * behind this page is bounded (children preview LIMIT 12).
 */
import { computed } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import ThisItemInFront from '@/Components/Assistant/ThisItemInFront.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { civicWords } from '@/Components/Community/civicWords.js';
import AdmChip from '@/Components/Ui/AdmChip.vue';
import Icon from '@/Components/Ui/Icon.vue';
// Lane atlas-boot (W-0721): the notice of a place whose boot moved to the front.
import BootFrontNotice from '@/Components/Map/BootFrontNotice.vue';
// Lane authority-handover (W-0690): which node holds write authority over the place.
import PlaceHolderNote from '@/Components/Federation/PlaceHolderNote.vue';
// W-0828: the made-up government of a place with no legislature, while the display demo is active.
import DemoDisplayBands from '@/Components/Demo/DemoDisplayBands.vue';
// W-1094: the map population, the people on the mesh, the simulation mark and the founding notices.
import PlacePeopleCard from '@/Components/Community/PlacePeopleCard.vue';
import { listText } from '@/lib/listText.js';
import { percentText } from '@/lib/numberText.js';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n({ useScope: 'global' });
const words = civicWords(t);

const props = defineProps({
    surface: { type: Object, required: true },
    jurisdiction: { type: Object, required: true },
    ancestors: { type: Array, default: () => [] },
    childCount: { type: Number, default: 0 },
    hasChildren: { type: Boolean, default: false },
    legislature_id: { type: String, default: null },
    executive_id: { type: String, default: null },
    judiciary_id: { type: String, default: null },
    has_district_map: { type: Boolean, default: false },
    chamber_seated: { type: Boolean, default: false },
    current_election: { type: Object, default: null },
    activation: { type: Object, default: null },
    reach: { type: Object, default: null },
    meta: { type: Object, default: null },
    seats: { type: Number, default: null },
    children_preview: { type: Array, default: () => [] },
    tools: { type: Array, default: () => [] },
    map_href: { type: String, required: true },
    boot: { type: Object, default: null },
    holder: { type: Object, default: null }, // lane authority-handover (W-0690)
    open_seats: { type: Object, default: null }, // W-1013: {title, intro, rows: [{key, body, seats, how, href}]}, words from the server
    place_people: { type: Object, default: null }, // W-1094: the two numbers of people, the simulation mark, the founding notices; words from the server
    demo: { type: Object, default: null }, // W-0828: null unless the display demo is active and the place has no legislature
});

const j = computed(() => props.jurisdiction);
const parent = computed(() => (props.ancestors.length ? props.ancestors[props.ancestors.length - 1] : null));
const kind = computed(() => (j.value.adm_label || (j.value.adm_level === 0 ? 'planet' : 'place')).toLowerCase());
const people = computed(() => {
    const n = Number(j.value.population ?? 0);
    return n > 0 ? localeFmt.number(n) : null;
});
const fmt = (n) => localeFmt.number(Number(n ?? 0));

// JurisdictionActivation::STATE_ORDER, in plain words, with a shape.
const activation = computed(() => {
    const s = props.activation?.state;
    if (!s) return null;
    const label = {
        boundary_loaded: t('c_gap_elections_jurisdictions.home.act_boundary_loaded', 'Mapped, not yet awake'),
        critical_population: t('c_gap_elections_jurisdictions.home.act_critical_population', 'Enough people to start'),
        bootstrapping: t('c_gap_elections_jurisdictions.home.act_bootstrapping', 'Setting up its government'),
        self_governing: t('c_gap_elections_jurisdictions.home.act_self_governing', 'Self-governing'),
    }[s];
    if (!label) return null;
    return { label, tone: s === 'self_governing' ? 'ok' : 'info', icon: s === 'self_governing' ? 'check-circle' : 'clock' };
});

// Reach: verified residents over the measured population (legitimacy_snapshots).
const reachPct = computed(() => {
    const m = props.reach?.ratio_micro;
    return typeof m === 'number' ? percentText(m / 10000, m >= 100000 ? 0 : 1) : null;
});

/* The tools, grouped by their key (the group names arrive translated, so the key decides). */
const GROUPS = {
    government: ['chamber', 'districts', 'panels', 'executive', 'courts', 'election', 'powers', 'articles', 'public_finance', 'terms'],
    part: ['roles', 'square', 'petitions', 'rooms', 'organizations'],
    place: ['map', 'places', 'milestones'],
};
const labelKey = { map: 'boundary_map', places: 'places_inside', world: 'browse_world', districts: 'legislative_maps', roles: 'explore_roles' };
const toolLabel = (tool) => (tool.key === 'terms' ? t('c_term_sync.title') : labelKey[tool.key] ? t(`places.${labelKey[tool.key]}`) : tool.label);
function toolsOf(group) {
    const order = GROUPS[group];
    return props.tools
        .filter((tool) => order.includes(tool.key))
        .sort((a, b) => order.indexOf(a.key) - order.indexOf(b.key));
}
const govTools = computed(() => toolsOf('government'));
const partTools = computed(() => toolsOf('part'));
const placeTools = computed(() => toolsOf('place'));

/* The election row says the stage in plain words. */
const electionLive = computed(() => {
    const s = props.current_election?.status;
    return !!s && !['final', 'cancelled'].includes(s);
});
const electionStage = computed(() => {
    const s = props.current_election?.status;
    return s ? words.electionStatus(s) : '';
});
</script>

<template>
    <CivicPage :surface="surface" :title="j.name">
        <template #intro>
            <template v-if="parent">{{ t('c_gap_elections_jurisdictions.home.intro_child', '{name} is a {kind} in {parent}.', { named: { name: j.name, kind, parent: parent.name } }) }}</template>
            <template v-else>{{ t('c_gap_elections_jurisdictions.home.intro_root', '{name} is the whole world of this instance.', { named: { name: j.name } }) }}</template>
            <template v-if="people"> {{ t('c_gap_elections_jurisdictions.home.people_live', 'About {people} person live here. | About {people} people live here.', { named: { people } }) }}</template>
        </template>
        <template #actions>
            <Link :href="map_href" class="btn btn--primary"><Icon name="map-pin" size="sm" />{{ t('c_gap_elections_jurisdictions.home.open_map', 'Open the map') }}</Link>
            <Link :href="`/explore?jurisdiction=${encodeURIComponent(j.slug)}`" class="btn btn--secondary"><Icon name="users" size="sm" />{{ t('places.explore_roles') }}</Link>
            <Link :href="$page.props.auth?.user ? `/workspace/jarvis?owner_kind=community&owner_id=${j.id}` : `/jurisdictions/${encodeURIComponent(j.slug)}/assistants`" class="btn btn--secondary"><Icon name="sparkles" size="sm" />{{ t('c_assistants.title') }}</Link>
        </template>

        <BootFrontNotice v-if="boot && ['waiting', 'starting', 'review'].includes(boot.state)" :boot="boot" :place-id="String(j.id)" />
        <PlaceHolderNote v-if="holder" :holder="holder" :slug="String(j.slug)" />

        <!-- at a glance -->
        <FrameCard :title="t('c_gap_elections_jurisdictions.home.at_a_glance', 'At a glance')">
            <dl class="civ-stats">
                <div><dt>{{ t('c_gap_elections_jurisdictions.home.stat_people', 'people') }}</dt><dd>{{ people ?? noneWord() }}</dd></div>
                <div><dt>{{ t('c_gap_elections_jurisdictions.home.stat_places_inside', 'places inside') }}</dt><dd>{{ hasChildren ? fmt(childCount) : '0' }}</dd></div>
                <div><dt>{{ seats !== null ? t('c_gap_elections_jurisdictions.home.stat_seats', 'seats in its legislature') : t('c_gap_elections_jurisdictions.home.stat_no_legislature', 'no legislature yet') }}</dt><dd>{{ seats !== null ? fmt(seats) : noneWord() }}</dd></div>
                <div><dt>{{ reachPct ? t('c_gap_elections_jurisdictions.home.stat_confirmed', 'of people confirmed here') : t('c_gap_elections_jurisdictions.home.stat_reach_unmeasured', 'reach not measured yet') }}</dt><dd>{{ reachPct ?? noneWord() }}</dd></div>
            </dl>
            <p v-if="activation" class="frame-card-foot"><CivicChip :tone="activation.tone" :icon="activation.icon">{{ activation.label }}</CivicChip></p>
        </FrameCard>

        <!-- W-1094: both numbers of people; the maps of a place with no active government are a simulation -->
        <PlacePeopleCard v-if="place_people" :people="place_people" />

        <!-- W-1013: every open seat of the place, with the way to stand for it -->
        <FrameCard v-if="open_seats" :title="open_seats.title" data-test="open-seats">
            <p class="frame-card-foot">{{ open_seats.intro }}</p>
            <ul class="frame-list">
                <li v-for="row in open_seats.rows" :key="row.key">
                    <component :is="row.href ? Link : 'div'" :href="row.href || undefined" class="frame-row">
                        <span class="civ-row-mark" aria-hidden="true"><Icon name="users" size="sm" /></span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ row.body }}</span>
                            <span class="frame-row-s">{{ row.how }}</span>
                        </span>
                        <CivicChip tone="warn" icon="vote">{{ fmt(row.seats) }}</CivicChip>
                        <Icon v-if="row.href" name="chevron-right" size="sm" class="civ-row-chev" />
                    </component>
                </li>
            </ul>
        </FrameCard>

        <!-- W-0828: made-up data. Each band says so in its heading. -->
        <DemoDisplayBands v-if="demo" :demo="demo" />

        <div class="frame-grid">
            <!-- its government: every institution, present or not yet -->
            <FrameCard :title="t('c_gap_elections_jurisdictions.home.gov_title', 'Its government')">
                <ul class="frame-list">
                    <li v-for="tool in govTools" :key="tool.key">
                        <Link v-if="tool.state !== 'muted' && tool.href" :href="tool.href" class="frame-row">
                            <span class="civ-row-mark" aria-hidden="true"><Icon :name="tool.icon || 'landmark'" size="sm" /></span>
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ toolLabel(tool) }}</span>
                                <span v-if="tool.key === 'election' && current_election" class="frame-row-s">{{ electionStage }}</span>
                                <span v-else-if="tool.hint" class="frame-row-s">{{ tool.hint }}</span>
                            </span>
                            <CivicChip v-if="tool.key === 'election' && electionLive" tone="warn" icon="vote">{{ t('c_civic_frame.place_election_open') }}</CivicChip>
                            <CivicChip v-if="place_people?.simulation && ['districts', 'panels'].includes(tool.key)" tone="info" icon="map" data-test="map-simulation-mark">{{ place_people.simulation.mark }}</CivicChip>
                            <Icon name="chevron-right" size="sm" class="civ-row-chev" />
                        </Link>
                        <div v-else class="frame-row civ-row-off">
                            <span class="civ-row-mark" aria-hidden="true"><Icon :name="tool.icon || 'landmark'" size="sm" /></span>
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ toolLabel(tool) }}</span>
                                <span v-if="tool.hint" class="frame-row-s">{{ tool.hint }}</span>
                            </span>
                            <CivicChip tone="muted">{{ t('c_civic_frame.not_yet') }}</CivicChip>
                        </div>
                    </li>
                </ul>
            </FrameCard>

            <!-- take part -->
            <FrameCard :title="t('c_gap_elections_jurisdictions.home.take_part', 'Take part')">
                <ul class="frame-list">
                    <li v-for="tool in partTools" :key="tool.key">
                        <Link :href="tool.href" class="frame-row">
                            <span class="civ-row-mark" aria-hidden="true"><Icon :name="tool.icon || 'users'" size="sm" /></span>
                            <span class="frame-row-main"><span class="frame-row-t">{{ toolLabel(tool) }}</span></span>
                            <Icon name="chevron-right" size="sm" class="civ-row-chev" />
                        </Link>
                    </li>
                </ul>
            </FrameCard>

            <!-- places inside (bounded) -->
            <FrameCard :title="children_preview.length && childCount > children_preview.length ? t('c_gap_elections_jurisdictions.home.largest_inside', 'The largest places inside') : t('c_gap_elections_jurisdictions.home.places_inside_title', 'The places inside')"
                       :more="hasChildren ? `/jurisdictions?parent=${encodeURIComponent(j.slug)}` : ''" :more-label="t('places.browse_all_inside', { count: fmt(childCount) })">
                <ul v-if="children_preview.length" class="frame-list">
                    <li v-for="c in children_preview" :key="c.id">
                        <Link :href="`/jurisdictions/${c.slug}`" class="frame-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t"><AdmChip :level="c.adm_level" :label="c.name" /></span>
                                <span class="frame-row-s">{{ c.population > 0 ? t('c_gap_elections_jurisdictions.home.people_count', '{n} person | {n} people', { named: { n: fmt(c.population) } }) : t('c_gap_elections_jurisdictions.home.population_unmeasured', 'population not measured') }}</span>
                            </span>
                            <Icon name="chevron-right" size="sm" class="civ-row-chev" />
                        </Link>
                    </li>
                </ul>
                <EmptyState v-else icon="map-pin" :title="t('c_civic_frame.place_no_children')"
                            :body="parent ? t('c_civic_frame.place_no_children_body', { parent: parent.name }) : ''" />
            </FrameCard>

            <!-- this place: its map and its record -->
            <FrameCard :title="t('c_civic_frame.place_this_place')">
                <ul class="frame-list">
                    <li v-for="tool in placeTools" :key="tool.key">
                        <Link :href="tool.href" class="frame-row">
                            <span class="civ-row-mark" aria-hidden="true"><Icon :name="tool.icon || 'map-pin'" size="sm" /></span>
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ toolLabel(tool) }}</span>
                                <span v-if="tool.hint" class="frame-row-s">{{ tool.hint }}</span>
                            </span>
                            <Icon name="chevron-right" size="sm" class="civ-row-chev" />
                        </Link>
                    </li>
                    <li>
                        <Link href="/jurisdictions" class="frame-row">
                            <span class="civ-row-mark" aria-hidden="true"><Icon name="globe" size="sm" /></span>
                            <span class="frame-row-main"><span class="frame-row-t">{{ t('places.browse_world') }}</span></span>
                            <Icon name="chevron-right" size="sm" class="civ-row-chev" />
                        </Link>
                    </li>
                </ul>
            </FrameCard>

            <!-- region and dataset -->
            <FrameCard v-if="meta || j.source || (j.official_languages && j.official_languages.length)" class="civ-tv-skip" :title="t('c_gap_elections_jurisdictions.home.region_dataset', 'Region and dataset')">
                <dl class="civ-facts">
                    <template v-if="meta?.boundary_canonical && meta.boundary_canonical !== j.name"><dt>{{ t('c_gap_elections_jurisdictions.home.fact_boundary_name', 'Boundary name') }}</dt><dd>{{ meta.boundary_canonical }}</dd></template>
                    <template v-if="meta?.continent"><dt>{{ t('c_gap_elections_jurisdictions.home.fact_continent', 'Continent') }}</dt><dd>{{ meta.continent }}</dd></template>
                    <template v-if="meta?.unsdg_region"><dt>{{ t('c_gap_elections_jurisdictions.home.fact_un_region', 'UN region') }}</dt><dd>{{ meta.unsdg_region }}<template v-if="meta.unsdg_subregion"> · {{ meta.unsdg_subregion }}</template></dd></template>
                    <template v-if="meta?.world_bank_income_group"><dt>{{ t('c_gap_elections_jurisdictions.home.fact_income_group', 'Income group') }}</dt><dd>{{ meta.world_bank_income_group }}</dd></template>
                    <template v-if="j.adm_level > 0 && j.official_languages && j.official_languages.length"><dt>{{ t('c_gap_elections_jurisdictions.home.fact_languages', 'Languages') }}</dt><dd>{{ listText(j.official_languages) }}</dd></template>
                    <template v-if="j.iso_code"><dt>{{ t('c_gap_elections_jurisdictions.home.fact_code', 'Code') }}</dt><dd>{{ j.iso_code }}</dd></template>
                    <template v-if="j.source"><dt>{{ t('c_gap_elections_jurisdictions.home.fact_boundary_source', 'Boundary source') }}</dt><dd>{{ String(j.source).replace(/_/g, ' ') }}<template v-if="meta?.year_represented"> · {{ meta.year_represented }}</template></dd></template>
                    <template v-if="j.population_year"><dt>{{ t('c_gap_elections_jurisdictions.home.fact_population_figures', 'Population figures') }}</dt><dd>{{ j.population_year }}</dd></template>
                </dl>
            </FrameCard>
        </div>

        <!-- W-0598: the item in front, so the assistant knows what "this" means on this page. It shows nothing. -->
        <ThisItemInFront item-kind="place" :item-id="j.id" :item-title="j.name" />
    </CivicPage>
</template>
