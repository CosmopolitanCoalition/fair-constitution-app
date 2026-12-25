/**
 * lib/mapWords - the words of the zoom buttons of a Leaflet map, in the language of the page.
 *
 * Leaflet writes "Zoom in" and "Zoom out" itself, in English. Every map page calls this once
 * after it makes its map.
 */
const BUTTONS = [
    ['.leaflet-control-zoom-in', 'places.map_zoom_in'],
    ['.leaflet-control-zoom-out', 'places.map_zoom_out'],
];

export function nameZoomButtons(map, t) {
    const box = map?.getContainer?.();
    for (const [part, key] of BUTTONS) {
        const button = box?.querySelector?.(part);
        if (!button) continue;
        button.setAttribute('title', t(key));
        button.setAttribute('aria-label', t(key));
    }
}
