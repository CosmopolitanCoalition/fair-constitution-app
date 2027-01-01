<script setup>
/**
 * Map/NodesMap - W-1116. The linked boxes on a map, each one with the area or the square its owner
 * chose and with how it stands now. Nothing is a pin. The line, the mark and the word tell the state,
 * not the colour alone. A box that shows no place is in the list under the map only.
 *
 * It reads the shapes of the areas and nothing else, and it changes nothing.
 */
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import StatusChip from '@/Components/Mesh/StatusChip.vue';
import { attachMapRemote, mapRemoteWords } from '@/lib/mapRemote.js';
import { nameZoomButtons } from '@/lib/mapWords.js';
import { addProtomapsBasemap } from '@/lib/protomapsBasemap.js';
import { inLanes, MAX_SHAPES, shapeZoom } from '@/lib/mapEntries.js';
import { boxesOnMap, statusKey, statusLook } from '@/lib/meshStatus.js';
import { listText } from '@/lib/listText.js';
import { distanceShown, isImperial } from '@/lib/units.js';

const props = defineProps({ /** The view of the mesh page: here and nodes. */ state: { type: Object, required: true } });
const { t } = useI18n();
const el = ref(null);
const boxes = computed(() => boxesOnMap(props.state));
const noShape = reactive({});
const title = (g) => (g.place ? t('c_personal.mpl_area', { place: g.place.name }) : (isImperial() ? t('c_personal.mpl_square_mi', { n: distanceShown(g.square.km) }) : t('c_personal.mpl_square', { km: g.square.km })));

let L = null, map = null, remoteOff = null, gone = false, run = 0, fitted = false;
const layers = new Map(); // group key => its shape on the map
const shapes = new Map(); // place id => the shape the server gave, or null

function style(g) {
    const look = statusLook(g.status);
    const color = getComputedStyle(document.documentElement).getPropertyValue(look.token).trim() || 'currentColor';
    return { color, fillColor: color, weight: 3, fillOpacity: 0.25, dashArray: look.dash };
}
/* The words on the shape. An element and not a string: the name of a box is text of another person. */
function words(g) {
    const e = document.createElement('span');
    e.dir = 'auto';
    e.textContent = listText(g.boxes.map((b) => `${b.name}: ${t(statusKey(b.status))}`));
    return e;
}
async function shapeOf(place) {
    if (!shapes.has(place.id)) {
        const r = await fetch(`/api/jurisdictions/${encodeURIComponent(place.id)}/self.geojson?zoom=${shapeZoom(0)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!r.ok && r.status !== 404) return undefined; // asked again with the next answer of the page
        const shape = r.ok ? await r.json() : null;
        shapes.set(place.id, shape?.features?.length ? shape : null);
    }
    return shapes.get(place.id);
}
async function draw() {
    if (!map || gone) return;
    const me = ++run;
    const groups = boxes.value.groups;
    const keys = new Set(groups.map((g) => g.key));
    for (const [key, layer] of layers) if (!keys.has(key)) { layer.remove(); layers.delete(key); }
    await inLanes(groups.slice(0, MAX_SHAPES), 4, async (g) => {
        let layer = layers.get(g.key);
        if (!layer) {
            const shape = g.square ? null : await shapeOf(g.place);
            if (me !== run || gone || shape === undefined) return;
            noShape[g.key] = !g.square && shape === null;
            if (noShape[g.key]) return;
            const b = g.square?.bounds;
            layer = b ? L.rectangle([[b.south, b.west], [b.north, b.east]], style(g)) : L.geoJSON(shape, { style: style(g) });
            layers.set(g.key, layer.addTo(map));
        }
        layer.setStyle(style(g));
        layer.unbindTooltip();
        layer.bindTooltip(words(g), { sticky: true });
    });
    if (me === run && !gone && !fitted && layers.size) { fitted = true; fitAll(); }
}
function fitAll() {
    const all = [...layers.values()].map((l) => l.getBounds());
    const box = [[Math.min(...all.map((b) => b.getSouth())), Math.min(...all.map((b) => b.getWest()))], [Math.max(...all.map((b) => b.getNorth())), Math.max(...all.map((b) => b.getEast()))]];
    map.fitBounds(box, { padding: [24, 24], maxZoom: 10 });
}
function show(g) {
    const layer = layers.get(g.key);
    if (layer) { map.fitBounds(layer.getBounds(), { padding: [32, 32], maxZoom: 12 }); el.value?.scrollIntoView({ block: 'nearest' }); }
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
    draw();
});
watch(boxes, draw);
onBeforeUnmount(() => { gone = true; remoteOff?.(); map?.remove(); map = null; });
</script>

<template>
    <div class="nodes-map">
        <div v-show="boxes.groups.length" ref="el" class="nodes-map-box" role="region" :aria-label="t('c_personal.mst_map_label')"></div>
        <p v-if="!boxes.groups.length" class="frame-row-s">{{ t('c_personal.mst_map_none') }}</p>
        <ul class="frame-list" :aria-label="t('c_personal.mst_map_list')">
            <li v-for="g in boxes.groups" :key="g.key" class="frame-row nodes-map-row">
                <span class="frame-row-main">
                    <span class="frame-row-t" dir="auto">{{ title(g) }}</span>
                    <span v-for="b in g.boxes" :key="b.key" class="nodes-map-one"><span dir="auto">{{ b.name }}</span> <StatusChip :status="b.status" /></span>
                    <span v-if="noShape[g.key]" class="frame-row-s">{{ t('c_personal.mpl_no_shape') }}</span>
                </span>
                <Btn v-if="!noShape[g.key]" type="button" variant="secondary" size="sm" :aria-label="t('c_personal.mst_show_named', { place: title(g) })" @click="show(g)"><Icon name="map-pin" size="sm" /> {{ t('c_personal.mpl_show') }}</Btn>
            </li>
            <li v-if="boxes.hidden.length" class="frame-row nodes-map-row">
                <span class="frame-row-main">
                    <span class="frame-row-t">{{ t('c_personal.mst_no_place') }}</span>
                    <span v-for="b in boxes.hidden" :key="b.key" class="nodes-map-one"><span dir="auto">{{ b.name }}</span> <StatusChip :status="b.status" /></span>
                </span>
            </li>
        </ul>
    </div>
</template>

<style scoped>
.nodes-map { display: grid; gap: var(--space-3); min-inline-size: 0; }
.nodes-map-box { inline-size: 100%; block-size: clamp(14rem, 45vh, 34rem); border-radius: var(--radius-md); overflow: hidden; isolation: isolate; }
.nodes-map-row { flex-wrap: wrap; align-items: flex-start; gap: var(--space-2); }
.nodes-map-row .frame-row-main { display: grid; justify-items: start; gap: var(--space-1); flex: 1 1 14rem; min-inline-size: 0; overflow-wrap: anywhere; }
.nodes-map-one { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); }
</style>
