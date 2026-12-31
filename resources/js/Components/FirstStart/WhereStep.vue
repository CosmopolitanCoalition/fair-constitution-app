<script setup>
/**
 * FirstStart/WhereStep - the screen "Where is this box" (and "Add another place"). Four ways:
 * where the device is now (browser location, after the consent text), a typed address or place
 * name, coordinates, or "on the move" (first place only). The person types the label.
 * Reads only: POST /first-start/where/search and /first-start/where/locate. PlacesStep saves.
 *
 * Props
 *   first         true for "Where is this box" (offers "on the move" and Skip), false for another place
 *   initialLabel  the label to start with ('' gives "Home" for the first place)
 * Emits
 *   done    { label, mode: 'current'|'address'|'coords'|'place'|'move', lat?, lng?, jurisdiction_id?,
 *             chain: [{ id, name, level, adm_level }] | null }
 *   done    { skipped: true }  (first place only)
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import ChoiceTiles from './ChoiceTiles.vue';
import PlaceCrumbs from './PlaceCrumbs.vue';
import { firstStartPost } from './firstStartApi.js';
import { boxScreen } from '@/lib/boxScreen.js';

const props = defineProps({
    first: { type: Boolean, default: true },
    initialLabel: { type: String, default: '' },
});
const emit = defineEmits(['done']);
const { t } = useI18n();

const label = ref(props.initialLabel || (props.first ? t('c_firststart.where_label_home') : ''));
const mode = ref(null);
const typed = ref('');
const panel = ref(null);
const lat = ref('');
const lng = ref('');
const matches = ref(null); // { source, points, places }
const picked = ref(null);
const found = ref(null); // { place, chain } plus the source fields
const zones = ref([]); // the clocks of the country, while the box does not know the time zone
const zone = ref(null);
const busy = ref(false);
const error = ref('');
const heading = ref(null);
const root = ref(null);

// A browser gives a location only to a secure page (https, or the box itself). On plain http it refuses with
// the code of a person who said no, so the page asks first and says the real cause.
const securePage = typeof window !== 'undefined' && window.isSecureContext === true;
const canLocate = securePage && !!navigator.geolocation;

// The browser of the box has no way to find a location (it needs an outside service with a key), so the box does not offer it.
const ownScreen = boxScreen() !== null;

const quickLabels = computed(() => ['home', 'work', 'second_home'].map((k) => t('c_firststart.where_label_' + k)));

const same = ref(null); // the place of the other box of this person: { label, jurisdiction_id, box }

const modes = computed(() => [
    same.value ? { value: 'same', title: t('c_firststart.where_mode_same', { box: same.value.box }), desc: same.value.label, icon: 'home' } : null,
    ownScreen ? null : { value: 'current', title: t('c_firststart.where_mode_current'), desc: t('c_firststart.where_mode_current_desc'), icon: 'map-pin' },
    { value: 'address', title: t('c_firststart.where_mode_address'), desc: t('c_firststart.where_mode_address_desc'), icon: 'search' },
    { value: 'coords', title: t('c_firststart.where_mode_coords'), desc: t('c_firststart.where_mode_coords_desc'), icon: 'globe' },
    props.first ? { value: 'move', title: t('c_firststart.where_mode_move'), desc: t('c_firststart.where_mode_move_desc'), icon: 'arrow-right' } : null,
].filter(Boolean));

const noLocation = computed(() => t(securePage ? 'c_firststart.where_geo_unavailable' : 'c_firststart.where_geo_insecure'));

// Without an address service the box searches place names only ('names'). With one, streets work too.
const noMatches = computed(() => t(matches.value?.source === 'names' ? 'c_firststart.where_no_matches_names' : 'c_firststart.where_no_matches'));

const matchOptions = computed(() => {
    if (!matches.value) return [];
    const points = matches.value.points.map((p, i) => ({ value: 'p' + i, title: p.label, icon: 'map-pin' }));
    const places = matches.value.places.map((p) => ({
        value: 'j' + p.id,
        title: p.name,
        desc: [t('c_firststart.level_' + p.level), p.within ? t('c_firststart.where_within', { place: p.within }) : null].filter(Boolean).join(' · '),
        icon: 'map',
    }));
    return [...points, ...places];
});

/* On a narrow screen the assistant line stands right above the title. While both hold the same words the line
 * hides there (first-start.css, data-fs-title-said). Any other line, such as "Pick one to go on.", shows. */
const titleSaid = ref(false);
let lineWatch = null;
function watchLine() {
    const line = root.value?.closest?.('.fs')?.querySelector?.('.fs-cap');
    if (!line) return;
    const read = () => { titleSaid.value = line.textContent.trim() === heading.value?.textContent.trim(); };
    read();
    if (typeof MutationObserver === 'undefined') return;
    lineWatch = new MutationObserver(read);
    lineWatch.observe(line, { subtree: true, childList: true, characterData: true });
}

onMounted(async () => {
    await nextTick(); heading.value?.focus(); watchLine();
    if (!props.first) return;
    try {
        same.value = (await firstStartPost('who/state', {}, t)).place ?? null;
        if (same.value && mode.value === null) { mode.value = 'same'; chooseMode(); }
    } catch { /* The person says the place then. */ }
});
onBeforeUnmount(() => lineWatch?.disconnect());

function chooseMode() {
    error.value = '';
    found.value = null;
    matches.value = null;
    picked.value = null;
    if (mode.value === 'same') {
        if (same.value.label) label.value = same.value.label;
        const id = same.value.jurisdiction_id;
        locate({ jurisdiction_id: id }, { mode: 'place', jurisdiction_id: id });
    }
    // The focus stays on the list, so the arrow keys still work there.
    nextTick(showPanel);
}

/** The field of the choice opens under the list. When it is not all in view, the chosen tile goes to the top of the stage. */
function showPanel() {
    const stage = root.value?.closest?.('.fs-stage');
    const tile = root.value?.querySelector?.('[data-tile][aria-checked="true"]');
    if (!stage || !tile || !panel.value) return;
    const s = stage.getBoundingClientRect();
    const p = panel.value.getBoundingClientRect();
    if (p.top >= s.top && p.bottom <= s.bottom) return;
    tile.scrollIntoView({ block: 'start' });
}

function fail(e) {
    error.value = e && e.message && e.message !== 'failed' ? e.message : t('c_firststart.error_generic');
}

async function locate(body, source) {
    busy.value = true;
    error.value = '';
    found.value = null;
    try {
        const out = await firstStartPost('where/locate', body, t);
        zones.value = props.first ? out.zones ?? [] : [];
        zone.value = zones.value.length === 1 ? zones.value[0].zone : null;
        found.value = { ...source, chain: out.chain, place: out.place };
    } catch (e) {
        if (e.status === 404) error.value = t('c_firststart.where_not_found');
        else fail(e);
    } finally {
        busy.value = false;
    }
}

function useDevice() {
    if (!canLocate) { error.value = noLocation.value; return; }
    busy.value = true;
    error.value = '';
    navigator.geolocation.getCurrentPosition(
        (pos) => {
            busy.value = false;
            const point = { lat: pos.coords.latitude, lng: pos.coords.longitude };
            locate(point, { mode: 'current', ...point });
        },
        (err) => {
            busy.value = false;
            error.value = err && err.code === 1 ? t('c_firststart.where_geo_denied') : t('c_firststart.where_geo_unavailable');
        },
        { enableHighAccuracy: false, timeout: 15000, maximumAge: 60000 },
    );
}

async function search() {
    if (typed.value.trim().length < 2) return;
    busy.value = true;
    error.value = '';
    matches.value = null;
    found.value = null;
    try {
        matches.value = await firstStartPost('where/search', { q: typed.value.trim() }, t);
    } catch (e) {
        fail(e);
    } finally {
        busy.value = false;
    }
}

function pickMatch(value) {
    if (value.startsWith('p')) {
        const p = matches.value.points[Number(value.slice(1))];
        locate({ lat: p.lat, lng: p.lng }, { mode: 'address', lat: p.lat, lng: p.lng });
    } else {
        const id = value.slice(1);
        locate({ jurisdiction_id: id }, { mode: 'place', jurisdiction_id: id });
    }
}

function checkCoords() {
    const a = Number.parseFloat(lat.value);
    const b = Number.parseFloat(lng.value);
    if (!Number.isFinite(a) || !Number.isFinite(b) || Math.abs(a) > 90 || Math.abs(b) > 180) {
        error.value = t('c_firststart.where_coords_need');
        return;
    }
    locate({ lat: a, lng: b }, { mode: 'coords', lat: a, lng: b });
}

function finish() {
    if (!label.value.trim()) { error.value = t('c_firststart.where_label_need'); return; }
    if (mode.value === 'move') {
        emit('done', { label: label.value.trim(), mode: 'move', chain: null });
        return;
    }
    if (!found.value) return;
    const { place, ...rest } = found.value;
    emit('done', { ...rest, label: label.value.trim(), jurisdiction_id: rest.jurisdiction_id ?? place?.id ?? null, ...(zone.value ? { timezone: zone.value } : {}) });
}

const zoneOptions = computed(() => zones.value.map((z) => ({ value: z.zone, title: z.time, desc: z.city, icon: 'globe' })));
const needsZone = computed(() => !!found.value && zones.value.length > 1 && !zone.value);

const inputClass = 'min-h-14 text-xl rounded-xl border-2 border-gov-border bg-gov-surface text-gov-fg px-4 focus:outline-none focus-visible:ring-4 focus-visible:ring-gov-primary';
</script>

<template>
    <form ref="root" class="fs-where max-w-2xl mx-auto w-full grid gap-6" :data-fs-title-said="titleSaid ? '' : undefined" @submit.prevent="finish">
        <h1 ref="heading" tabindex="-1" class="text-3xl font-semibold text-gov-fg">
            {{ first ? t('c_firststart.where_title_first') : t('c_firststart.where_title_more') }}
        </h1>
        <p v-if="first" class="text-lg text-gov-fg-muted">{{ t('c_firststart.where_intro_own') }}</p>

        <label class="grid gap-2">
            <span class="text-lg text-gov-fg">{{ t('c_firststart.where_label_label') }}</span>
            <input v-model="label" type="text" maxlength="60" autocomplete="off" :class="inputClass">
        </label>
        <div class="flex flex-wrap gap-2">
            <button v-for="q in quickLabels" :key="q" type="button" class="btn min-h-12"
                :aria-pressed="label === q ? 'true' : 'false'" @click="label = q">{{ q }}</button>
        </div>

        <ChoiceTiles v-model="mode" :options="modes" :label="t('c_firststart.where_modes_label')" @choose="chooseMode" />

        <div v-if="error" role="alert" class="text-status-danger text-lg">{{ error }}</div>

        <!-- Where the device is now -->
        <div ref="panel" v-if="mode === 'current'" class="grid gap-4">
            <template v-if="canLocate">
                <p class="text-gov-fg-muted">{{ t('c_firststart.where_consent') }}</p>
                <button type="button" class="btn btn--primary min-h-14 text-lg" :disabled="busy" @click="useDevice">
                    {{ busy ? t('c_firststart.where_locating') : t('c_firststart.where_locate_button') }}
                </button>
            </template>
            <p v-else data-where-no-location role="status" class="text-lg text-gov-fg">{{ noLocation }}</p>
        </div>

        <!-- A typed address or place name -->
        <div ref="panel" v-else-if="mode === 'address'" class="grid gap-4">
            <label class="grid gap-2">
                <span class="text-lg text-gov-fg">{{ t('c_firststart.where_address_label') }}</span>
                <input v-model="typed" type="text" maxlength="200" autocomplete="street-address" :class="inputClass"
                    @keydown.enter.prevent="search">
                <small class="text-gov-fg-muted">{{ t('c_firststart.where_address_hint') }}</small>
            </label>
            <button type="button" class="btn min-h-14 text-lg" :disabled="busy || typed.trim().length < 2" @click="search">
                {{ busy ? t('c_firststart.where_searching') : t('c_firststart.where_search_button') }}
            </button>
            <p v-if="matches && !matchOptions.length" role="status" class="text-gov-fg-muted">{{ noMatches }}</p>
            <ChoiceTiles v-if="matchOptions.length" v-model="picked" :options="matchOptions"
                :label="t('c_firststart.where_matches_label')" @choose="pickMatch" />
        </div>

        <!-- Coordinates -->
        <div ref="panel" v-else-if="mode === 'coords'" class="grid gap-4">
            <div class="grid grid-cols-2 gap-3">
                <label class="grid gap-2 min-w-0">
                    <span class="text-lg text-gov-fg">{{ t('c_firststart.where_lat_label') }}</span>
                    <input v-model="lat" type="text" inputmode="decimal" autocomplete="off" class="w-full min-w-0" :class="inputClass">
                </label>
                <label class="grid gap-2 min-w-0">
                    <span class="text-lg text-gov-fg">{{ t('c_firststart.where_lng_label') }}</span>
                    <input v-model="lng" type="text" inputmode="decimal" autocomplete="off" class="w-full min-w-0" :class="inputClass">
                </label>
            </div>
            <button type="button" class="btn min-h-14 text-lg" :disabled="busy" @click="checkCoords">{{ t('c_firststart.where_check_button') }}</button>
        </div>

        <!-- On the move -->
        <p ref="panel" v-else-if="mode === 'move'" class="text-lg text-gov-fg-muted">{{ t('c_firststart.where_move_note') }}</p>

        <div v-if="found" class="grid gap-3 rounded-xl border-2 border-gov-border bg-gov-surface p-4" role="status">
            <PlaceCrumbs :chain="found.chain" :label="label" />
        </div>

        <div v-if="found && zones.length > 1" class="grid gap-3" data-where-zone>
            <h2 class="text-xl font-semibold text-gov-fg">{{ t('c_firststart.where_zone_title') }}</h2>
            <ChoiceTiles v-model="zone" :options="zoneOptions" :label="t('c_firststart.where_zone_title')" />
        </div>

        <div class="flex flex-wrap gap-3">
            <button v-if="first" type="button" class="btn min-h-14 text-lg" @click="emit('done', { skipped: true })">{{ t('c_firststart.skip') }}</button>
            <button data-fs-next type="submit" class="btn btn--primary min-h-14 text-lg flex-1" :disabled="busy || needsZone || !(mode === 'move' || found)">
                {{ mode === 'move' ? t('c_firststart.continue') : t('c_firststart.where_use_place') }}
            </button>
        </div>
    </form>
</template>
