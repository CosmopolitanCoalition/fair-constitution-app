<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Elections/ElectionDetail — one election (GET /elections/{id}), and the
 * /elections resolver's empty state when no election is open for the place.
 *
 * In the one frame (lane R4): the page head names the election and gives the
 * one next step for this stage (open ballot, rank, results). Then the stages as
 * one step line (candidates, open round, ranked round, count, seated), the
 * schedule as rows with a word and a shape per state, the races as rows that
 * open their ballot, the boundary map, the amendable rules, and the board's
 * certify and recount controls (shown only to the board; the server gates them).
 * `blockers[]` non-empty shows the district-map notice (Art. II §8).
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { attachMapRemote, mapRemoteWords } from '@/lib/mapRemote';
import { nameZoomButtons } from '@/lib/mapWords.js';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import ThisItemInFront from '@/Components/Assistant/ThisItemInFront.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { civicWords, ELECTION_STAGE_OF } from '@/Components/Community/civicWords.js';
import Icon from '@/Components/Ui/Icon.vue';
import AmendableSetting from '@/Components/Ui/AmendableSetting.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { electionKindLabel } from '@/lib/electionKind.js';
import { addProtomapsBasemap } from '@/lib/protomapsBasemap.js';

const titleCase = (t) => (t ? t.charAt(0).toUpperCase() + t.slice(1) : t);

/* Phase-1 pilot (MASTER_PLAN): this page rides the v3 player chrome —
   floating header, tour-as-a-mode, bottom command bar (Menu + Learn). */
defineOptions({ layout: AppShellV2 });
const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    election: { type: Object, default: null },
    machine: { type: Array, default: () => [] },
    currentState: { type: String, default: null },
    stats: { type: Object, default: null },
    myRace: { type: Object, default: null },
    races: { type: Array, default: () => [] },
    blockers: { type: Array, default: () => [] },
    others: { type: Array, default: () => [] },
    can: { type: Object, default: () => ({ certify: false, recount: false }) },
    certification: { type: Object, default: null },
    /** Empty-state payload from the /elections resolver (election === null). */
    empty: { type: Object, default: null },
});

const page = usePage();
const flash = computed(() => page.props.flash?.status ?? null);
const errors = computed(() => page.props.errors ?? {});
/* An emergency is in effect somewhere in the viewer's footprint. The shell
   already surfaces WHICH powers; this page adds the election-specific
   reassurance that an emergency cannot suspend the vote (Art. II §7). */
const emergenciesActive = computed(() => (page.props.app?.activeEmergencies?.length ?? 0) > 0);

const blocked = computed(() => props.blockers.length > 0);
const phase = computed(() => props.election?.phase ?? null);
const scheduled = computed(() => props.election?.status === 'scheduled');

const fmt = (iso) => (iso ? localeFmt.dateTime(new Date(iso)) : noneWord());
const fmtDate = (iso) => (iso ? localeFmt.date(new Date(iso)) : noneWord());

/* ─────────────────────────────────────── the stages, in plain words
   The engine's eight states (ElectionController::machine) read as the five
   stages the design draws: candidates, open round, ranked round, count, seated. */
const words = civicWords(t);
const stageSteps = computed(() => words.electionStages());
const status = computed(() => props.election?.status ?? null);
const cancelled = computed(() => status.value === 'cancelled');
const stageNow = computed(() => ELECTION_STAGE_OF[status.value] ?? null);
const statusWords = (s) => (s ? words.electionStatus(s) : '');
const phaseWords = (p) => (p ? words.phase(p) : '');

/* The schedule: one row per published time, with a word and a shape for its state. */
const scheduleRows = computed(() => (props.election?.schedule ?? []).map((row) => ({
    ...row,
    when: fmt(row.at),
    tone: row.status === 'done' ? 'ok' : row.status === 'current' ? 'info' : 'muted',
    icon: row.status === 'done' ? 'check-circle' : row.status === 'current' ? 'clock' : 'circle',
    word: words.step(row.status === 'done' ? 'done' : row.status === 'current' ? 'now' : 'later'),
})));

/* ──────────────────────────────────── certify / recount (R-08 only) */

const certifyForm = useForm({});
function submitCertify() {
    certifyForm.post(`/elections/${props.election.id}/certify`, { preserveScroll: true });
}

const recountForm = useForm({ cause: '' });
const recountConfirming = ref(false);
function submitRecount() {
    recountForm.post(`/elections/${props.election.id}/recount`, {
        preserveScroll: true,
        onSuccess: () => {
            recountConfirming.value = false;
            recountForm.reset();
        },
    });
}

/* ─────────────────────────────── jurisdiction boundary map (Leaflet) */

const mapEl = ref(null);
const basemapUnavailable = ref(false);
const boundaryUnavailable = ref(false);
let map = null;
let mapDisposed = false;
const boundaryRequest = new AbortController();

function lineColour() {
    const v = typeof document !== 'undefined' ? getComputedStyle(document.documentElement).getPropertyValue('--status-info').trim() : '';
    return v || 'currentColor';
}

async function mountMap() {
    if (!props.election?.jurisdiction?.id || !mapEl.value || map) return;

    const L = (await import('leaflet')).default;
    await import('leaflet/dist/leaflet.css');
    if (mapDisposed || !mapEl.value) return;

    map = L.map(mapEl.value, { zoomControl: true, attributionControl: true, worldCopyJump: true });
    // TV remote: OK enters the map, the arrows move it, Back leaves it (lane E1).
    attachMapRemote(map, mapRemoteWords(t));
    nameZoomButtons(map, t);
    map.attributionControl.setPrefix(
        '<a href="https://leafletjs.com" target="_blank" rel="noopener">Leaflet</a>',
    );
    map.attributionControl.addAttribution(
        `${t('c_institutions.election_detail.attr_boundaries', 'Boundaries')} &copy; <a href="https://www.geoboundaries.org/" target="_blank" rel="noopener">geoBoundaries</a>`,
    );
    map.setView([20, 0], 2);
    const target = map;

    // Use the app's cartography, source fallback and attribution. Protomaps
    // needs paintRules + labelRules; a URL and flavor alone paint no geography.
    // Start this independently so a missing tile archive cannot hide the outline.
    addProtomapsBasemap(target).then((available) => {
        if (!mapDisposed && map === target) basemapUnavailable.value = !available;
    });

    try {
        const res = await fetch(
            `/api/jurisdictions/${props.election.jurisdiction.id}/self.geojson?zoom=8`,
            { credentials: 'same-origin', signal: boundaryRequest.signal },
        );
        if (!res.ok) throw new Error('Boundary unavailable');
        const geojson = await res.json();
        if (mapDisposed || map !== target) return;
        if (!geojson?.features?.length) throw new Error('Boundary unavailable');
        const layer = L.geoJSON(geojson, {
            // The outline takes the theme's info colour, so it follows theme and contrast.
            style: { color: lineColour(), weight: 2, fillColor: lineColour(), fillOpacity: 0.18 },
        }).addTo(target);
        if (!layer.getBounds().isValid()) throw new Error('Boundary unavailable');
        target.fitBounds(layer.getBounds(), { padding: [16, 16] });
    } catch {
        if (!mapDisposed) boundaryUnavailable.value = true;
    }
}

onMounted(() => nextTick(mountMap));
onBeforeUnmount(() => {
    mapDisposed = true;
    boundaryRequest.abort();
    if (map) map.remove();
    map = null;
});

const hasDistricts = computed(() => props.races.some((race) => !race.at_large));
</script>

<template>
    <CivicPage
        :surface="surface"
        :title="election ? t('c_institutions.election_detail.page_title', '{kind}: {name}', { named: { kind: titleCase(election.kind_label ?? electionKindLabel(election.kind)), name: election.jurisdiction.name } }) : t('c_institutions.election_detail.page_title_fallback', 'Elections')"
    >
        <template #intro>
            <template v-if="election">
                {{ election.jurisdiction.adm_label
                    ? t('c_institutions.election_detail.intro_place_adm', { kind: election.kind_label ?? electionKindLabel(election.kind), name: election.jurisdiction.name, adm: election.jurisdiction.adm_label.toLowerCase() })
                    : t('c_institutions.election_detail.intro_place', { kind: election.kind_label ?? electionKindLabel(election.kind), name: election.jurisdiction.name }) }}
                <template v-if="!cancelled"> {{ t('c_civic_frame.el_now', { stage: statusWords(status) }) }}</template>
            </template>
            <template v-else>{{ t('c_institutions.election_detail.empty_choose', 'Choose a place to explore its elections.') }}</template>
        </template>
        <template v-if="election && !cancelled" #actions>
            <template v-if="phase === 'approval' && !scheduled">
                <Link :href="`/elections/${election.id}/open-ballot`" class="btn btn--primary"><Icon name="vote" size="sm" />{{ t('c_institutions.election_detail.cta_open_ballot', 'Open ballot: approve candidates') }}</Link>
                <Link :href="`/elections/${election.id}/candidacy`" class="btn btn--secondary"><Icon name="user" size="sm" />{{ t('c_institutions.election_detail.cta_stand', 'Stand for office') }}</Link>
            </template>
            <Link v-else-if="phase === 'ranked'" :href="`/elections/${election.id}/ranked-ballot`" class="btn btn--primary"><Icon name="check" size="sm" />{{ t('c_institutions.election_detail.cta_rank', 'Rank your ballot') }}</Link>
            <Link v-else-if="phase === 'certifying'" :href="`/elections/${election.id}/results`" class="btn btn--primary"><Icon name="bar-chart" size="sm" />{{ t('c_civic_frame.el_results') }}</Link>
        </template>
        <template #about>
            <p>
                {{ t('c_institutions.election_detail.about_body', 'Approval voting identifies the finalists for each race. Voters then rank those finalists, and the election board counts and certifies the result. The published schedule below shows the current stage.') }}
            </p>
        </template>

        <Banner v-if="flash" tone="info">{{ flash }}</Banner>
        <Banner v-if="errors.constitution" tone="warning" :title="t('c_civic_frame.refused_title')">
            {{ errors.constitution }} {{ t('c_civic_frame.refused_recorded') }}
        </Banner>
        <!-- Art. II §7 — an emergency cannot suspend an election. -->
        <Banner v-if="emergenciesActive" tone="info" role="status" :title="t('c_institutions.election_detail.emergency_title', 'This election proceeds. An emergency cannot suspend it.')">
            {{ t('c_institutions.election_detail.emergency_body', 'Emergency powers are limited and can never suspend an election, a vote, or a candidacy. Whatever emergency is in effect, this election runs on its clock, untouched.') }}
        </Banner>

        <!-- ───────────────────────────────────── empty mode (resolver) -->
        <template v-if="!election">
            <EmptyState icon="vote"
                        :title="empty?.place ? t('c_institutions.election_detail.empty_none_title', 'No open election') : t('c_institutions.election_detail.empty_explore_title', 'Explore elections')"
                        :body="[empty?.place ? t('c_institutions.election_detail.empty_none_for', { name: empty.place.name }) : t('c_institutions.election_detail.empty_choose', 'Choose a place to explore its elections.'), empty?.interval ? t('c_institutions.election_detail.empty_interval', { months: empty.interval }) : '', empty?.clk01DueAt ? t('c_civic_frame.el_next_due', { at: fmt(empty.clk01DueAt) }) : ''].filter(Boolean).join(' ')">
                <Link href="/jurisdictions" class="btn btn--primary btn--sm">{{ t('c_institutions.election_detail.choose_place', 'Choose a place') }}</Link>
            </EmptyState>

            <FrameCard v-if="others.length" :title="t('c_institutions.election_detail.records_title', 'Election records for this place')">
                <ul class="frame-list">
                    <li v-for="other in others" :key="other.election_id">
                        <Link :href="`/elections/${other.election_id}`" class="frame-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ other.jurisdiction_name }}</span>
                                <span class="frame-row-s">{{ t('c_institutions.election_detail.other_meta', { kind: electionKindLabel(other.kind), seats: other.seats, count: other.seats, finalists: other.finalist_count, phase: phaseWords(other.phase) }) }}</span>
                            </span>
                            <Icon name="chevron-right" size="sm" class="civ-row-chev" />
                        </Link>
                    </li>
                </ul>
            </FrameCard>
        </template>

        <!-- ─────────────────────────────────────────────── full mode -->
        <template v-else>
            <!-- Art. II §8 subdivision blocker -->
            <Banner v-if="blocked" tone="warning" :title="t('c_institutions.election_detail.blocker_title', 'District boundaries must be completed before voting opens.')">
                {{ t('c_institutions.election_detail.blocker_body', "A district map meeting this jurisdiction's configured seat limits must be activated before this election can open its approval phase.") }}
                <span v-for="blocker in blockers" :key="blocker.detail" class="civ-note" style="display: block">{{ blocker.detail }}</span>
                <Link v-if="election.legislature_id" :href="`/legislatures/${election.legislature_id}`">{{ t('c_civic_frame.el_open_maps') }}</Link>
            </Banner>

            <!-- where it stands -->
            <FrameCard :title="t('c_civic_frame.el_where')">
                <p v-if="cancelled" class="frame-card-foot"><CivicChip tone="bad" icon="x-circle">{{ t('c_civic_frame.el_cancelled') }}</CivicChip></p>
                <CivicSteps v-else :steps="stageSteps" :current="stageNow" :finished="status === 'final'" :label="t('c_civic_frame.el_steps_label')" />
                <p v-if="status === 'audit_rerun'" class="frame-card-foot"><CivicChip tone="warn" icon="refresh-cw">{{ statusWords('audit_rerun') }}</CivicChip></p>
                <p v-if="scheduled" class="civ-note frame-card-foot">{{ t('c_institutions.election_detail.not_open_yet', 'The approval phase has not opened yet. Participation unlocks the moment it does.') }}</p>
                <dl v-if="stats" class="civ-stats frame-card-foot">
                    <div><dt>{{ stats.races > 1 ? t('c_institutions.election_detail.seats_across_n', { n: stats.races }, stats.races) : t('c_institutions.election_detail.seats_one', 'seats') }}</dt><dd>{{ stats.seats }}</dd></div>
                    <div><dt>{{ stats.races > 1 ? t('c_institutions.election_detail.finalist_across', 'finalist places across all districts') : t('c_institutions.election_detail.finalist_one', 'finalist places') }}</dt><dd>{{ stats.finalistPlaces }}</dd></div>
                    <div><dt>{{ t('c_institutions.election_detail.candidates_so_far', 'candidates so far') }}</dt><dd>{{ stats.validatedCandidates }}</dd></div>
                </dl>
            </FrameCard>

            <div class="frame-grid">
                <!-- your race -->
                <FrameCard v-if="myRace" :title="t('c_civic_frame.el_your_race')">
                    <p class="frame-row-t">{{ myRace.label }}</p>
                    <dl class="civ-stats frame-card-foot">
                        <div><dt>{{ t('c_institutions.election_detail.seats_in_district', 'seats in your district') }}</dt><dd>{{ myRace.seats }}</dd></div>
                        <div><dt>{{ t('c_institutions.election_detail.finalist_in_district', 'finalist places in your district') }}</dt><dd>{{ myRace.finalist_count }}</dd></div>
                    </dl>
                </FrameCard>

                <!-- schedule -->
                <FrameCard :title="t('c_institutions.election_detail.schedule_title', 'Schedule')">
                    <ul class="frame-list">
                        <li v-for="row in scheduleRows" :key="row.stage" class="frame-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ row.stage }}</span>
                                <span class="frame-row-s">{{ row.when }}</span>
                            </span>
                            <CivicChip :tone="row.tone" :icon="row.icon">{{ row.word }}</CivicChip>
                        </li>
                    </ul>
                    <p class="civ-note frame-card-foot">{{ t('c_civic_frame.el_times_local') }}</p>
                </FrameCard>
            </div>

            <!-- races -->
            <FrameCard :title="t('c_civic_frame.el_races')">
                <p class="civ-note">
                    {{ t('c_institutions.election_detail.races_gloss_before', 'Each race publishes how many candidates can advance to its ranked ballot') }}
                    <strong>{{ t('c_institutions.election_detail.races_gloss_strong', 'before') }}</strong> {{ t('c_institutions.election_detail.races_gloss_after', 'approval voting closes.') }}
                </p>
                <ul v-if="races.length" class="frame-list">
                    <li v-for="race in races" :key="race.id">
                        <Link :href="`/elections/${election.id}/open-ballot?race=${race.id}`" class="frame-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ race.label }}</span>
                                <span class="frame-row-s">{{ t('c_civic_frame.el_race_row', { seats: race.seats, count: race.seats, finalists: race.finalist_count, candidates: race.candidate_count }) }}</span>
                            </span>
                            <span class="frame-row-end">{{ t('c_institutions.election_detail.open_ballot_link', 'Open ballot') }}<Icon name="chevron-right" size="sm" class="civ-row-chev" /></span>
                        </Link>
                    </li>
                </ul>
                <EmptyState v-else icon="vote" :title="t('c_civic_frame.el_no_races')"
                            :body="blocked ? t('c_civic_frame.el_no_races_map') : t('c_civic_frame.el_no_races_order')" />
            </FrameCard>

            <div class="frame-grid">
                <FrameCard :title="t('c_institutions.election_detail.boundary_title', 'Race boundary')" class="civ-tv-skip">
                    <div ref="mapEl" class="civ-map" role="region" :aria-label="t('c_institutions.election_detail.map_aria', { name: election.jurisdiction.name })"></div>
                    <p v-if="basemapUnavailable" class="civ-note" role="status">
                        {{ $t('c_elections.map.tiles_unavailable', 'Geographic map tiles are unavailable. The boundary outline can still be viewed.') }}
                    </p>
                    <p v-if="boundaryUnavailable" class="civ-note" role="status">
                        {{ $t('c_elections.map.boundary_unavailable', 'The boundary outline is unavailable for this place.') }}
                    </p>
                    <p class="civ-note frame-card-foot">
                        <template v-if="hasDistricts">
                            {{ t('c_civic_frame.el_has_districts') }}
                            <Link v-if="election.legislature_id" :href="`/legislatures/${election.legislature_id}`">{{ t('c_civic_frame.el_open_maps') }}</Link>
                        </template>
                        <template v-else>{{ t('c_institutions.election_detail.at_large_note', 'This election uses a single at-large footprint.') }}</template>
                    </p>
                </FrameCard>

                <!-- how this election is set -->
                <FrameCard :title="t('c_civic_frame.el_rules')" class="civ-tv-skip">
                    <dl class="civ-facts">
                        <dt>{{ t('c_civic_frame.el_order') }}</dt>
                        <dd>{{ election.schedulingOrder ? t('c_civic_frame.el_order_issued', { at: fmt(election.schedulingOrder.issued_at), board: election.schedulingOrder.board_name }) : t('c_civic_frame.el_order_pending') }}</dd>
                    </dl>
                    <p class="frame-card-foot">
                        <AmendableSetting :value="`${election.interval.value} ${election.interval.unit}`" :setting-key="election.interval.settingKey"
                                          :citation="election.interval.citation" :label="t('c_institutions.election_detail.interval_label', 'Election interval')" />
                    </p>
                    <p class="frame-card-foot">
                        <AmendableSetting :value="t('c_civic_frame.el_per_seat', { n: election.finalistMultiplier.value })" :setting-key="election.finalistMultiplier.settingKey"
                                          :label="t('c_institutions.election_detail.finalist_per_seat_label', 'Finalist places per seat')"
                                          :citation="t('c_institutions.election_detail.finalist_per_seat_cite', 'The multiplier sets how many candidates advance to ranked voting.')" />
                    </p>
                </FrameCard>

                <FrameCard :title="t('c_institutions.election_detail.more_title', 'More elections in this place')" more="/jurisdictions" :more-label="t('c_civic_frame.el_other_places')">
                    <ul v-if="others.length" class="frame-list">
                        <li v-for="other in others" :key="other.election_id">
                            <Link :href="`/elections/${other.election_id}`" class="frame-row">
                                <span class="frame-row-main">
                                    <span class="frame-row-t">{{ other.jurisdiction_name }}</span>
                                    <span class="frame-row-s">{{ t('c_institutions.election_detail.other_meta', { kind: electionKindLabel(other.kind), seats: other.seats, count: other.seats, finalists: other.finalist_count, phase: phaseWords(other.phase) }) }}</span>
                                </span>
                                <Icon name="chevron-right" size="sm" class="civ-row-chev" />
                            </Link>
                        </li>
                    </ul>
                    <p v-else class="civ-note">{{ t('c_institutions.election_detail.no_others', 'No other elections are recorded for this place.') }}</p>
                </FrameCard>
            </div>

            <!-- board actions: the election board only (gated on the server; the engine is the boundary) -->
            <FrameCard v-if="phase === 'certifying' && (can.certify || can.recount)" :title="t('c_civic_frame.el_board')">
                <div class="civ-actions">
                    <Btn v-if="can.certify" variant="primary" icon="check" :disabled="certifyForm.processing || certification !== null" @click="submitCertify">
                        {{ certifyForm.processing ? t('c_institutions.election_detail.certifying', 'Certifying…') : t('c_institutions.election_detail.certify_results', 'Certify results') }}
                    </Btn>
                    <Btn v-if="can.recount" variant="secondary" icon="refresh-cw" :disabled="certification === null"
                         :title="certification === null ? t('c_institutions.election_detail.recount_needs_cert', 'Requires certification first') : null"
                         @click="recountConfirming = !recountConfirming">
                        {{ t('c_institutions.election_detail.order_recount', 'Order recount') }}
                    </Btn>
                </div>
                <p v-if="can.recount && certification === null" class="civ-note frame-card-foot">{{ t('c_institutions.election_detail.recount_needs_cert', 'Requires certification first') }}</p>
                <form v-if="recountConfirming" novalidate class="civ-form frame-card-foot" @submit.prevent="submitRecount">
                    <Field :label="t('c_institutions.election_detail.recount_cause_label', 'Cause for the recount order')" :hint="t('c_civic_frame.el_recount_hint')" :error="recountForm.errors.cause" required>
                        <template #control="{ id, invalid, describedBy }">
                            <input :id="id" v-model="recountForm.cause" class="field-input" type="text" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                        </template>
                    </Field>
                    <div class="civ-actions">
                        <Btn type="submit" variant="danger" :disabled="recountForm.processing">
                            {{ recountForm.processing ? t('c_civic_frame.el_recount_filing') : t('c_institutions.election_detail.recount_confirm', 'Confirm recount order') }}
                        </Btn>
                        <Btn variant="ghost" @click="recountConfirming = false">{{ t('c_institutions.election_detail.cancel', 'Cancel') }}</Btn>
                    </div>
                </form>
            </FrameCard>
            <p v-if="certification" class="civ-note">
                <CivicChip tone="ok" icon="check-circle">{{ t('c_institutions.election_detail.certified_by', { at: fmtDate(certification.certified_at), by: certification.by }) }}</CivicChip>
            </p>
        </template>

        <!-- W-0598: the item in front, so the assistant knows what "this" means on this page. It shows nothing. -->
        <ThisItemInFront v-if="election" item-kind="election" :item-id="election.id" :item-title="[election.kind_label, election.jurisdiction?.name].filter(Boolean).join(' · ')" />
    </CivicPage>
</template>
