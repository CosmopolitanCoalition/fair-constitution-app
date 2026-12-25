<script setup>
/**
 * Map/MapShape — W-1116. A small map with the one shape a map choice shows: the area of a place, or
 * a square of the world grid. With `pick`, a click names a square: the emitted value is three whole
 * numbers (lib/mapSquare.js), never the clicked position.
 */
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { attachMapRemote, mapRemoteWords } from '@/lib/mapRemote';
import { nameZoomButtons } from '@/lib/mapWords.js';
import { addProtomapsBasemap } from '@/lib/protomapsBasemap';
import { squareAt } from '@/lib/mapSquare.js';

const props = defineProps({
    label: { type: String, required: true },
    /** The place whose area is drawn: { id, name }. */
    place: { type: Object, default: null },
    /** The square that is drawn: { bounds: { south, west, north, east } }. */
    square: { type: Object, default: null },
    pick: { type: Boolean, default: false },
});
const emit = defineEmits(['square']);
const { t } = useI18n();

const el = ref(null);
const failed = ref(false);
let L = null, map = null, remoteOff = null, area = null, box = null, asked = 0, gone = false;

/* Leaflet writes colours into the picture itself, where a token is not read, so each token is read
   when a shape is drawn. */
function style(token, rest) {
    const color = getComputedStyle(document.documentElement).getPropertyValue(token).trim() || 'currentColor';
    return { color, fillColor: color, ...rest };
}
const areaStyle = () => style('--wong-skyblue', { weight: 2, fillOpacity: 0.18 });
const squareStyle = () => style('--wong-vermil', { weight: 3, fillOpacity: 0.25 });

async function drawArea() {
    const run = ++asked;
    failed.value = false;
    if (!map) return;
    if (area) { area.remove(); area = null; }
    if (!props.place?.id) return;
    try {
        const r = await fetch(`/api/jurisdictions/${props.place.id}/self.geojson?zoom=8`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const shape = r.ok ? await r.json() : null;
        if (run !== asked || gone) return;
        if (!shape?.features?.length) { failed.value = true; return; }
        area = L.geoJSON(shape, { style: areaStyle(), interactive: false }).addTo(map);
        if (!props.square) map.fitBounds(area.getBounds(), { padding: [16, 16] });
    } catch { if (run === asked) failed.value = true; }
}
function drawSquare() {
    if (!map) return;
    if (box) { box.remove(); box = null; }
    const b = props.square?.bounds;
    if (!b) return;
    const corners = [[b.south, b.west], [b.north, b.east]];
    box = L.rectangle(corners, { ...squareStyle(), interactive: false }).addTo(map);
    // The first square sets the view. Later ones keep it, so a second click lands where it is aimed.
    if (!props.pick || !map.getBounds().contains(corners)) map.fitBounds(corners, { padding: [48, 48], maxZoom: 12 });
}

onMounted(async () => {
    L = (await import('leaflet')).default;
    await import('leaflet/dist/leaflet.css');
    if (gone || !el.value) return;
    // keyboard: false, as on the other small maps: the buttons beside the map do the same by key.
    map = L.map(el.value, { keyboard: false, zoomControl: true, attributionControl: true, worldCopyJump: true });
    nameZoomButtons(map, t);
    remoteOff = attachMapRemote(map, mapRemoteWords(t));
    map.attributionControl.setPrefix('<a href="https://leafletjs.com" target="_blank" rel="noopener">Leaflet</a>');
    map.attributionControl.addAttribution(t('c_civic.residency.attr_boundaries') + ' &copy; <a href="https://www.geoboundaries.org/" target="_blank" rel="noopener">geoBoundaries</a>');
    map.setView([20, 0], 2);
    addProtomapsBasemap(map);
    if (props.pick) map.on('click', (e) => emit('square', squareAt(e.latlng.lat, e.latlng.lng)));
    drawSquare();
    drawArea();
});
watch(() => props.place?.id, drawArea);
watch(() => props.square, drawSquare);
onBeforeUnmount(() => { gone = true; remoteOff?.(); map?.remove(); map = null; });
</script>

<template>
    <div class="map-shape">
        <div ref="el" class="map-shape-box" role="region" :aria-label="label"></div>
        <p v-if="failed" class="frame-row-s">{{ t('c_personal.mpc_shape_failed') }}</p>
    </div>
</template>

<style scoped>
.map-shape-box { inline-size: 100%; block-size: clamp(14rem, 45vh, 28rem); border-radius: var(--radius-md); overflow: hidden; isolation: isolate; }
</style>
