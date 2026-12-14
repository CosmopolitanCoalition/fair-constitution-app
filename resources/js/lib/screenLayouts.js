/* Lane layouts-undo (W-0734): the layouts of the screens page, read the same way the node reads them
   (App\Services\Display\ScreenLayouts). A layout fits when every tile reaches the smallest tile size
   on the real size of the screen. */

/* True when each tile of the layout reaches the smallest size on a screen of this size. With no size, every layout fits. */
export function fits(layout, width, height, min) {
    if (!layout) return false;
    if (!width || !height) return true;
    return Math.floor(width / layout.cols) >= min.w && Math.floor(height / layout.rows) >= min.h;
}

/* The ids of the layouts that fit. */
export function fitting(layouts, width, height, min) {
    return (layouts || []).filter(l => fits(l, width, height, min)).map(l => l.id);
}

/* The grid style of a layout. */
export function gridStyle(layout) {
    if (!layout) return {};
    return { gridTemplateColumns: `repeat(${layout.cols}, minmax(0, 1fr))`, gridTemplateRows: `repeat(${layout.rows}, minmax(0, 1fr))` };
}

/* The place of one tile. In the three layout the first tile is tall and takes the whole left column. */
export function tileStyle(layoutId, index) {
    if (layoutId === 'three' && index === 0) return { gridRow: '1 / span 2' };
    return {};
}

/* The tile a key moves to, or null when the key does not move between tiles. Channel and track keys
   of a TV remote, and Alt with an arrow or a number, move between tiles. */
export function tileForKey(e, focus, count) {
    if (!count) return null;
    const next = e.key === 'ChannelDown' || e.key === 'MediaTrackNext' || (e.altKey && e.key === 'ArrowRight');
    const prev = e.key === 'ChannelUp' || e.key === 'MediaTrackPrevious' || (e.altKey && e.key === 'ArrowLeft');
    if (next) return (focus + 1) % count;
    if (prev) return (focus - 1 + count) % count;
    if (e.altKey && /^[1-8]$/.test(e.key)) {
        const n = Number(e.key) - 1;
        return n < count ? n : null;
    }
    return null;
}

/* True when two layout states show the same thing, so the page keeps its tiles as they are. */
export function sameLayout(a, b) {
    if (!a || !b) return false;
    return a.layout === b.layout && a.focus === b.focus && JSON.stringify(a.tiles) === JSON.stringify(b.tiles);
}
