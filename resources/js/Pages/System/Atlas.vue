<script setup>
import SortedRows from '@/Components/Ui/SortedRows.vue';
import SortTh from '@/Components/Ui/SortTh.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * System/Atlas — the public world-metrics surface (ATLAS_DESIGN.md, lane 4).
 *
 * "A live heartbeat of the whole game." A port of mockups/v3/atlas.html: a
 * living map plus the vital signs of representation, justice, the executive,
 * organizations, the economy, people, and the mesh — with reach & legitimacy,
 * aggregated to the planet, at the centre.
 *
 * ── The one hard rail: CI-1, A GAUGE NEVER A LEVER ──────────────────────────
 * Everything here is display-only. Nothing on this page changes a vote, a seat
 * or a right, and nothing on it is ever consulted on a rights path. Three
 * consequences live in this file:
 *
 *  1. `dash()` renders null as an em-dash, NEVER as 0. A figure the rollup
 *     withheld (k-anonymity floor 5, complementary suppression) is a GAP, not
 *     a zero — reading it as zero would leak the very count that was
 *     suppressed, and would let an observer difference two nights to defeat
 *     k-anonymity. Every number on this page goes through it.
 *  2. Nothing is computed live. The controller hands us one nightly rollup
 *     row; there is no branch anywhere on this page that counts the world.
 *  3. No governance action. The layer toggles are a display filter and the
 *     place picker is a GET; the single mutating control is the personal
 *     map opt-in, which is a privacy preference on the viewer's own record —
 *     no vote, no seat, no advantage (ATLAS_DESIGN §5).
 *
 * Reach ships LIVE here — §4 calls the reach card the spine and the
 * snapshots are built. The economy and people cards are not counted by the
 * nightly rollup yet (operator ruling 2026-07-29, Q4 option (a)); they say so
 * in plain words instead of showing a row of gaps.
 */
import { computed, reactive, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { compactText, percentText, writtenText } from '@/lib/numberText.js';
import PeopleMap from '@/Components/Map/PeopleMap.vue';

defineOptions({ layout: AppShellV2 });

const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, default: null },
    /** ISO date of the nightly rollup this page is reading; null = none yet. */
    generatedAt: { type: String, default: null },
    /** Honest posture: a synthetic world never masquerades as a live one. */
    instance: { type: Object, default: () => ({ synthetic: false, label: null }) },
    hero: { type: Object, default: () => ({}) },
    world: { type: Object, default: () => ({}) },
    reach: { type: Object, default: () => ({}) },
    representation: { type: Object, default: () => ({}) },
    executive: { type: Object, default: () => ({}) },
    judiciary: { type: Object, default: () => ({}) },
    organizations: { type: Object, default: () => ({}) },
    economy: { type: Object, default: () => ({}) },
    people: { type: Object, default: () => ({}) },
    mesh: { type: Object, default: () => ({}) },
    /** Map layers. People are opt-in pixels; places/orgs/nodes are public. */
    map: { type: Object, default: () => ({ places: [], orgs: [], people: [], nodes: [] }) },
    /** 12 monthly points per series, downsampled from the daily rollup rows. */
    trends: { type: Object, default: () => ({ series: {} }) },
    ctas: { type: Array, default: () => [] },
    directory: { type: Array, default: () => [] },
    /** { available, on, note } — flips to available when the write path lands. */
    optIn: { type: Object, default: () => ({ available: false, on: false, note: null }) },
    privacy: { type: Object, default: () => ({ note: '', rails: [] }) },
});

/* ── formatting ─────────────────────────────────────────────────────────────
   dash() IS the suppression rail — see the header. Keep every figure on this
   page behind it; a bare {{ n }} would print a suppressed null as blank and a
   zero-coerced null as a lie. */
function dash(n) {
    return n == null ? '—' : localeFmt.number(Number(n));
}

// Population density at a glance: 7.99B / 245.0M / 12K / 369 — the same
// rendering the District Mapper and Jurisdictions/Show use.
function formatPop(n) {
    if (n == null) return '—';
    if (n >= 1_000_000_000) return compactText(n, 1);
    if (n >= 1_000_000) return compactText(n, 1);
    if (n >= 1_000) return compactText(n, 0);
    return localeFmt.number(n);
}

function pct(n, places = 2) {
    return n == null ? '—' : percentText(Number(n), places);
}

function admLabel(level) {
    const admLabels = {
        0: t('c_system.atlas.adm_0', 'World'),
        1: t('c_system.atlas.adm_1', 'Country'),
        2: t('c_system.atlas.adm_2', 'State / Province'),
        3: t('c_system.atlas.adm_3', 'County / District'),
        4: t('c_system.atlas.adm_4', 'ADM 4'),
        5: t('c_system.atlas.adm_5', 'ADM 5'),
        6: t('c_system.atlas.adm_6', 'ADM 6'),
    };
    return admLabels[level] ?? t('c_system.atlas.adm_n', 'ADM {level}', { named: { level } });
}

/* ── the living map ─────────────────────────────────────────────────────────
   Equirectangular: the viewBox is in DEGREES, one unit = one degree, so a
   lng/lat pair needs no projection maths beyond an origin shift. Land is a
   simplified outline drawn for orientation — it is not geodata and nothing is
   measured from it. Positions are city-level and approximate by design: this
   is orientation, not surveillance. */
function px(lng) {
    return lng + 180;
}

function py(lat) {
    return 90 - lat;
}

const LAND = [
    /* North America */
    [[-168, 66], [-160, 70], [-140, 70], [-122, 71], [-100, 70], [-82, 73], [-70, 67], [-64, 60], [-78, 62], [-80, 52], [-70, 47], [-66, 44], [-70, 41], [-74, 40], [-76, 35], [-81, 31], [-80, 25], [-84, 30], [-90, 29], [-97, 26], [-97, 21], [-91, 19], [-88, 16], [-83, 9], [-78, 8], [-83, 14], [-94, 16], [-105, 20], [-114, 28], [-117, 33], [-122, 38], [-124, 43], [-124, 48], [-130, 55], [-138, 58], [-150, 59], [-162, 62], [-168, 66]],
    /* Greenland */
    [[-46, 60], [-52, 66], [-52, 72], [-42, 77], [-28, 76], [-19, 72], [-23, 68], [-32, 62], [-42, 60], [-46, 60]],
    /* South America */
    [[-78, 8], [-72, 11], [-62, 10], [-52, 5], [-50, 0], [-44, -2], [-37, -6], [-35, -8], [-39, -14], [-44, -23], [-49, -27], [-54, -34], [-58, -39], [-63, -42], [-66, -48], [-70, -52], [-66, -55], [-72, -53], [-74, -48], [-72, -40], [-71, -30], [-70, -22], [-71, -17], [-77, -13], [-81, -5], [-81, 1], [-78, 5], [-78, 8]],
    /* Europe (mainland + Scandinavia) */
    [[-9, 38], [-9, 43], [-1, 44], [-2, 48], [-5, 49], [1, 51], [-2, 53], [-5, 58], [3, 59], [6, 62], [11, 64], [16, 67], [24, 70], [29, 71], [31, 67], [28, 62], [31, 59], [27, 56], [21, 55], [19, 52], [14, 54], [12, 47], [18, 45], [14, 44], [19, 42], [16, 40], [19, 40], [13, 44], [8, 44], [3, 43], [-2, 40], [-6, 37], [-9, 38]],
    /* UK + Ireland */
    [[-10, 52], [-8, 55], [-5, 58], [-2, 58], [1, 53], [-2, 51], [-6, 50], [-10, 52]],
    /* Africa */
    [[-16, 15], [-17, 21], [-13, 28], [-9, 32], [-5, 36], [10, 37], [11, 34], [20, 33], [25, 32], [32, 31], [34, 28], [37, 22], [43, 12], [51, 12], [51, 7], [48, 2], [42, -1], [40, -8], [35, -15], [33, -22], [28, -30], [25, -34], [19, -35], [16, -29], [13, -18], [9, -2], [8, 4], [-1, 5], [-8, 5], [-13, 9], [-16, 15]],
    /* Asia (simplified, includes India + SE peninsula) */
    [[28, 42], [40, 40], [46, 38], [50, 42], [58, 40], [60, 48], [68, 55], [60, 62], [56, 68], [68, 72], [82, 73], [100, 76], [125, 73], [142, 72], [160, 70], [180, 68], [178, 62], [162, 60], [150, 58], [140, 52], [135, 46], [140, 42], [130, 40], [122, 38], [122, 30], [118, 24], [110, 20], [108, 12], [104, 1], [100, 6], [98, 12], [92, 20], [88, 21], [80, 15], [77, 8], [73, 18], [68, 24], [60, 25], [57, 27], [50, 30], [46, 36], [36, 38], [30, 40], [28, 42]],
    /* Japan */
    [[130, 31], [133, 34], [137, 35], [140, 37], [142, 40], [140, 42], [138, 38], [134, 34], [131, 31], [130, 31]],
    /* SE Asian islands / Indonesia */
    [[96, 5], [102, 2], [108, -3], [116, -8], [124, -9], [133, -7], [142, -8], [150, -9], [141, -3], [130, -1], [118, -3], [108, -4], [100, 3], [96, 5]],
    /* Australia */
    [[114, -22], [113, -26], [115, -30], [123, -34], [131, -32], [138, -35], [147, -38], [151, -34], [153, -28], [148, -20], [142, -11], [136, -12], [130, -13], [124, -16], [118, -20], [114, -22]],
    /* New Zealand */
    [[167, -46], [170, -44], [173, -41], [175, -37], [178, -38], [174, -41], [171, -45], [167, -46]],
];

function ringD(ring) {
    return 'M' + ring.map((p) => `${px(p[0]).toFixed(1)} ${py(p[1]).toFixed(1)}`).join(' L ') + ' Z';
}

const landPath = computed(() => LAND.map(ringD).join(' '));

const graticule = computed(() => {
    const lines = [];
    for (let lng = -150; lng <= 150; lng += 30) {
        lines.push({ x1: px(lng), y1: py(82), x2: px(lng), y2: py(-78) });
    }
    for (let lat = -60; lat <= 60; lat += 30) {
        lines.push({ x1: 0, y1: py(lat), x2: 360, y2: py(lat) });
    }
    return lines;
});

// Place dots are styled per tier and the stylesheet carries t1..t3 only — the
// planet itself is not a dot on its own map, so adm_level 0 never plots and
// anything deeper than 3 renders at the deepest available tone.
const placeDots = computed(() =>
    (props.map.places ?? [])
        .filter((p) => (p.tier ?? 0) >= 1)
        .map((p) => ({ ...p, tone: Math.min(p.tier, 3) })),
);

const LAYERS = computed(() => [
    { key: 'nodes', label: t('c_system.atlas.layer_nodes', 'Nodes'), icon: 'globe' },
    { key: 'people', label: t('c_system.atlas.layer_people', 'People'), icon: 'users' },
    { key: 'orgs', label: t('c_system.atlas.layer_orgs', 'Organizations'), icon: 'building' },
    { key: 'places', label: t('c_system.atlas.layer_places', 'Places'), icon: 'map-pin' },
]);

const layerOn = reactive({ nodes: true, people: true, orgs: true, places: true });

function layerCount(key) {
    // Lane atlas-boot (W-0693): the people layer counts people, not points. Each point is a merged cell.
    if (key === 'people' && props.map.peopleCount != null) return props.map.peopleCount;
    return (props.map[key] ?? []).length;
}

// The REAL federation_peers.status vocabulary (App\Models\FederationPeer) —
// not the mockup's invented authoritative/healthy/degraded set.
const NODE_TONES = computed(() => ({
    discovered: { tone: 'info', label: t('c_system.atlas.node_discovered', 'Discovered') },
    handshake: { tone: 'wait', label: t('c_system.atlas.node_handshake', 'Handshake') },
    trust_established: { tone: 'live', label: t('c_system.atlas.node_trusted', 'Trusted') },
    syncing: { tone: 'wait', label: t('c_system.atlas.node_syncing', 'Syncing') },
    conflict_resolution: { tone: 'wait', label: t('c_system.atlas.node_resolving', 'Resolving conflicts') },
    border_settled: { tone: 'info', label: t('c_system.atlas.node_border_settled', 'Border settled') },
    merged: { tone: 'info', label: t('c_system.atlas.node_merged', 'Merged') },
    departed: { tone: 'closed', label: t('c_system.atlas.node_departed', 'Departed') },
}));

function nodeTone(status) {
    return NODE_TONES.value[status] ?? { tone: 'info', label: t('c_system.atlas.node_unknown', 'unknown') };
}
/* The node state as a chip: an icon and a word, never colour alone. */
const CHIP_OF = { live: { tone: 'ok', icon: 'check' }, wait: { tone: 'warn', icon: 'clock' }, info: { tone: 'info', icon: 'info' }, closed: { tone: 'muted', icon: 'minus' } };
const nodeChip = (status) => ({ ...(CHIP_OF[nodeTone(status).tone] ?? CHIP_OF.info), label: nodeTone(status).label });

function nodeTitle(n) {
    return [
        n.label,
        n.operator ? t('c_system.atlas.node_operator', 'operator {name}', { named: { name: n.operator } }) : null,
        t('c_system.atlas.node_residents', '{n} resident | {n} residents', { named: { n: dash(n.residents) } }),
        n.uptimePct == null ? null : t('c_system.atlas.node_up', '{pct}% up', { named: { pct: writtenText(n.uptimePct) } }),
    ]
        .filter(Boolean)
        .join(' · ');
}

/* ── sparkline (the sanctioned plotter, shared with the legitimacy surface) ── */
function sparkPath(arr, w = 200, h = 44) {
    const vals = (arr ?? []).filter((v) => v != null);
    if (vals.length < 2) return '';
    const min = Math.min(...vals);
    const max = Math.max(...vals);
    const range = max - min || 1;
    return vals
        .map((v, i) => {
            const x = (i / (vals.length - 1)) * w;
            const y = h - ((v - min) / range) * (h - 6) - 3;
            return `${i ? 'L' : 'M'}${x.toFixed(1)} ${y.toFixed(1)}`;
        })
        .join(' ');
}

/* ── the reach dial — the one bespoke gauge ─────────────────────────────────
   A place gauge, never a per-person score (CI-1). A place whose snapshot is
   suppressed contributes to "places gauged" but not to a number, so the dial
   renders an honest gap rather than a 0%. */
const DIAL_R = 42;
const DIAL_C = 2 * Math.PI * DIAL_R;

const home = computed(() => props.reach?.home ?? null);
const homeMeasured = computed(() => home.value != null && home.value.reachPct != null);

const dialDash = computed(() => {
    if (!homeMeasured.value) return `0 ${DIAL_C.toFixed(1)}`;
    const p = Math.max(0, Math.min(100, home.value.reachPct));
    const on = (p / 100) * DIAL_C;
    return `${on.toFixed(1)} ${(DIAL_C - on).toFixed(1)}`;
});

const homeSpark = computed(() => sparkPath((home.value?.snapshots ?? []).map((s) => s.reachPct)));

// Q3 ruling (a): the viewer's residency-confirmed place, with a small picker.
// Changing it is a GET — a different place to look at, not an action.
const placeChoice = ref(home.value?.id ?? null);

function pickPlace(id) {
    if (!id) return;
    router.get(props.reach.pickerUrl ?? '/atlas', { place: id }, {
        preserveScroll: true,
        preserveState: true,
        replace: true,
    });
}

/* ── the nine domain cards ──────────────────────────────────────────────────
   Tile values arrive pre-formatted so each card can mix counts, populations
   and percentages; every one of them went through dash()/formatPop()/pct(). */
const domains = computed(() => {
    const w = props.world ?? {};
    const byAdm = w.byAdmLevel ?? {};
    const r = props.reach ?? {};
    const rep = props.representation ?? {};
    const ex = props.executive ?? {};
    const ju = props.judiciary ?? {};
    const or = props.organizations ?? {};
    const ec = props.economy ?? {};
    const pe = props.people ?? {};
    const me = props.mesh ?? {};

    return [
        {
            key: 'world',
            title: t('c_system.atlas.world_title', 'The world'),
            icon: 'globe',
            accent: 'adm-0-fg',
            tiles: [
                { n: dash(w.jurisdictions), label: t('c_system.atlas.world_jurisdictions', 'jurisdictions') },
                { n: dash(byAdm[0]), label: admLabel(0) },
                { n: dash(byAdm[1]), label: admLabel(1) },
                { n: dash(byAdm[2]), label: admLabel(2) },
                { n: dash(byAdm[3]), label: admLabel(3) },
                { n: formatPop(w.earthPopulation), label: t('c_system.atlas.world_people', 'people on Earth') },
                { n: formatPop(w.modeledPopulation), label: t('c_system.atlas.world_modeled', 'in modeled places') },
                { n: dash(w.civicActive), label: t('c_system.atlas.world_civic_active', 'civic-active') },
            ],
        },
        {
            key: 'reach',
            title: t('c_system.atlas.reach_title', 'Reach & legitimacy'),
            icon: 'bar-chart',
            accent: 'cc-gold-400',
            tiles: [
                { n: dash(r.verifiedTotal), label: t('c_system.atlas.reach_verified', 'verified residents'), tone: 'success' },
                { n: dash(r.measuredPlaces), label: t('c_system.atlas.reach_measured', 'measured places') },
                { n: homeMeasured.value ? pct(home.value.reachPct) : '—', label: t('c_system.atlas.reach_place', 'reach · {name}', { named: { name: home.value?.name ?? t('c_system.atlas.your_place', 'your place') } }) },
                { n: dash(r.placesGauged), label: t('c_system.atlas.reach_gauged', 'places gauged') },
            ],
        },
        {
            key: 'representation',
            title: t('c_system.atlas.rep_title', 'Representation'),
            icon: 'landmark',
            accent: 'adm-2-fg',
            tiles: [
                { n: dash(rep.legislatures), label: t('c_system.atlas.rep_legislatures', 'legislatures') },
                { n: dash(rep.seats), label: t('c_system.atlas.rep_seats', 'seats') },
                { n: dash(rep.seatsFilled), label: t('c_system.atlas.rep_seats_filled', 'seats filled'), tone: 'success' },
                { n: dash(rep.seatsOpen), label: t('c_system.atlas.rep_seats_open', 'seats open'), tone: 'danger' },
                { n: dash(rep.electionsOpen), label: t('c_system.atlas.rep_elections_open', 'elections open') },
                { n: dash(rep.seatsUp), label: t('c_system.atlas.rep_seats_up', 'seats up for election') },
                { n: dash(rep.candidates), label: t('c_system.atlas.rep_candidates', 'candidates standing') },
                { n: dash(rep.petitionsGathering), label: t('c_system.atlas.rep_petitions', 'petitions gathering'), tone: 'warning' },
                { n: dash(rep.committees), label: t('c_system.atlas.rep_committees', 'committees') },
                { n: dash(rep.bills), label: t('c_system.atlas.rep_bills', 'bills in flight') },
            ],
        },
        {
            key: 'executive',
            title: t('c_system.atlas.exec_title', 'The executive'),
            icon: 'briefcase',
            accent: 'wong-orange',
            tiles: [
                { n: dash(ex.departments), label: t('c_system.atlas.exec_departments', 'departments') },
                { n: dash(ex.governorSeats), label: t('c_system.atlas.exec_governor_seats', 'governor seats') },
                { n: dash(ex.workerSeats), label: t('c_system.atlas.exec_worker_seats', 'worker-elected seats'), tone: 'success' },
                { n: dash(ex.civilServiceWorkers), label: t('c_system.atlas.exec_civil_workers', 'civil-service workers') },
                { n: dash(ex.emergencyPowersActive), label: t('c_system.atlas.exec_emergency_active', 'emergency powers active'), tone: 'danger' },
                { n: dash(ex.emergencyDaysLeft), label: t('c_system.atlas.exec_days_left', 'days left on it') },
            ],
        },
        {
            key: 'judiciary',
            title: t('c_system.atlas.jud_title', 'The judiciary'),
            icon: 'scale',
            accent: 'wong-purple',
            tiles: [
                { n: dash(ju.courts), label: t('c_system.atlas.jud_courts', 'courts') },
                { n: dash(ju.casesOpen), label: t('c_system.atlas.jud_cases_open', 'cases open') },
                { n: dash(ju.constitutionalChallenges), label: t('c_system.atlas.jud_challenges', 'constitutional challenges') },
                { n: dash(ju.juriesSeated), label: t('c_system.atlas.jud_juries', 'juries seated') },
                { n: dash(ju.remedyWindows), label: t('c_system.atlas.jud_remedy', 'remedy windows running'), tone: 'warning' },
                { n: '5+', label: t('c_system.atlas.jud_judges_per_race', 'judges per race') },
            ],
        },
        {
            key: 'organizations',
            title: t('c_system.atlas.org_title', 'Organizations'),
            icon: 'building',
            accent: 'wong-skyblue',
            tiles: [
                { n: dash(or.total), label: t('c_system.atlas.org_total', 'organizations') },
                { n: dash(or.politicalParties), label: t('c_system.atlas.org_parties', 'political parties') },
                { n: dash(or.businesses), label: t('c_system.atlas.org_businesses', 'businesses') },
                { n: dash(or.nonprofits), label: t('c_system.atlas.org_nonprofits', 'nonprofits') },
                { n: dash(or.commonGoodCorps), label: t('c_system.atlas.org_cgc', 'common-good corps') },
                { n: dash(or.endorsements), label: t('c_system.atlas.org_endorsements', 'endorsements made') },
                { n: dash(or.workersRepresented), label: t('c_system.atlas.org_workers', 'workers represented') },
                { n: dash(or.publicDomainWorks), label: t('c_system.atlas.org_pd_works', 'public-domain works') },
            ],
        },
        {
            key: 'economy',
            title: t('c_system.atlas.econ_title', 'The economy'),
            icon: 'refresh-cw',
            accent: 'wong-green',
            planned: true,
            lead: t('c_system.atlas.econ_lead', 'Money is an abstract unit of account: no payment rails, no custody. A wallet is private, like a ballot.'),
            tiles: [
                { n: dash(ec.mintedThisCycle), label: t('c_system.atlas.econ_minted', 'minted this cycle') },
                { n: formatPop(ec.stipendRecipients), label: t('c_system.atlas.econ_stipend_recipients', 'stipend recipients') },
                { n: dash(ec.stipendFloor), label: t('c_system.atlas.econ_stipend_floor', 'stipend floor') },
                { n: dash(ec.marketVolumeToday), label: t('c_system.atlas.econ_market_volume', 'market volume today') },
                { n: dash(ec.publicBudget), label: t('c_system.atlas.econ_public_budget', 'public budget') },
                { n: dash(ec.openAgreements), label: t('c_system.atlas.econ_open_agreements', 'open agreements') },
                { n: dash(ec.jointLedgers), label: t('c_system.atlas.econ_joint_ledgers', 'joint ledgers') },
                { n: dash(ec.marketListings), label: t('c_system.atlas.econ_market_listings', 'market listings') },
            ],
        },
        {
            key: 'people',
            title: t('c_system.atlas.people_title', 'People & achievements'),
            icon: 'users',
            accent: 'adm-4-fg',
            planned: true,
            lead: t('c_system.atlas.people_lead', 'Individual achievements are private by default and confer no governance advantage, hard-separated from votes, seats, and money.'),
            tiles: [
                { n: dash(pe.verifiedResidents), label: t('c_system.atlas.people_verified', 'verified residents'), tone: 'success' },
                { n: dash(pe.namedRoleHolders), label: t('c_system.atlas.people_role_holders', 'named role-holders') },
                { n: dash(pe.organizations), label: t('c_system.atlas.people_organizations', 'organizations') },
                { n: dash(pe.registeredAdvocates), label: t('c_system.atlas.people_advocates', 'registered advocates') },
                { n: dash(pe.achievementTracks), label: t('c_system.atlas.people_tracks', 'achievement tracks') },
                {
                    n: pe.achievementsEarned == null ? '—' : `${dash(pe.achievementsEarned)} / ${dash(pe.achievementsTotal)}`,
                    label: t('c_system.atlas.people_achievements', 'achievements earned'),
                },
            ],
        },
        {
            key: 'mesh',
            title: t('c_system.atlas.mesh_title', 'The servers carrying the world'),
            icon: 'shield',
            accent: 'cc-blue-400',
            lead: t('c_system.atlas.mesh_lead', 'Volunteer-run. Keeping the world online buys no vote and no seat. If one node survives, the world survives.'),
            tiles: [
                { n: dash(me.nodes), label: t('c_system.atlas.mesh_nodes', 'nodes') },
                { n: dash(me.alive), label: t('c_system.atlas.mesh_alive', 'alive now'), tone: 'success' },
                { n: dash(me.connectedPeers), label: t('c_system.atlas.mesh_connected', 'connected to each other') },
                {
                    n: me.onLatest == null ? '—' : `${dash(me.onLatest)} / ${dash(me.onLatestOf)}`,
                    label: t('c_system.atlas.mesh_latest', 'on the latest version'),
                },
                { n: dash(me.transportsUp), label: t('c_system.atlas.mesh_transports', 'ways to reach each other') },
                { n: me.caughtUp ?? '—', label: t('c_system.atlas.mesh_caught_up', 'caught up on the record') },
            ],
        },
    ];
});

/* ── growth trends ─────────────────────────────────────────────────────────
   Twelve monthly points per series, downsampled by the controller from the
   daily rollup rows — the Atlas never walks the world to draw these. */
const TREND_ROWS = computed(() => [
    { key: 'verifiedResidents', label: t('c_system.atlas.trend_verified', 'Verified residents') },
    { key: 'nodes', label: t('c_system.atlas.trend_nodes', 'Nodes on the mesh') },
    { key: 'jurisdictions', label: t('c_system.atlas.trend_jurisdictions', 'Jurisdictions live') },
    { key: 'candidates', label: t('c_system.atlas.trend_candidates', 'Candidates standing') },
    { key: 'organizations', label: t('c_system.atlas.trend_organizations', 'Organizations') },
    { key: 'onMapOptIns', label: t('c_system.atlas.trend_optins', 'On-the-map opt-ins') },
]);

const trendRows = computed(() =>
    TREND_ROWS.value.map((row) => {
        const arr = (props.trends?.series?.[row.key] ?? []).filter((v) => v != null);
        const last = arr.length ? arr[arr.length - 1] : null;
        const delta = arr.length > 1 ? last - arr[0] : null;
        return {
            ...row,
            arr,
            last,
            delta,
            path: sparkPath(arr),
            up: delta == null || delta >= 0,
        };
    }),
);

function deltaText(d) {
    if (d == null) return '—';
    return (d > 0 ? '+' : '') + dash(d);
}

/* ── the map opt-in: the page's ONE mutating control ────────────────────────
   A personal privacy preference on the viewer's own record — a single
   approximate, nameless, grid-snapped point. Opt-out is the default, and being
   on the map confers no vote, no seat, no advantage. Lane atlas-boot (W-0693):
   the same call puts the viewer on the map and takes them off again. */
const optInBusy = ref(false);
const optInSaid = ref(null);

function putMeOnTheMap() {
    if (!props.optIn.available || optInBusy.value) return;
    optInBusy.value = true;
    const turningOn = !props.optIn.on;
    router.post(
        props.optIn.url,
        { on: turningOn },
        {
            preserveScroll: true,
            onSuccess: () => {
                optInSaid.value = turningOn
                    ? t('c_personal.atb_atlas_on_said')
                    : t('c_personal.atb_atlas_off_said');
            },
            onError: (errors) => {
                optInSaid.value = errors?.map || t('c_personal.atb_save_failed');
            },
            onFinish: () => {
                optInBusy.value = false;
            },
        },
    );
}

const heroStats = computed(() => {
    const h = props.hero ?? {};
    return [
        { n: dash(h.nodesAlive), label: t('c_system.atlas.hero_nodes_alive', 'nodes alive'), tone: 'success' },
        { n: dash(h.verifiedResidents), label: t('c_system.atlas.hero_verified', 'verified residents') },
        { n: dash(h.electionsOpen), label: t('c_system.atlas.hero_elections_open', 'elections open') },
        { n: dash(h.seatsOpen), label: t('c_system.atlas.hero_seats_open', 'seats open'), tone: 'danger' },
        { n: dash(h.candidatesStanding), label: t('c_system.atlas.hero_candidates', 'candidates standing') },
        { n: dash(h.jurisdictions), label: t('c_system.atlas.hero_jurisdictions', 'jurisdictions') },
    ];
});
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_system.atlas.page_title', 'The Atlas')">
        <template #intro>
            {{ t('c_system.atlas.intro', 'One screen for the whole game: a living map of every node, place, organization, and willing resident, and the vital signs of representation, justice, the economy, and the mesh. The health of the world, and of everyone playing it.') }}
        </template>

        <!-- Honest posture. A synthetic world never masquerades as a live civilization. -->
        <Banner v-if="instance.synthetic" tone="info" :title="t('c_system.atlas.simulated_title', 'A simulated world.')">
            {{ instance.label || t('c_system.atlas.simulated_body', 'These are the vital signs of a demonstration instance, not a live civilization.') }}
        </Banner>
        <Banner v-if="!generatedAt" tone="info" icon="info" :title="t('c_system.atlas.no_rollup_title', 'No rollup yet.')">
            {{ t('c_system.atlas.no_rollup_body', 'The nightly world snapshot has not run on this instance, so the vital signs read as gaps rather than zeros.') }}
        </Banner>

        <FrameCard :title="t('c_civic_frame.rc_at_now')">
            <dl class="civ-stats">
                <div v-for="s in heroStats" :key="s.label"><dt>{{ s.label }}</dt><dd>{{ s.n }}</dd></div>
            </dl>
            <p v-if="generatedAt" class="civ-note frame-card-foot">
                {{ t('c_system.atlas.rollup_footer', 'Vital signs from the nightly world rollup · {when}. The Atlas reads a snapshot, never a live count of the world.', { named: { when: generatedAt } }) }}
            </p>
        </FrameCard>

        <!-- ── the living map ──────────────────────────────────────────── -->
        <FrameCard :title="t('c_system.atlas.living_map', 'The living map')">
            <p class="civ-note">
                {{ t('c_system.atlas.living_map_gloss', 'Every node, place, organization, and opt-in resident on one Earth. Approximate positions only. This is orientation, not surveillance.') }}
            </p>
            <p v-if="mesh.nodes != null" class="frame-card-foot">
                <CivicChip tone="ok" icon="globe">{{ t('c_system.atlas.nodes_alive_of', '{alive} of {total} nodes alive', { named: { alive: dash(mesh.alive), total: dash(mesh.nodes) } }) }}</CivicChip>
            </p>

            <div class="atlas-controls civ-actions frame-card-foot" role="group" :aria-label="t('c_system.atlas.map_layers_label', 'Map layers')">
                <button
                    v-for="ly in LAYERS"
                    :key="ly.key"
                    type="button"
                    class="atlas-toggle"
                    :class="[`atlas-toggle--${ly.key}`, { 'is-on': layerOn[ly.key] }]"
                    :aria-pressed="String(layerOn[ly.key])"
                    @click="layerOn[ly.key] = !layerOn[ly.key]"
                >
                    <span class="atlas-key" aria-hidden="true"></span>
                    <Icon :name="ly.icon" size="sm" />
                    {{ ly.label }}
                    <span class="atlas-toggle-n">{{ dash(layerCount(ly.key)) }}</span>
                </button>
            </div>

            <div
                class="atlas-map-wrap frame-card-foot"
                :class="{
                    'atlas-map-wrap--hide-nodes': !layerOn.nodes,
                    'atlas-map-wrap--hide-people': !layerOn.people,
                    'atlas-map-wrap--hide-orgs': !layerOn.orgs,
                    'atlas-map-wrap--hide-places': !layerOn.places,
                }"
            >
                <svg
                    class="atlas-map"
                    viewBox="0 8 360 162"
                    preserveAspectRatio="xMidYMid meet"
                    aria-hidden="true"
                    focusable="false"
                >
                    <defs>
                        <pattern id="atlas-dots" width="2.6" height="2.6" patternUnits="userSpaceOnUse">
                            <circle cx="1.3" cy="1.3" r="0.42" class="atlas-landdot" />
                        </pattern>
                        <clipPath id="atlas-land">
                            <path v-for="(ring, i) in LAND" :key="i" :d="ringD(ring)" />
                        </clipPath>
                    </defs>

                    <g class="atlas-grat">
                        <line
                            v-for="(g, i) in graticule"
                            :key="i"
                            :x1="g.x1"
                            :y1="g.y1"
                            :x2="g.x2"
                            :y2="g.y2"
                            class="atlas-gline"
                        />
                    </g>

                    <rect x="0" y="8" width="360" height="162" fill="url(#atlas-dots)" clip-path="url(#atlas-land)" />
                    <path :d="landPath" class="atlas-landline" />

                    <g class="atlas-layer atlas-layer--places">
                        <circle
                            v-for="(p, i) in placeDots"
                            :key="`pl-${i}`"
                            :cx="px(p.lng).toFixed(2)"
                            :cy="py(p.lat).toFixed(2)"
                            r="1.4"
                            class="atlas-place"
                            :class="`atlas-place--t${p.tone}`"
                        >
                            <title>{{ p.name }}</title>
                        </circle>
                    </g>

                    <g class="atlas-layer atlas-layer--orgs">
                        <rect
                            v-for="(o, i) in map.orgs"
                            :key="`og-${i}`"
                            :x="(px(o.lng) - 1.1).toFixed(2)"
                            :y="(py(o.lat) - 1.1).toFixed(2)"
                            width="2.2"
                            height="2.2"
                            rx="0.4"
                            class="atlas-org"
                            :transform="`rotate(45 ${px(o.lng).toFixed(2)} ${py(o.lat).toFixed(2)})`"
                        >
                            <title>{{ o.name }}</title>
                        </rect>
                    </g>

                    <!-- Opt-in pixels. One anonymous dot each, grid-snapped upstream;
                         no name, no link, nothing to click through to a person. -->
                    <g class="atlas-layer atlas-layer--people">
                        <circle
                            v-for="(pp, i) in map.people"
                            :key="`pe-${i}`"
                            :cx="px(pp[0]).toFixed(1)"
                            :cy="py(pp[1]).toFixed(1)"
                            r="0.5"
                            class="atlas-person"
                        />
                    </g>

                    <g class="atlas-layer atlas-layer--nodes">
                        <g
                            v-for="(n, i) in map.nodes"
                            :key="`nd-${i}`"
                            class="atlas-node-g"
                            :class="`atlas-node-g--${nodeTone(n.status).tone}`"
                        >
                            <circle :cx="px(n.lng).toFixed(2)" :cy="py(n.lat).toFixed(2)" r="3" class="atlas-node-pulse" />
                            <circle :cx="px(n.lng).toFixed(2)" :cy="py(n.lat).toFixed(2)" r="1.7" class="atlas-node">
                                <title>{{ nodeTitle(n) }}</title>
                            </circle>
                        </g>
                    </g>
                </svg>
            </div>
            <p class="civ-note frame-card-foot">
                {{ t('c_system.atlas.land_note', 'Land is a simplified outline drawn for orientation. Positions are city-level and approximate.') }}
            </p>

            <div class="civ-actions frame-card-foot">
                <button
                    type="button"
                    class="btn btn--primary"
                    :disabled="!optIn.available || optInBusy"
                    @click="putMeOnTheMap"
                >
                    <Icon name="map-pin" size="sm" />
                    {{ optIn.on ? t('c_personal.atb_atlas_take_off') : t('c_system.atlas.optin_off', 'Put yourself on the map') }}
                </button>
                <span role="status" class="civ-note">{{ optInSaid || (!optIn.available ? optIn.note : '') }}</span>
            </div>
            <p class="civ-note frame-card-foot">
                <CivicChip tone="info" icon="lock">{{ t('c_system.atlas.optin_approx', 'Opt-in & approximate.') }}</CivicChip> {{ privacy.note }}
            </p>
        </FrameCard>

        <!-- ── the people, organizations and boxes that chose to show (W-1116) ── -->
        <FrameCard :title="t('c_personal.mpl_title')">
            <p class="civ-note">{{ t('c_personal.mpl_lede') }}</p>
            <PeopleMap class="frame-card-foot" />
            <p class="civ-actions frame-card-foot"><a class="btn btn--secondary btn--sm" href="/settings/map">{{ t('c_personal.mpl_choose') }}</a></p>
        </FrameCard>

        <!-- ── vital signs ────────────────────────────────────────────── -->
        <h2 class="civ-section-title">{{ t('c_system.atlas.vital_signs', 'Vital signs') }}</h2>

        <div class="civ-split">
            <section v-for="d in domains" :key="d.key" class="frame-card atlas-domain" :aria-labelledby="`atlas-d-${d.key}`">
                <div class="frame-card-head">
                    <h3 :id="`atlas-d-${d.key}`" class="eyebrow">
                        <Icon :name="d.icon" size="sm" :style="{ color: `var(--${d.accent})` }" /> {{ d.title }}
                    </h3>
                    <CivicChip v-if="d.planned" tone="muted" icon="clock">{{ t('c_civic_frame.rc_at_not_counted') }}</CivicChip>
                </div>

                <p v-if="d.lead" class="civ-note">{{ d.lead }}</p>

                <p v-if="d.planned" class="civ-note frame-card-foot">{{ t('c_civic_frame.rc_at_not_counted_body') }}</p>
                <div v-else class="stat-tiles atlas-tiles">
                    <div
                        v-for="tile in d.tiles"
                        :key="tile.label"
                        class="stat-tile"
                        :class="tile.tone ? `atlas-tile--${tile.tone}` : null"
                    >
                        <span class="n">{{ tile.n }}</span>
                        <span class="atlas-tile-l">{{ tile.label }}</span>
                    </div>
                </div>

                <!-- The reach gauge rides inside its card. A place gauge, never a
                     per-person score; a suppressed place shows a gap, not a zero. -->
                <div v-if="d.key === 'reach'" class="atlas-reach">
                    <div class="atlas-dial-wrap">
                        <svg class="atlas-dial" viewBox="0 0 100 100" aria-hidden="true">
                            <circle cx="50" cy="50" r="42" class="atlas-dial-bg" />
                            <circle
                                cx="50"
                                cy="50"
                                r="42"
                                class="atlas-dial-val"
                                :stroke-dasharray="dialDash"
                                transform="rotate(-90 50 50)"
                            />
                        </svg>
                        <div class="atlas-dial-c">
                            <span class="atlas-dial-n">{{ homeMeasured ? pct(home.reachPct, 1) : '—' }}</span>
                            <span class="atlas-dial-l">{{ t('c_system.atlas.reach_place', 'reach · {name}', { named: { name: home?.name ?? t('c_system.atlas.your_place', 'your place') } }) }}</span>
                        </div>
                    </div>

                    <div class="atlas-reach-side">
                        <p class="civ-note">
                            {{ t('c_system.atlas.reach_gloss_a', 'Reach is the share of a place that is verified and present. It is a') }}
                            <strong>{{ t('c_system.atlas.reach_gloss_strong', 'display-only transparency gauge, never a governance input') }}</strong>{{ t('c_system.atlas.reach_gloss_b', ', and never a per-person score.') }}
                        </p>

                        <svg
                            v-if="homeSpark"
                            class="legit-spark atlas-spark"
                            viewBox="0 0 200 44"
                            preserveAspectRatio="none"
                            role="img"
                            :aria-label="t('c_system.atlas.reach_spark_label', 'Reach over 30 nights, {name}', { named: { name: home?.name ?? t('c_system.atlas.your_place', 'your place') } })"
                        >
                            <path :d="homeSpark" />
                        </svg>
                        <p v-else class="civ-note">
                            {{ t('c_system.atlas.reach_no_nights', 'Not enough measured nights yet to draw a trend. A withheld night is a gap, never a zero.') }}
                        </p>

                        <p v-if="homeMeasured" class="civ-note">
                            {{ t('c_system.atlas.reach_nights_prefix', '30 nights ·') }} {{ home.provenance }} {{ home.populationYear }}
                        </p>

                        <div v-if="(reach.places ?? []).length > 1" class="field">
                            <label class="field-label" for="atlas-place">{{ t('c_system.atlas.look_another', 'Look at another place') }}</label>
                            <select id="atlas-place" v-model="placeChoice" class="select" @change="pickPlace(placeChoice)">
                                <option v-for="p in reach.places" :key="p.id" :value="p.id">{{ p.name }}</option>
                            </select>
                        </div>
                    </div>
                </div>
            </section>
        </div>

        <!-- ── growth ─────────────────────────────────────────────────── -->
        <FrameCard :title="t('c_system.atlas.growth_title', 'Growth: the last year')">
            <div class="civ-split">
                <div v-for="row in trendRows" :key="row.key" class="atlas-trend">
                    <div class="atlas-trend-top">
                        <span class="atlas-trend-label">{{ row.label }}</span>
                        <span class="atlas-trend-n">
                            {{ dash(row.last) }}
                            <span class="atlas-trend-d" :class="{ 'atlas-trend-d--down': !row.up }">
                                <Icon :name="row.up ? 'arrow-up' : 'arrow-down'" size="sm" />{{ deltaText(row.delta) }}
                            </span>
                        </span>
                    </div>
                    <svg
                        v-if="row.path"
                        class="legit-spark atlas-spark"
                        viewBox="0 0 200 44"
                        preserveAspectRatio="none"
                        role="img"
                        :aria-label="t('c_system.atlas.trend_spark_label', '{label} over the last year', { named: { label: row.label } })"
                    >
                        <path :d="row.path" />
                    </svg>
                </div>
            </div>
            <p class="civ-note frame-card-foot">
                {{ t('c_system.atlas.growth_note', 'Growth and reach are shown to celebrate participation and keep the network honest, never as a lever on anyone’s rights.') }}
            </p>
        </FrameCard>

        <!-- ── what needs people ──────────────────────────────────────── -->
        <FrameCard v-if="ctas.length" :title="t('c_system.atlas.needs_people', 'What needs people right now')">
            <ul class="frame-list">
                <li v-for="(c, i) in ctas" :key="i">
                    <div class="frame-row at-row">
                        <span class="civ-row-mark" aria-hidden="true"><Icon :name="c.icon" size="sm" /></span>
                        <span class="frame-row-main"><span class="frame-row-t">{{ c.text }}</span></span>
                        <span class="frame-row-end">
                            <a class="btn btn--secondary btn--sm" :href="c.href">{{ c.cta }} <Icon name="arrow-right" size="sm" /></a>
                        </span>
                    </div>
                </li>
            </ul>
        </FrameCard>

        <!-- ── nodes & operators ──────────────────────────────────────── -->
        <FrameCard v-if="directory.length" :title="t('c_system.atlas.nodes_operators', 'Nodes & operators')">
            <p class="civ-note">
                {{ t('c_system.atlas.dir_gloss', 'The servers keeping the mesh alive, and the residents who run them. Open an operator to reach their public profile.') }}
            </p>
            <div class="civ-scroll frame-card-foot">
                <SortedRows :rows="directory" v-slot="{ rows: sortedRows, sort: tableSort }"><table class="at-table">
                    <thead>
                        <tr>
                            <SortTh :sort="tableSort" col="label" scope="col">{{ t('c_system.atlas.col_node', 'Node') }}</SortTh>
                            <SortTh :sort="tableSort" col="place" scope="col">{{ t('c_system.atlas.col_where', 'Where') }}</SortTh>
                            <SortTh :sort="tableSort" col="operator" scope="col">{{ t('c_system.atlas.col_operator', 'Operator') }}</SortTh>
                            <SortTh :sort="tableSort" col="status" scope="col">{{ t('c_system.atlas.col_status', 'Status') }}</SortTh>
                            <SortTh :sort="tableSort" col="role" scope="col">{{ t('c_system.atlas.col_role', 'Role') }}</SortTh>
                            <SortTh :sort="tableSort" col="residents" scope="col">{{ t('c_system.atlas.col_residents', 'Residents') }}</SortTh>
                            <SortTh :sort="tableSort" col="uptimePct" scope="col">{{ t('c_system.atlas.col_uptime', 'Uptime') }}</SortTh>
                            <SortTh :sort="tableSort" col="syncSeq" scope="col">{{ t('c_system.atlas.col_sync', 'Sync') }}</SortTh>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="n in sortedRows" :key="n.label">
                            <td :data-label="t('c_system.atlas.col_node', 'Node')">
                                <strong>{{ n.label }}</strong>
                                <CivicChip v-if="n.self" tone="info" icon="home">{{ t('c_system.atlas.this_node', 'this node') }}</CivicChip>
                                <span class="civ-note at-block">{{ n.name }}</span>
                            </td>
                            <td :data-label="t('c_system.atlas.col_where', 'Where')">{{ n.place || '—' }}</td>
                            <td :data-label="t('c_system.atlas.col_operator', 'Operator')">
                                <a v-if="n.operatorHref" :href="n.operatorHref" class="prose-link">{{ n.operator }}</a>
                                <template v-else>{{ n.operator || '—' }}</template>
                            </td>
                            <td :data-label="t('c_system.atlas.col_status', 'Status')">
                                <CivicChip :tone="nodeChip(n.status).tone" :icon="nodeChip(n.status).icon">{{ nodeChip(n.status).label }}</CivicChip>
                            </td>
                            <td :data-label="t('c_system.atlas.col_role', 'Role')">{{ n.role || '—' }}</td>
                            <td :data-label="t('c_system.atlas.col_residents', 'Residents')" class="mono">{{ dash(n.residents) }}</td>
                            <td :data-label="t('c_system.atlas.col_uptime', 'Uptime')" class="mono">{{ n.uptimePct == null ? '—' : percentText(n.uptimePct) }}</td>
                            <td :data-label="t('c_system.atlas.col_sync', 'Sync')" class="mono">{{ dash(n.syncSeq) }}</td>
                        </tr>
                    </tbody>
                </table></SortedRows>
            </div>
        </FrameCard>
        <EmptyState v-else icon="globe" :title="t('c_civic_frame.rc_at_no_nodes')" />
    </CivicPage>
</template>

<style scoped>
.atlas-domain { min-inline-size: 0; }
.atlas-domain .frame-card-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: var(--space-2); }
.atlas-domain .eyebrow { margin: 0; }
.at-row { flex-wrap: wrap; }
.at-row .frame-row-main { flex: 1 1 14rem; min-inline-size: 0; overflow-wrap: anywhere; }
.at-block { display: block; }
.at-table { inline-size: 100%; border-collapse: collapse; }
.at-table th, .at-table td { text-align: start; padding: var(--space-2); border-block-end: 1px solid var(--gov-border); vertical-align: top; overflow-wrap: anywhere; }
/* Phone: each node becomes a stacked block of labelled lines; nothing is cut off. */
@media (max-width: 40rem) {
  .at-table thead { position: absolute; inline-size: 1px; block-size: 1px; overflow: hidden; clip: rect(0 0 0 0); }
  .at-table, .at-table tbody, .at-table tr, .at-table td { display: block; inline-size: 100%; }
  .at-table tr { border-block-end: 1px solid var(--gov-border); padding-block: var(--space-2); }
  .at-table td { border: 0; padding-block: var(--space-1); }
  .at-table td::before { content: attr(data-label); display: block; color: var(--gov-fg-muted); font-size: var(--text-sm); }
}
</style>
