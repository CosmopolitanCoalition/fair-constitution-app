<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Civic/Residency — the resident-facing claim lifecycle, written for the
 * common user (operator order 2026-09-10: "Redesign this page so that it
 * makes sense for the common user").
 *
 * ONE QUESTION AT A TIME, driven by the PHP-owned `panel`:
 *   undeclared            → "Where do you live?"            (declare, F-IND-003)
 *   locked (monitoring)   → "Now show you live there."      (check in, F-IND-005)
 *   pending_confirmation  → "Is this your home?"            (confirm, F-IND-006)
 *   verified              → "You live in X."                (the map + every place you belong to)
 * On an INSTANT posture (threshold 0, a person with an accepted identity proof) the check-in
 * step does not exist: declaring confirms at once.
 *
 * Everything technical — the claim state machine, form ids, roles,
 * citations, the amendable threshold, the privacy fine print — lives in one
 * collapsed "How this works" block. Every dev-only control lives in one
 * collapsed "Developer tools" block (local builds only).
 *
 * Endpoints and filings are unchanged: POST /civic/residency/locate (point
 * preview), GET /civic/jurisdictions/search, POST /civic/residency/declare
 * and /redeclare (F-IND-003), POST /civic/pings (F-IND-005),
 * POST /civic/residency/confirm (F-IND-006), the dev simulator + grant.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf.js';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import AdmChip from '@/Components/Ui/AdmChip.vue';
import AmendableSetting from '@/Components/Ui/AmendableSetting.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Card from '@/Components/Ui/Card.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import ThresholdMeter from '@/Components/Ui/ThresholdMeter.vue';
// Lane GF5-B: the guided flow of becoming a resident (resources/flows/become-resident.json launch).
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import { addProtomapsBasemap } from '@/lib/protomapsBasemap.js';
import { currentLocation } from '@/lib/locationPermission';
import { attachMapRemote, mapRemoteWords } from '@/lib/mapRemote';
import { nameZoomButtons } from '@/lib/mapWords.js';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    claim: { type: Object, default: null },
    machine: { type: Array, default: () => [] },
    threshold: { type: Number, default: null },
    defaultThreshold: { type: Number, default: 30 },
    panel: { type: String, default: 'undeclared' },
    associations: { type: Array, default: () => [] },
    addressLookup: { type: Boolean, default: false },
    // Work row W-1069: the person's own verification status, and the people this person may vouch for.
    verification: { type: Object, default: () => ({ mode: 'owner', verified: false, via: null, by: null, vouchers: 0, vouchers_required: 2, vouch_path: true, owner_path: true }) },
    neighbours: { type: Array, default: () => [] },
});

const page = usePage();
const flash = computed(() => page.props.flash?.status ?? null);
const errors = computed(() => page.props.errors ?? {});

const hasClaim = computed(() => props.claim !== null);
const thresholdDays = computed(() => props.threshold ?? props.defaultThreshold);
const qualifyingDays = computed(() => props.claim?.qualifying_days ?? 0);
const isInstant = computed(() => thresholdDays.value === 0);
const homeName = computed(() => props.claim?.jurisdiction?.name ?? null);

/* Work row W-1069: the status line. A verification removes the wait and nothing else. */
const waitDays = computed(() => Math.max(0, thresholdDays.value - (hasClaim.value ? qualifyingDays.value : 0)));
const verifiedLine = computed(() => {
    const v = props.verification;
    if (v.via === 'owner') return v.by ? t('c_civic.residency.ver_by_owner_named', { name: v.by }) : t('c_civic.residency.ver_by_owner');
    if (v.via === 'vouch') return t('c_civic.residency.ver_by_vouch');
    if (v.via === 'first_start') return t('c_civic.residency.ver_by_first_start');
    return t('c_civic.residency.ver_by_proof');
});
const howToVerify = computed(() => {
    const v = props.verification;
    if (v.vouch_path) return t('c_civic.residency.ver_how_owner_or_vouch', { needed: v.vouchers_required });
    if (v.owner_path) return t('c_civic.residency.ver_how_owner');
    return t('c_civic.residency.ver_how_nobody');
});
const vouchForm = useForm({ person_id: '' });
function vouchFor(person, takeBack = false) {
    vouchForm.person_id = person.id;
    vouchForm.post(takeBack ? '/civic/residency/vouch/withdraw' : '/civic/residency/vouch', { preserveScroll: true });
}
const isUndeclared = computed(() => props.panel === 'undeclared');

/* The claim's path in words (HomeController::claimMachine). A claim that was replaced
   or lapsed shows as stopped at its place on the path. */
const CLAIM_WORD = {
    declared: () => t('c_civic_frame.res_declared'),
    ping_monitoring: () => t('c_civic_frame.res_monitoring'),
    threshold_met: () => t('c_civic_frame.res_threshold_met'),
    verified: () => t('c_civic_frame.res_verified'),
    active: () => t('c_civic_frame.res_active'),
};
const claimSteps = computed(() => props.machine.map((key) => ({ key, label: CLAIM_WORD[key] ? CLAIM_WORD[key]() : t('c_civic_frame.stage_unknown') })));
const claimCurrent = computed(() => (props.machine.includes(props.claim?.status) ? props.claim.status : null));

/* The declare form is the page itself before any claim; afterwards it hides
   behind "Change my home". */
const showDeclare = ref(false);
const declareVisible = computed(() => isUndeclared.value || showDeclare.value);
const declareCardEl = ref(null);
function openDeclare() {
    showDeclare.value = true;
    nextTick(() => declareCardEl.value?.scrollIntoView?.({ behavior: 'smooth', block: 'start' }));
}


/* ─────────────────────────────────── F-IND-003 — declare / redeclare */

const declareForm = useForm({
    jurisdiction_id: '',
    ping_consent: false,
});

/* Point-first declare: browser geolocation or a picker-map click resolves
   the SMALLEST containing jurisdiction + its root-first ancestor chain via
   POST /civic/residency/locate (read-only preview — nothing is filed). */
const located = ref(null); // { jurisdiction, chain } from /locate
const locatingPoint = ref(false);
const locateError = ref(null);
const pickerLatLng = ref(null); // last picked/geolocated point {lat,lng}
let locateSeq = 0;

async function locatePoint(lat, lng) {
    const seq = ++locateSeq;
    locatingPoint.value = true;
    locateError.value = null;
    try {
        const res = await csrfFetch('/civic/residency/locate', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
            },
            body: JSON.stringify({ lat, lng }),
        }, t);
        const data = await res.json().catch(() => null);
        if (seq !== locateSeq) return; // a newer click superseded this one
        if (res.ok && data?.found) {
            located.value = data;
            selected.value = null; // the point wins over any earlier search pick
            declareForm.jurisdiction_id = data.jurisdiction.id;
        } else {
            located.value = null;
            declareForm.jurisdiction_id = '';
            locateError.value =
                data?.message ?? t('c_civic.residency.locate_not_found', { status: res.status });
        }
    } catch (error) {
        if (seq === locateSeq) locateError.value = error.message || t('c_civic.residency.server_unreachable', 'Could not reach the server. Check your connection and try again.');
    } finally {
        if (seq === locateSeq) locatingPoint.value = false;
    }
}

const geolocating = ref(false);

function useMyLocation() {
    locateError.value = null;
    if (!('geolocation' in navigator)) {
        locateError.value = t('c_civic.residency.no_geo_map', 'Your browser cannot share your location. Click your home on the map instead.');
        return;
    }
    geolocating.value = true;
    currentLocation(
        (pos) => {
            geolocating.value = false;
            const { latitude: lat, longitude: lng } = pos.coords;
            setPickerPin(lat, lng);
            if (pickerMap) pickerMap.setView([lat, lng], 11);
            locatePoint(lat, lng);
        },
        (error) => {
            geolocating.value = false;
            locateError.value = error.appDisabled ? t('c_app.location_stopped') : error.code === 1 ? t('c_app.location_denied') : t('c_app.location_unavailable');
        },
    );
}

/* Address entry: offered only when the node operator connected a lookup service. A chosen match
   gives a point, and the point is handled exactly like a map click. */
const address = ref('');
const addressMatches = ref([]);
const addressBusy = ref(false);
const addressError = ref(null);
async function findAddress() {
    addressBusy.value = true; addressError.value = null; addressMatches.value = [];
    try {
        const res = await csrfFetch('/civic/residency/address', {
            method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ address: address.value }),
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) throw new Error(data?.message || t('c_civic.residency.address_failed', 'The address could not be checked.'));
        addressMatches.value = data.matches || [];
        if (!addressMatches.value.length) addressError.value = t('c_civic.residency.address_none', 'No place matches that address. Check the spelling, or click your home on the map.');
    } catch (error) {
        addressError.value = error.message;
    } finally {
        addressBusy.value = false;
    }
}
function chooseAddress(m) {
    addressMatches.value = [];
    setPickerPin(m.lat, m.lng);
    if (pickerMap) pickerMap.setView([m.lat, m.lng], 14);
    locatePoint(m.lat, m.lng);
}

const search = ref('');
const searching = ref(false);
const results = ref([]);
const selected = ref(null);
let searchTimer = null;
let searchSeq = 0;

watch(search, (q) => {
    clearTimeout(searchTimer);
    if (!q || q.trim().length < 2) {
        results.value = [];
        searching.value = false;
        return;
    }
    searching.value = true;
    searchTimer = setTimeout(async () => {
        const seq = ++searchSeq;
        try {
            const res = await fetch(
                `/civic/jurisdictions/search?q=${encodeURIComponent(q.trim())}`,
                { credentials: 'same-origin', headers: { Accept: 'application/json' } },
            );
            if (res.ok && seq === searchSeq) {
                const data = await res.json();
                results.value = data.results ?? [];
            }
        } catch {
            /* network hiccup — leave previous results */
        } finally {
            if (seq === searchSeq) searching.value = false;
        }
    }, 250);
});

function pick(jurisdiction) {
    selected.value = jurisdiction;
    located.value = null; // an explicit name pick overrides the point preview
    declareForm.jurisdiction_id = jurisdiction.id;
    results.value = [];
    search.value = '';
}

/* The place the form will file, whichever way it was chosen. */
const chosenName = computed(() => located.value?.jurisdiction?.name ?? selected.value?.name ?? null);

function submitDeclare() {
    const url = hasClaim.value ? '/civic/residency/redeclare' : '/civic/residency/declare';
    declareForm.post(url, {
        preserveScroll: true,
        onSuccess: () => {
            selected.value = null;
            located.value = null;
            showDeclare.value = false;
            declareForm.reset();
        },
    });
}

/* ───────────────────────────────────────── F-IND-005 — check in */

const pingForm = useForm({ latitude: '', longitude: '' });
const showManualCoords = ref(false);
const locating = ref(false);
const geoError = ref(null);

function pingHere() {
    geoError.value = null;
    if (!('geolocation' in navigator)) {
        geoError.value = t('c_civic.residency.no_geo_coords', 'Your browser cannot share your location. Enter your coordinates below.');
        showManualCoords.value = true;
        return;
    }
    locating.value = true;
    currentLocation(
        (pos) => {
            locating.value = false;
            pingForm.latitude = pos.coords.latitude;
            pingForm.longitude = pos.coords.longitude;
            submitPing();
        },
        (error) => {
            locating.value = false;
            geoError.value = error.appDisabled ? t('c_app.location_stopped') : error.code === 1 ? t('c_app.location_denied') : t('c_app.location_unavailable');
            showManualCoords.value = true;
        },
    );
}

function submitPing() {
    pingForm.post('/civic/pings', {
        preserveScroll: true,
        onSuccess: () => pingForm.reset(),
    });
}

/* ─────────────────────────────── F-IND-006 — "yes, this is my home" */

const confirmForm = useForm({});
function submitConfirm() {
    confirmForm.post('/civic/residency/confirm', { preserveScroll: true });
}

/* ──────────────────────────────── Developer tools (local builds only) */

const isDev = import.meta.env.DEV;
const simulating = ref(false);
const simulateResult = ref(null);

async function simulate(days = 30) {
    simulating.value = true;
    simulateResult.value = null;
    try {
        const res = await csrfFetch('/dev/pings/simulate', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
            },
            body: JSON.stringify({ days }),
        }, t);
        const data = await res.json().catch(() => null);
        simulateResult.value = res.ok
            ? t('c_civic.residency.sim_ok', { days: data?.simulated_days ?? days, qualifying: data?.qualifying_days ?? '?', count: data?.simulated_days ?? days })
            : (data?.message ?? t('c_civic.residency.sim_failed', { status: res.status }));
        if (res.ok) router.reload({ preserveScroll: true });
    } catch {
        simulateResult.value = t('c_civic.residency.sim_network', 'Simulation failed: network error.');
    } finally {
        simulating.value = false;
    }
}

const granting = ref(false);
const grantResult = ref(null);

const devGrantTarget = computed(() => {
    if (declareForm.jurisdiction_id) {
        return {
            payload: { jurisdiction_id: declareForm.jurisdiction_id },
            name: chosenName.value ?? t('c_civic.residency.selected_place', 'the selected place'),
        };
    }
    if (pickerLatLng.value) {
        return {
            payload: { lat: pickerLatLng.value.lat, lng: pickerLatLng.value.lng },
            name: t('c_civic.residency.picked_point', 'the picked point'),
        };
    }
    if (props.claim?.jurisdiction?.id) {
        return {
            payload: { jurisdiction_id: props.claim.jurisdiction.id },
            name: props.claim.jurisdiction.name,
        };
    }
    return null;
});

async function devGrant() {
    if (!devGrantTarget.value) return;
    granting.value = true;
    grantResult.value = null;
    try {
        const res = await csrfFetch('/dev/residency/grant', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
            },
            body: JSON.stringify(devGrantTarget.value.payload),
        }, t);
        const data = await res.json().catch(() => null);
        if (res.ok && data?.granted) {
            grantResult.value = data.already
                ? t('c_civic.residency.grant_already', { name: data.jurisdiction?.name })
                : t('c_civic.residency.grant_ok', { name: data.jurisdiction?.name, count: data.chain?.length ?? '?' });
            router.reload({ preserveScroll: true });
        } else {
            grantResult.value = data?.message ?? t('c_civic.residency.grant_failed', { status: res.status });
        }
    } catch {
        grantResult.value = t('c_civic.residency.grant_network', 'Grant failed: network error.');
    } finally {
        granting.value = false;
    }
}

/* ──────────────────────────── Leaflet maps (lazy) — shared basemap */

let leaflet = null; // cached module after first dynamic import
const basemapMissing = ref(false);

async function loadLeaflet() {
    if (!leaflet) {
        leaflet = (await import('leaflet')).default;
        await import('leaflet/dist/leaflet.css');
    }
    return leaflet;
}

/* Basemap: the shared Protomaps helper (the same cartography as the
   jurisdiction viewer). No bundle configured -> the picker map says so. */
async function addBasemap(target) {
    const ok = await addProtomapsBasemap(target);
    if (!ok) basemapMissing.value = true;
}

/* ───────────────── Declare-card picker map (point-first declare) */

const pickerEl = ref(null);
let pickerMap = null;
let pickerRemoteOff = null;
let pickerPin = null;

function setPickerPin(lat, lng) {
    pickerLatLng.value = { lat, lng };
    if (!pickerMap || !leaflet) return;
    if (pickerPin) {
        pickerPin.setLatLng([lat, lng]);
    } else {
        // circleMarker, not the default icon marker — Leaflet's icon PNGs
        // need bundler asset wiring; a vector pin needs none. Wong vermillion.
        pickerPin = leaflet
            .circleMarker([lat, lng], {
                radius: 8,
                color: '#d55e00',
                weight: 2,
                fillColor: '#d55e00',
                fillOpacity: 0.5,
            })
            .addTo(pickerMap);
    }
}

async function mountPickerMap() {
    if (!pickerEl.value || pickerMap) return;

    const L = await loadLeaflet();
    if (!pickerEl.value || pickerMap) return; // the form closed while Leaflet loaded

    pickerMap = L.map(pickerEl.value, {
        // keyboard: false — Leaflet's keyboard handler sets tabIndex=0 on the
        // container (Map.Keyboard.addHooks), making the map itself focusable
        // while it also holds focusable descendants (zoom links, attribution).
        // axe flags that as a focusable element with focusable descendants.
        // Off a television the picker is reached by "Use my current location"
        // and search-by-name, and a click drops the pin, so the container
        // stays non-focusable there.
        keyboard: false,
        zoomControl: true,
        attributionControl: true,
        worldCopyJump: true,
    });
    // TV remote (W-0975): OK enters the map, the arrows move it, Back leaves it.
    // On a television only, the map becomes a stop of the arrows.
    pickerRemoteOff = attachMapRemote(pickerMap, mapRemoteWords(t));
    nameZoomButtons(pickerMap, t);
    pickerMap.attributionControl.setPrefix(
        '<a href="https://leafletjs.com" target="_blank" rel="noopener">Leaflet</a>',
    );
    pickerMap.setView([20, 0], 2);
    addBasemap(pickerMap);

    // Every click (re)drops the pin and re-resolves the chain preview.
    pickerMap.on('click', (ev) => {
        setPickerPin(ev.latlng.lat, ev.latlng.lng);
        locatePoint(ev.latlng.lat, ev.latlng.lng);
    });
}

function unmountPickerMap() {
    pickerRemoteOff?.(); pickerRemoteOff = null;
    if (pickerMap) pickerMap.remove();
    pickerMap = null;
    pickerPin = null;
}

/* ──────────────────────────── Declared-boundary map (Leaflet, lazy) */

const mapEl = ref(null);
let map = null;
let mapRemoteOff = null;
let boundaryLayer = null;

async function mountMap() {
    if (!props.claim?.jurisdiction?.id || !mapEl.value || map) return;

    const L = await loadLeaflet();
    if (!mapEl.value || map) return;

    map = L.map(mapEl.value, {
        // keyboard: false — see the picker map. Off a television this is a
        // display-only boundary view and the container stays a non-focusable region.
        keyboard: false,
        zoomControl: true,
        attributionControl: true,
        worldCopyJump: true,
    });
    // TV remote (W-0975): the same remote mode as the other maps.
    mapRemoteOff = attachMapRemote(map, mapRemoteWords(t));
    nameZoomButtons(map, t);
    map.attributionControl.setPrefix(
        '<a href="https://leafletjs.com" target="_blank" rel="noopener">Leaflet</a>',
    );
    map.attributionControl.addAttribution(
        t('c_civic.residency.attr_boundaries', 'Boundaries') + ' &copy; <a href="https://www.geoboundaries.org/" target="_blank" rel="noopener">geoBoundaries</a>',
    );
    map.setView([20, 0], 2);
    addBasemap(map);

    try {
        const res = await fetch(
            `/api/jurisdictions/${props.claim.jurisdiction.id}/self.geojson?zoom=8`,
            { credentials: 'same-origin' },
        );
        if (!res.ok) return;
        const geojson = await res.json();
        if (!geojson?.features?.length) return;

        // Literal hex (Wong sky-blue): Leaflet writes SVG presentation
        // attributes, where CSS var() does not resolve.
        boundaryLayer = L.geoJSON(geojson, {
            style: {
                color: '#56b4e9',
                weight: 2,
                fillColor: '#56b4e9',
                fillOpacity: 0.18,
            },
        }).addTo(map);
        map.fitBounds(boundaryLayer.getBounds(), { padding: [16, 16] });
    } catch {
        /* boundary fetch failed — map stays at world view */
    }
}

function unmountMap() {
    mapRemoteOff?.(); mapRemoteOff = null;
    if (map) map.remove();
    map = null;
    boundaryLayer = null;
}

onMounted(() =>
    nextTick(() => {
        mountMap();
        mountPickerMap();
    }),
);
/* The picker map lives only while the declare form is on screen. */
watch(declareVisible, async () => {
    await nextTick();
    if (pickerEl.value) mountPickerMap();
    else unmountPickerMap();
});
/* The boundary map re-mounts when the declared place changes or the
   verified card appears. */
watch(
    () => [props.claim?.jurisdiction?.id, props.panel],
    async () => {
        unmountMap();
        await nextTick();
        mountMap();
    },
);
onBeforeUnmount(() => {
    unmountMap();
    unmountPickerMap();
});
</script>

<template>
    <CivicPage :surface="surface">
        <template #intro>
            {{ t('c_civic.residency.intro', 'Tell us where you live. That is the only requirement. Once your home is confirmed you belong to every place that contains it, and you can vote and stand for office in each of them.') }}
        </template>
        <template #about>
            <p>
                {{ t('c_civic_frame.res_about') }}
            </p>
        </template>

        <Banner v-if="flash" tone="info">{{ flash }}</Banner>
        <Banner v-if="errors.constitution" tone="warning" :title="t('c_civic.residency.filing_refused', 'This filing was refused')">
            {{ errors.constitution }}
        </Banner>
        <Banner v-if="errors.claim" tone="warning">{{ errors.claim }}</Banner>

        <!-- Work row W-1069: verified and by what, or the wait and how to be verified. -->
        <Card as="section" class="res-gap-end" :title="t('c_civic.residency.ver_title')">
            <p v-if="verification.at_once && !verification.verified">{{ panel === 'verified' ? t('c_civic.residency.ver_confirmed') : t('c_civic.residency.ver_declared') }}</p>
            <p v-else-if="verification.verified">{{ verifiedLine }} {{ t('c_civic.residency.ver_at_once') }}</p>
            <p v-else-if="panel === 'verified'">{{ t('c_civic.residency.ver_confirmed') }}</p>
            <template v-else>
                <p>{{ t('c_civic.residency.ver_waiting', { days: waitDays }) }}</p>
                <p class="civ-note res-gap-s">{{ howToVerify }}</p>
                <p v-if="verification.vouch_path && hasClaim" class="civ-note res-gap-s">
                    {{ t('c_civic.residency.ver_vouchers', { n: verification.vouchers, needed: verification.vouchers_required }) }}
                </p>
            </template>
            <!-- Work row W-1085: who can see a home that waits for confirmation. -->
            <p v-if="panel !== 'verified'" data-pending-home-seen class="civ-note res-gap-s">
                {{ verification.vouch_path ? t('c_civic.residency.seen_by_verified') : t('c_civic.residency.seen_by_nobody') }}
            </p>
            <p class="civ-note res-gap-s">{{ t('c_civic.residency.ver_right') }}</p>
        </Card>

        <!-- Work row W-1069: a verified resident vouches for a person who claims a home in the same place. -->
        <Card v-if="neighbours.length" as="section" class="res-gap-end" :title="t('c_civic.residency.vouch_title')">
            <p class="civ-note">{{ t('c_civic.residency.vouch_intro') }}</p>
            <p class="civ-note res-gap-s">{{ t('c_civic.residency.seen_by_verified') }}</p>
            <ul class="vouch-list res-gap-s">
                <li v-for="n in neighbours" :key="n.id" class="vouch-row">
                    <span class="vouch-who">
                        <strong>{{ n.name }}</strong>
                        <span class="civ-note">{{ n.place }} · {{ t('c_civic.residency.ver_vouchers', { n: n.vouchers, needed: n.vouchers_required }) }}</span>
                    </span>
                    <Btn v-if="n.vouched" variant="secondary" size="sm" :disabled="vouchForm.processing" @click="vouchFor(n, true)">{{ t('c_civic.residency.vouch_take_back') }}</Btn>
                    <Btn v-else variant="primary" size="sm" icon="check" :disabled="vouchForm.processing" @click="vouchFor(n)">{{ t('c_civic.residency.vouch_button') }}</Btn>
                </li>
            </ul>
        </Card>

        <!-- ═══════════════════ The one question for the current state ═══════════════════ -->

        <!-- Monitoring: show you live there -->
        <Card v-if="panel === 'locked'" as="section" class="hero" :eyebrow="t('c_civic.residency.eyebrow_step2', 'Step 2 of 2')">
            <template #title>
                <h2>{{ t('c_civic.residency.locked_h2', { home: homeName }) }}</h2>
            </template>
            <ThresholdMeter
                :value="qualifyingDays"
                :max="thresholdDays"
                :threshold="thresholdDays"
                :label="t('c_civic.residency.days_checked_label', 'Days checked in from home')"
            >
                {{ t('c_civic.residency.days_checked_meter', { done: qualifyingDays, threshold: thresholdDays }) }}
                <template #note>{{ t('c_civic.residency.checkin_note', { home: homeName }) }}</template>
            </ThresholdMeter>
            <p class="res-gap">
                {{ t('c_civic.residency.checkin_body', { days: thresholdDays }) }}
            </p>
            <div class="civ-actions res-gap">
                <Btn variant="primary" icon="map-pin" :disabled="locating || pingForm.processing" @click="pingHere">
                    {{ locating ? t('c_civic.residency.finding_you', 'Finding you…') : pingForm.processing ? t('c_civic.residency.recording', 'Recording…') : t('c_civic.residency.check_in_here', 'Check in from here') }}
                </Btn>
                <Btn variant="ghost" size="sm" :pressed="showManualCoords" @click="showManualCoords = !showManualCoords">
                    {{ t('c_civic.residency.enter_coords', 'Enter coordinates instead') }}
                </Btn>
            </div>
            <p v-if="geoError" class="field-error res-gap-s" role="alert">{{ geoError }}</p>
            <form v-if="showManualCoords" novalidate class="res-gap" @submit.prevent="submitPing">
                <div class="civ-actions res-coords">
                    <Field :label="t('c_civic.residency.latitude', 'Latitude')" :error="pingForm.errors.latitude">
                        <template #control="{ id }">
                            <input :id="id" v-model="pingForm.latitude" class="field-input res-coord" type="text" inputmode="decimal" />
                        </template>
                    </Field>
                    <Field :label="t('c_civic.residency.longitude', 'Longitude')" :error="pingForm.errors.longitude">
                        <template #control="{ id }">
                            <input :id="id" v-model="pingForm.longitude" class="field-input res-coord" type="text" inputmode="decimal" />
                        </template>
                    </Field>
                    <Btn type="submit" variant="secondary" :disabled="pingForm.processing">{{ t('c_civic.residency.record_checkin', 'Record check-in') }}</Btn>
                </div>
            </form>
            <p class="civ-note res-gap">
                {{ t('c_civic.residency.wrong_place', 'Wrong place?') }}
                <button type="button" class="link-btn" @click="openDeclare">{{ t('c_civic.residency.change_home', 'Change my home') }}</button>
            </p>
        </Card>

        <!-- Threshold met: is this your home? -->
        <Card v-else-if="panel === 'pending_confirmation'" as="section" class="hero" :eyebrow="t('c_civic.residency.eyebrow_last', 'Last step')">
            <template #title>
                <h2>{{ t('c_civic.residency.confirm_h2', { home: homeName }) }}</h2>
            </template>
            <p>
                <template v-if="isInstant">{{ t('c_civic.residency.declared_instant', { home: homeName }) }}</template>
                <template v-else>{{ t('c_civic.residency.checked_in', { home: homeName, days: qualifyingDays, count: qualifyingDays }) }}</template>
                {{ t('c_civic.residency.confirm_belong', 'Confirm and you belong to every place that contains it.') }}
            </p>
            <div class="civ-actions res-gap">
                <Btn variant="primary" icon="check" :disabled="confirmForm.processing" @click="submitConfirm">
                    {{ confirmForm.processing ? t('c_civic.residency.confirming', 'Confirming…') : t('c_civic.residency.yes_home', 'Yes, this is my home') }}
                </Btn>
                <Btn variant="secondary" @click="openDeclare">{{ t('c_civic.residency.no_change_home', 'No, change my home') }}</Btn>
            </div>
        </Card>

        <!-- Verified: you live in X -->
        <Card v-else-if="panel === 'verified'" as="section" class="hero" :eyebrow="t('c_civic.residency.eyebrow_confirmed', 'Confirmed')">
            <template #title>
                <h2>{{ t('c_civic.residency.verified_h2', { home: homeName }) }}</h2>
            </template>
            <div
                ref="mapEl"
                class="boundary-map"
                role="region"
                :aria-label="t('c_civic.residency.map_of', { home: homeName })"
            ></div>
            <p class="res-gap">
                {{ t('c_civic.residency.belong_count_n', { count: associations.length }, associations.length) }}
            </p>
            <div class="civ-actions res-gap-s">
                <AdmChip
                    v-for="assoc in associations"
                    :key="assoc.id"
                    :level="assoc.adm_level"
                    :label="assoc.name"
                />
            </div>
            <p class="civ-note res-gap">
                {{ t('c_civic.residency.moved', 'Moved?') }}
                <button type="button" class="link-btn" @click="openDeclare">{{ t('c_civic.residency.change_home', 'Change my home') }}</button>
            </p>
        </Card>

        <!-- ═══════════════════ Declare / change my home (F-IND-003) ═══════════════════ -->
        <div v-if="declareVisible" ref="declareCardEl">
            <Card as="section" class="hero" :eyebrow="isUndeclared ? (isInstant ? t('c_civic.residency.eyebrow_one_step', 'One step') : t('c_civic.residency.eyebrow_step1', 'Step 1 of 2')) : t('c_civic.residency.change_home', 'Change my home')">
                <template #title>
                    <h2>{{ isUndeclared ? t('c_civic.residency.where_live', 'Where do you live?') : t('c_civic.residency.where_live_now', 'Where do you live now?') }}</h2>
                </template>
                <form novalidate @submit.prevent="submitDeclare">
                    <p>
                        {{ t('c_civic.residency.declare_body', 'Use your current location, or click your home on the map. Only the place you live in is recorded, never the exact point.') }}
                        <template v-if="!isUndeclared && !isInstant">
                            {{ t('c_civic.residency.change_restart', 'Changing your home starts the check-in days again inside the new place.') }}
                        </template>
                    </p>

                    <div class="civ-actions res-gap">
                        <Btn
                            type="button"
                            variant="primary"
                            icon="map-pin"
                            :disabled="geolocating || locatingPoint"
                            @click="useMyLocation"
                        >
                            {{ geolocating ? t('c_civic.residency.finding_you', 'Finding you…') : t('c_civic.residency.use_location', 'Use my current location') }}
                        </Btn>
                        <span class="gloss">{{ t('c_civic.residency.or_click_map', 'or click your home on the map') }}</span>
                    </div>

                    <form v-if="addressLookup" class="stack res-gap-end" @submit.prevent="findAddress">
                        <label for="residency-address">{{ t('c_civic.residency.address_label', 'Or type your address') }}</label>
                        <div class="cluster">
                            <input id="residency-address" v-model="address" class="field-input" name="address" autocomplete="street-address" minlength="4" maxlength="200" required />
                            <Btn type="submit" variant="secondary" :disabled="addressBusy">{{ addressBusy ? t('c_civic.residency.address_checking', 'Checking…') : t('c_civic.residency.address_check', 'Check address') }}</Btn>
                        </div>
                        <span class="gloss">{{ t('c_civic.residency.address_privacy', 'The address is sent to the lookup service this node uses. It is not stored here. Only the point is kept.') }}</span>
                        <ul v-if="addressMatches.length">
                            <li v-for="(m, i) in addressMatches" :key="i"><button type="button" class="btn btn--secondary" @click="chooseAddress(m)">{{ m.label }}</button></li>
                        </ul>
                        <p v-if="addressError" class="field-error" role="alert">{{ addressError }}</p>
                    </form>

                    <div class="map-wrap res-gap-end">
                        <div ref="pickerEl" class="boundary-map" role="region" :aria-label="t('c_civic.residency.map_click', 'Map: click where you live')"></div>
                        <p v-if="basemapMissing" class="map-note">
                            {{ t('c_civic.residency.no_tiles', 'No map tiles are loaded on this box. Use your current location or search by name below.') }}
                        </p>
                    </div>

                    <p v-if="locatingPoint" class="gloss" role="status">{{ t('c_civic.residency.finding_point', 'Finding the place at that point…') }}</p>
                    <p v-if="locateError" class="field-error" role="alert">{{ locateError }}</p>

                    <div v-if="located" class="locate-preview" role="status">
                        <p class="cc-small">
                            {{ t('c_civic.residency.home_is_in', 'Your home is in') }} <strong>{{ located.jurisdiction.name }}</strong>{{ t('c_civic.residency.sits_inside', '. It sits inside:') }}
                        </p>
                        <div class="cluster">
                            <template v-for="(level, i) in located.chain" :key="level.id">
                                <span v-if="i > 0" aria-hidden="true">→</span>
                                <AdmChip :level="level.adm_level" :label="level.name" />
                            </template>
                        </div>
                    </div>
                    <p v-else-if="selected" class="locate-preview" role="status">
                        {{ t('c_civic.residency.your_home', 'Your home:') }}
                        <AdmChip :level="selected.adm_level" :label="selected.name" />
                        <span v-if="selected.parent_name" class="citation"> {{ t('c_civic.residency.in_parent', { parent: selected.parent_name }) }}</span>
                    </p>

                    <details class="search-collapse res-gap-end">
                        <summary>{{ t('c_civic.residency.search_by_name', 'Search by place name instead') }}</summary>
                        <Field
                            :label="t('c_civic.residency.place_name', 'Place name')"
                            :hint="t('c_civic.residency.place_name_hint', 'Type the name of the town, county, region or country you live in. Street addresses are not searched.')"
                            :error="declareForm.errors.jurisdiction_id"
                        >
                            <template #control="{ id, invalid, describedBy }">
                                <input
                                    :id="id"
                                    v-model="search"
                                    class="field-input"
                                    type="search"
                                    :placeholder="t('c_civic.residency.place_name_placeholder', 'e.g. Anne Arundel, New York, Serravalle')"
                                    autocomplete="off"
                                    :aria-invalid="invalid ? 'true' : undefined"
                                    :aria-describedby="describedBy"
                                />
                            </template>
                        </Field>
                        <p v-if="searching" class="gloss" role="status">{{ t('c_civic.residency.searching', 'Searching…') }}</p>
                        <ul v-if="results.length" class="search-results" role="listbox" :aria-label="t('c_civic.residency.matching_places', 'Matching places')">
                            <li v-for="result in results" :key="result.id">
                                <button type="button" class="search-result" role="option" aria-selected="false" @click="pick(result)">
                                    <AdmChip :level="result.adm_level" :label="result.name" />
                                    <span class="citation">
                                        {{ result.parent_name ? t('c_civic.residency.in_parent', { parent: result.parent_name }) : '' }}
                                    </span>
                                </button>
                            </li>
                        </ul>
                    </details>

                    <p v-if="declareForm.errors.jurisdiction_id && !located && !selected" class="field-error">
                        {{ t('c_civic.residency.choose_first', 'Choose the place you live in first.') }}
                    </p>

                    <div class="field" :class="{ 'field--invalid': declareForm.errors.ping_consent }">
                        <CheckboxField v-model="declareForm.ping_consent" name="ping_consent">
                            <template v-if="isInstant">
                                {{ t('c_civic.residency.consent_instant', 'I confirm this is where I live. My location is private and is used only to place me here.') }}
                            </template>
                            <template v-else>
                                {{ t('c_civic.residency.consent_monitored', { days: thresholdDays }) }}
                            </template>
                        </CheckboxField>
                        <span v-if="declareForm.errors.ping_consent" class="field-error">
                            {{ t('c_civic.residency.tick_box', 'Please tick the box to continue.') }}
                        </span>
                    </div>

                    <div class="civ-actions res-gap">
                        <Btn type="submit" variant="primary" icon="check" :disabled="declareForm.processing || !declareForm.jurisdiction_id">
                            {{ declareForm.processing ? t('c_civic.residency.saving', 'Saving…') : isInstant ? t('c_civic.residency.confirm_my_home', 'Confirm my home') : (isUndeclared ? t('c_civic.residency.declare_my_home', 'Declare my home') : t('c_civic.residency.change_home', 'Change my home')) }}
                        </Btn>
                        <Btn v-if="!isUndeclared" type="button" variant="ghost" @click="showDeclare = false">{{ t('c_civic.residency.keep_current', 'Keep my current home') }}</Btn>
                    </div>
                    <p class="civ-note res-gap-s">
                        <template v-if="isInstant">{{ t('c_civic.residency.instant_note', 'You are confirmed the moment you declare.') }}</template>
                        <template v-else>{{ t('c_civic.residency.monitored_note', { days: thresholdDays }) }}</template>
                    </p>
                </form>
            </Card>
        </div>

        <!-- Lane GF5-B: declare a home with a guide, or practise it on a sample town. -->
        <FlowLaunchCards surface="civic.residency" />

        <!-- ═══════════════════ How this works (the fine print) ═══════════════════ -->
        <details class="more">
            <summary>{{ t('c_civic.residency.how_works_summary', 'How this works, and the fine print') }}</summary>
            <Card as="section" :title="t('c_civic.residency.claim_title', 'Your residency claim')">
                <CivicSteps :steps="claimSteps" :current="claimCurrent" :finished="claim?.status === 'active'" :stopped="['superseded', 'lapsed'].includes(claim?.status)" :label="t('c_civic_frame.res_steps_label')" />
                <p v-if="hasClaim" class="civ-note res-gap-s">
                    {{ t('c_civic.residency.declared_label', 'Declared:') }}
                    <AdmChip :level="claim.jurisdiction?.adm_level ?? 0" :label="claim.jurisdiction?.name ?? noneWord()" />
                    · {{ claim.declared_at ? localeFmt.date(new Date(claim.declared_at)) : noneWord() }}
                </p>
                <p class="res-gap">
                    <AmendableSetting
                        :value="isInstant ? t('c_civic.residency.instant_value', 'instant') : t('c_civic.residency.days_value', { days: thresholdDays })"
                        setting-key="residency_confirmation_days"
                    />
                </p>
                <p class="civ-note res-gap">{{ t('c_civic_frame.res_fine_print') }}</p>
                <Banner tone="info" class="res-gap" :title="t('c_civic.residency.privacy_title', 'Check-ins are private.')">
                    {{ t('c_civic.residency.privacy_body', 'Locations are encrypted at rest, never shown to anyone, and deleted once you are confirmed. Only the number of days is ever visible.') }}
                </Banner>
            </Card>
        </details>

        <!-- ═══════════════════ Developer tools (local builds only) ═══════════════════ -->
        <details v-if="isDev" class="more">
            <summary>{{ t('c_civic.residency.dev_summary', 'Developer tools (local only)') }}</summary>
            <Card as="section" :title="t('c_civic.residency.dev_title', 'Shortcuts through the real engine')">
                <div class="cluster">
                    <Btn variant="gold" size="sm" icon="map-pin" :disabled="!devGrantTarget || granting" @click="devGrant">
                        {{ granting ? t('c_civic.residency.granting', 'Granting…') : t('c_civic.residency.grant_instantly', 'Grant residency instantly') }}
                    </Btn>
                    <span class="citation">
                        {{ t('c_civic_frame.res_grant_targets', { name: devGrantTarget?.name ?? noneWord() }) }}
                    </span>
                </div>
                <p v-if="grantResult" class="civ-note res-gap-s" role="status">{{ grantResult }}</p>
                <div class="civ-actions res-gap">
                    <Btn variant="gold" size="sm" icon="clock" :disabled="!hasClaim || isInstant || simulating" @click="simulate(30)">
                        {{ simulating ? t('c_civic.residency.simulating', 'Simulating…') : t('c_civic.residency.simulate_30', 'Simulate 30 days of check-ins') }}
                    </Btn>
                    <span class="civ-note">{{ t('c_civic_frame.res_simulate_note') }}</span>
                </div>
                <p v-if="simulateResult" class="civ-note res-gap-s" role="status">{{ simulateResult }}</p>
            </Card>
        </details>
    </CivicPage>
</template>

<style scoped>
.res-gap { margin-block-start: var(--space-3); }
.res-gap-s { margin-block-start: var(--space-2); }
.res-gap-end { margin-block-end: var(--space-3); }
.res-coords { align-items: flex-end; }
.res-coord { inline-size: 9rem; }
.vouch-list { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--space-2); }
.vouch-row { display: flex; align-items: center; justify-content: space-between; gap: var(--space-3); flex-wrap: wrap; }
.vouch-who { display: grid; gap: var(--space-1); min-inline-size: 0; }
.hero :deep(h2) {
    font-size: var(--text-2xl);
    line-height: var(--lh-2xl);
    text-wrap: balance;
}

.boundary-map {
    inline-size: 100%;
    block-size: 18rem;
    border-radius: var(--radius-md, 8px);
    background: var(--gov-surface-2);
    overflow: hidden;
}

.map-wrap {
    position: relative;
}

.map-note {
    position: absolute;
    inset-block-end: var(--space-2);
    inset-inline: var(--space-2);
    margin: 0;
    padding: var(--space-2) var(--space-3);
    border-radius: var(--radius-md, 8px);
    background: var(--gov-surface);
    border: 1px solid var(--gov-border);
    font-size: var(--text-sm);
    pointer-events: none;
    z-index: 500;
}

.locate-preview {
    margin-block-end: var(--space-3);
    padding: var(--space-2) var(--space-3);
    border: 1px solid var(--gov-border);
    border-radius: var(--radius-md, 8px);
    background: var(--gov-surface-2);
}

.link-btn {
    background: none;
    border: 0;
    padding: 0;
    font: inherit;
    color: var(--gov-link, inherit);
    text-decoration: underline;
    cursor: pointer;
}

.more {
    margin-block-start: var(--space-4);
}

.more > summary {
    cursor: pointer;
    color: var(--gov-link, inherit);
    margin-block-end: var(--space-2);
}

.search-collapse > summary {
    cursor: pointer;
    color: var(--gov-link, inherit);
    margin-block-end: var(--space-2);
}

.search-results {
    list-style: none;
    margin: 0 0 var(--space-3);
    padding: 0;
    border: 1px solid var(--gov-border);
    border-radius: var(--radius-md, 8px);
    max-block-size: 16rem;
    overflow-y: auto;
}

.search-result {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: var(--space-1);
    inline-size: 100%;
    padding: var(--space-2) var(--space-3);
    background: transparent;
    border: 0;
    border-block-end: 1px solid var(--gov-border);
    cursor: pointer;
    text-align: start;
    font: inherit;
    color: inherit;
}

.search-results li:last-child .search-result {
    border-block-end: 0;
}

.search-result:hover,
.search-result:focus-visible {
    background: var(--gov-surface-2);
}
</style>
