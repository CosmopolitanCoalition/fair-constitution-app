<script setup>
/**
 * Map/PeopleMap — W-1116. The people, organizations and boxes that chose to show, on a map that
 * zooms. An area is shaded and its people are a list. A square is a square. Nothing is a pin.
 *
 * The page reads only the part in view, and reads it again when the map moves. The list under the
 * map holds the same entries as text, for a screen reader, a remote and a small screen. This
 * component changes nothing: a choice is made on the Map settings page.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { usePage } from '@inertiajs/vue3';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import MapEntryCard from '@/Components/Map/MapEntryCard.vue';
import { attachMapRemote, mapRemoteWords } from '@/lib/mapRemote.js';
import { nameZoomButtons } from '@/lib/mapWords.js';
import { distanceShown, isImperial } from '@/lib/units.js';
import { addProtomapsBasemap } from '@/lib/protomapsBasemap.js';
import { groupEntries, inLanes, KINDS, MAX_SHAPES, shapeZoom, viewUrl } from '@/lib/mapEntries.js';

const { t } = useI18n();
const ICONS = { node: 'globe', organization: 'building', person: 'users' };

const el = ref(null);
const entries = ref([]);
const more = ref(false);
const state = ref('loading'); // loading | ready | failed
const on = reactive({ node: true, organization: true, person: true });
const chosen = ref('');
const noShape = reactive({});
const groups = computed(() => groupEntries(entries.value, on));
const counts = computed(() => Object.fromEntries(KINDS.map((k) => [k, entries.value.filter((e) => e.type === k).length])));
const shown = computed(() => groups.value.reduce((n, g) => n + g.entries.length, 0));

let L = null, map = null, remoteOff = null, timer = null, asked = 0, drawn = 0, gone = false;
const layers = new Map(); // group key => the shape on the map
const shapes = new Map(); // place and detail => the shape the server gave, or null

/* Leaflet writes colours into the picture itself, where a token is not read. */
function style(group) {
    const token = group.square ? '--wong-vermil' : '--wong-skyblue';
    const color = getComputedStyle(document.documentElement).getPropertyValue(token).trim() || 'currentColor';
    const picked = chosen.value === group.key;
    return { color, fillColor: color, weight: picked ? 5 : 2, fillOpacity: picked ? 0.35 : 0.2 };
}

async function read() {
    if (!map || gone) return;
    const run = ++asked;
    state.value = 'loading';
    try {
        const r = await fetch(viewUrl(map.getBounds()), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!r.ok) throw new Error(String(r.status));
        const j = await r.json();
        if (run !== asked || gone) return;
        entries.value = Array.isArray(j.entries) ? j.entries : [];
        more.value = j.more === true;
        state.value = 'ready';
    } catch {
        // What was read before stays. An old answer never replaces a newer one.
        if (run === asked && !gone) state.value = 'failed';
    }
}
const later = () => { clearTimeout(timer); timer = setTimeout(read, 400); };

async function shapeOf(place) {
    const zoom = shapeZoom(map.getZoom());
    const key = place.id + ':' + zoom;
    if (!shapes.has(key)) {
        const r = await fetch(`/api/jurisdictions/${encodeURIComponent(place.id)}/self.geojson?zoom=${zoom}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        // 404: this box does not hold the place, which comes from another box. Any other answer is asked again later.
        if (!r.ok && r.status !== 404) return undefined;
        const shape = r.ok ? await r.json() : null;
        shapes.set(key, shape?.features?.length ? shape : null);
    }
    return { zoom, shape: shapes.get(key) };
}

async function draw() {
    if (!map) return;
    const run = ++drawn;
    const want = new Map(groups.value.map((g) => [g.key, g]));
    for (const [key, layer] of layers) if (!want.has(key)) { layer.remove(); layers.delete(key); }
    const put = (group, layer) => {
        layers.get(group.key)?.remove();
        layer.on('click', () => pick(group.key, true));
        layers.set(group.key, layer.addTo(map));
    };
    const areas = [];
    for (const g of groups.value) {
        if (g.square) {
            const b = g.square.bounds;
            if (!layers.has(g.key)) put(g, L.rectangle([[b.south, b.west], [b.north, b.east]], style(g)));
        } else if (layers.get(g.key)?.detail !== shapeZoom(map.getZoom()) && areas.length < MAX_SHAPES) areas.push(g);
    }
    await inLanes(areas, 4, async (g) => {
        const got = await shapeOf(g.place);
        if (run !== drawn || gone || got === undefined) return;
        noShape[g.key] = got.shape === null;
        if (got.shape === null) return;
        const layer = L.geoJSON(got.shape, { style: style(g) });
        layer.detail = got.zoom;
        put(g, layer);
    });
    if (run !== drawn || gone) return;
    // The smaller shape lies on top, so a town inside a shaded land can still be pressed.
    const size = (l) => { const b = l.getBounds(); return (b.getNorth() - b.getSouth()) * (b.getEast() - b.getWest()); };
    [...layers.values()].sort((a, b) => size(b) - size(a)).forEach((l) => l.bringToFront());
}

/** Choose one area or square. From the map the list opens at it; from the list the map goes to it. */
async function pick(key, fromMap = false) {
    chosen.value = key;
    if (fromMap) {
        await nextTick();
        const row = document.getElementById('people-map-' + key);
        if (row) { row.open = true; row.scrollIntoView({ block: 'nearest' }); }
        return;
    }
    const layer = layers.get(key);
    if (layer) { map.fitBounds(layer.getBounds(), { padding: [32, 32], maxZoom: 12 }); el.value?.scrollIntoView({ block: 'nearest' }); }
}

/* Going to a place by its name: the way around the map with no pointer. The search of places needs a
   sign-in, so a stranger gets the map and the list and no search that always finds nothing. */
const signedIn = computed(() => Boolean(usePage().props.auth?.user));
const query = ref(''), found = ref([]), searched = ref(false);
async function search() {
    const q = query.value.trim();
    searched.value = false; found.value = [];
    if (q.length < 2) return;
    try {
        const r = await fetch('/civic/jurisdictions/search?q=' + encodeURIComponent(q), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const j = await r.json();
        found.value = Array.isArray(j.results) ? j.results : [];
    } catch { found.value = []; }
    searched.value = true;
}
async function goTo(place) {
    found.value = []; searched.value = false;
    try {
        const got = await shapeOf(place);
        if (got?.shape && !gone) map.fitBounds(L.geoJSON(got.shape).getBounds(), { padding: [16, 16] });
        else state.value = 'failed';
    } catch { state.value = 'failed'; }
}

onMounted(async () => {
    L = (await import('leaflet')).default;
    await import('leaflet/dist/leaflet.css');
    if (gone || !el.value) return;
    map = L.map(el.value, { zoomControl: true, attributionControl: true, worldCopyJump: true, minZoom: 1 });
    nameZoomButtons(map, t);
    remoteOff = attachMapRemote(map, mapRemoteWords(t));
    map.attributionControl.setPrefix('<a href="https://leafletjs.com" target="_blank" rel="noopener">Leaflet</a>');
    map.attributionControl.addAttribution(t('c_civic.residency.attr_boundaries') + ' &copy; <a href="https://www.geoboundaries.org/" target="_blank" rel="noopener">geoBoundaries</a>');
    map.setView([20, 0], 2);
    addProtomapsBasemap(map);
    map.on('moveend', later);
    read();
});
watch(groups, draw);
watch(chosen, () => { for (const g of groups.value) layers.get(g.key)?.setStyle(style(g)); });
onBeforeUnmount(() => { gone = true; clearTimeout(timer); remoteOff?.(); map?.remove(); map = null; });

const title = (g) => (g.place ? t('c_personal.mpl_area', { place: g.place.name }) : (isImperial() ? t('c_personal.mpl_square_mi', { n: distanceShown(g.square.km) }) : t('c_personal.mpl_square', { km: g.square.km })));
</script>

<template>
    <div class="people-map">
        <div class="people-map-kinds" role="group" :aria-label="t('c_personal.mpl_kinds')">
            <Btn v-for="k in KINDS" :key="k" type="button" size="sm" :variant="on[k] ? 'primary' : 'secondary'" :aria-pressed="String(on[k])" @click="on[k] = !on[k]">
                <Icon :name="on[k] ? 'check' : ICONS[k]" size="sm" /> {{ t('c_personal.mpl_kind_' + k) }} ({{ counts[k] }})
            </Btn>
        </div>

        <form v-if="signedIn" class="people-map-find" role="search" @submit.prevent="search">
            <Field :label="t('c_personal.mpl_find')" :hint="t('c_personal.mpl_find_hint')">
                <template #control="{ id, describedBy }">
                    <input :id="id" v-model="query" class="field-input" type="search" autocomplete="off" :aria-describedby="describedBy" />
                </template>
            </Field>
            <Btn type="submit" variant="secondary" size="sm" :disabled="query.trim().length < 2">{{ t('c_personal.mpl_find_search') }}</Btn>
        </form>
        <p v-if="searched && !found.length" role="status" class="frame-row-s">{{ t('c_personal.mpl_find_none') }}</p>
        <ul v-if="found.length" class="frame-list" :aria-label="t('c_personal.mpl_find_results')">
            <li v-for="p in found" :key="p.id" class="frame-row">
                <span class="frame-row-main">
                    <span class="frame-row-t">{{ p.name }}</span>
                    <span v-if="p.parent_name" class="frame-row-s">{{ p.parent_name }}</span>
                </span>
                <span class="frame-row-end"><Btn type="button" variant="secondary" size="sm" @click="goTo(p)">{{ t('c_personal.mpl_find_go') }}</Btn></span>
            </li>
        </ul>

        <div ref="el" class="people-map-box" role="region" :aria-label="t('c_personal.mpl_map')"></div>

        <p role="status" class="frame-row-s">
            <template v-if="state === 'loading'">{{ t('c_personal.mpl_loading') }}</template>
            <template v-else-if="state === 'failed'">{{ t('c_personal.mpl_failed') }}</template>
            <template v-else-if="shown === 0">{{ t('c_personal.mpl_none') }}</template>
            <template v-else>{{ t('c_personal.mpl_count', { n: shown }) }} {{ more ? t('c_personal.mpl_more') : '' }}</template>
        </p>
        <Btn v-if="state === 'failed'" type="button" variant="secondary" size="sm" @click="read">{{ t('c_personal.mpl_again') }}</Btn>

        <section v-if="groups.length" class="people-map-list" :aria-label="t('c_personal.mpl_list')">
            <details v-for="g in groups" :id="'people-map-' + g.key" :key="g.key" class="people-map-group" :class="{ 'is-chosen': chosen === g.key }">
                <summary>
                    <span class="frame-row-t" dir="auto">{{ title(g) }}</span>
                    <span class="frame-row-s">{{ t('c_personal.mpl_here', { n: g.entries.length }) }}</span>
                </summary>
                <p v-if="noShape[g.key]" class="frame-row-s">{{ t('c_personal.mpl_no_shape') }}</p>
                <Btn v-else type="button" variant="secondary" size="sm" @click="pick(g.key)"><Icon name="map-pin" size="sm" /> {{ t('c_personal.mpl_show') }}</Btn>
                <MapEntryCard v-for="e in g.entries" :key="e.id" :entry="e" :title="t('c_personal.mpl_one_' + e.type)" :level="3" />
            </details>
        </section>
    </div>
</template>

<style scoped>
.people-map { display: grid; gap: var(--space-3); min-inline-size: 0; }
.people-map-kinds { display: flex; flex-wrap: wrap; gap: var(--space-2); }
.people-map-find { display: flex; flex-wrap: wrap; align-items: flex-end; gap: var(--space-2); }
.people-map-find > :first-child { flex: 1 1 16rem; min-inline-size: 0; }
.people-map-box { inline-size: 100%; block-size: clamp(16rem, 60vh, 44rem); border-radius: var(--radius-md); overflow: hidden; isolation: isolate; }
.people-map-list { display: grid; gap: var(--space-2); }
.people-map-group { border: 1px solid var(--gov-border); border-radius: var(--radius-md); padding-inline: var(--space-3); }
.people-map-group.is-chosen { border-color: var(--gov-link, currentColor); border-inline-start-width: 4px; }
.people-map-group[open] { padding-block-end: var(--space-3); }
.people-map-group summary { min-block-size: var(--target-min, 2.75rem); display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: var(--space-2); cursor: pointer; overflow-wrap: anywhere; }
.people-map-group summary::before { content: '+'; font-weight: 700; }
.people-map-group[open] summary::before { content: '\2212'; }
.people-map-group summary > :first-of-type { flex: 1 1 10rem; min-inline-size: 0; }
.people-map-group :deep(.map-entry) { margin-block-start: var(--space-2); }
</style>
