/* HOW A MAP OPENS AND HOW ITS NAMES STAND. Used by the boundary map and the two district maps.
   These change the view only: no shape, place or district is read or changed. */

/* The part of the world where people live, for a map of the whole planet. With both ice caps in the view the
   countries had half of the screen. */
export const WORLD_VIEW = Object.freeze([[-56, -170], [76, 180]]);

/* Half steps: with whole steps only, a place was drawn at up to half the size that fits. */
export const MAP_STEPS = Object.freeze({ zoomSnap: 0.5, zoomDelta: 1 });

/** The bounds to open on: the world view when the shapes go around the planet, else the shapes themselves. */
export function openingBounds(bounds) {
    if (!bounds?.isValid?.()) return null;
    return bounds.getEast() - bounds.getWest() > 300 ? WORLD_VIEW : bounds;
}

/** The farthest zoom at which the world still fills the height of the map. */
export function floorZoom(height) {
    return Math.max(0, Math.ceil(2 * Math.log2((height || 700) / 256)) / 2);
}

/** Is a label switch on? What the person chose; before any choice, on where the map is only read. */
export function labelOn(kept, readOnly) {
    return kept === null || kept === undefined ? !!readOnly : kept === '1';
}

/** Which labels have room. `labels` holds { size, box }; the larger place keeps its name. Returns one boolean each. */
export function labelsWithRoom(labels, gap = 2) {
    const shown = labels.map(() => false);
    const kept = [];
    const order = labels.map((_, i) => i).sort((a, b) => (labels[b].size - labels[a].size) || (a - b));
    for (const i of order) {
        const b = labels[i].box;
        if (kept.some((k) => b.left < k.right + gap && b.right + gap > k.left && b.top < k.bottom + gap && b.bottom + gap > k.top)) continue;
        kept.push(b);
        shown[i] = true;
    }
    return shown;
}

/**
 * Names that would lie over each other give way: a smaller place shows its name when the map is closer.
 * Runs after a zoom and when labels come or change. Returns a function that ends it.
 */
export function attachLabelRoom(map, win = globalThis.window) {
    const pane = map?.getPane?.('markerPane');
    if (!pane || !win?.MutationObserver) return () => {};
    let timer = null;
    const thin = () => {
        timer = null;
        const els = [...pane.querySelectorAll('.jurisdiction-name-label, .district-label-name')];
        const labels = els.map((el) => ({ size: Number(el.dataset.size) || 0, box: el.getBoundingClientRect() }));
        const shown = labelsWithRoom(labels);
        els.forEach((el, i) => { el.style.visibility = shown[i] ? '' : 'hidden'; });
    };
    const soon = () => { win.clearTimeout(timer); timer = win.setTimeout(thin, 60); };
    // Only labels that come and go are watched, not their style, so this never wakes itself.
    const seen = new win.MutationObserver(soon);
    seen.observe(pane, { childList: true, subtree: true });
    map.on('zoomend', soon);
    soon();
    return () => { win.clearTimeout(timer); seen.disconnect(); map.off('zoomend', soon); };
}
