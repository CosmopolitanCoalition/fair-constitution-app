/* THE REMOTE MODE OF A MAP (lane E1). A person with a TV remote has four arrows, OK and Back.
   Leaflet's own keyboard handler takes every arrow while the map has the focus, so the focus could
   not leave the map, and at the widest zoom the map could not move. On a television this file is
   the one owner of the keys of a map:

     the map has the focus, not entered   the arrows move the focus on, as on any control
     OK                                   enters the map
     entered, move                        the arrows move the map; OK changes to zoom
     entered, zoom                        Up is closer, Down is farther; OK changes to move
     + and -                              closer and farther, in both forms
     Back or Escape                       leaves the map; the focus stays on the map

   The zoom buttons of the map are also controls the arrows reach. Off a television nothing here
   acts and Leaflet keeps its own keys. No map data is read or changed: this moves the view only. */

const BACK_KEYS = ['Escape', 'BrowserBack', 'GoBack'];
const BACK_CODES = [461, 10009];
const PAN = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] };
/* The part of the map's width or height one press moves. */
export const MAP_PAN_PART = 0.25;

/** True when the root says this is a television. */
export function mapRemoteOn(doc = globalThis.document) {
    const d = doc?.documentElement?.dataset;
    return d?.device === 'tv' || d?.screen === 'tv';
}

/**
 * What one key does. `state` is 'out' (not entered), 'move' or 'zoom'. Returns
 * { state, act } where act is null, ['pan', dx, dy], ['zoom', +1 or -1], or null with the key
 * left to the page (`take: false`). Pure: the tests call it with no map.
 */
export function mapRemoteStep(state, e) {
    const leave = { state, act: null, take: false };
    if (!e || e.ctrlKey || e.altKey || e.metaKey) return leave;
    const back = BACK_KEYS.includes(e.key) || BACK_CODES.includes(e.keyCode);
    if (state === 'out') return e.key === 'Enter' ? { state: 'move', act: null, take: true } : leave;
    if (back) return { state: 'out', act: null, take: true };
    if (e.key === 'Enter') return { state: state === 'move' ? 'zoom' : 'move', act: null, take: true };
    if (e.key === '+' || e.key === '=') return { state, act: ['zoom', 1], take: true };
    if (e.key === '-' || e.key === '_') return { state, act: ['zoom', -1], take: true };
    const dir = PAN[e.key];
    if (!dir) return leave;
    if (state === 'move') return { state, act: ['pan', dir[0], dir[1]], take: true };
    // Zoom: up and down change the zoom. Left and right are taken and do nothing, so the focus stays in the map.
    return { state, act: dir[1] ? ['zoom', -dir[1]] : null, take: true };
}

/** The three lines of the hint, from the page's translate function. */
export function mapRemoteWords(t) {
    return { enter: t('places.map_remote_enter'), move: t('places.map_remote_move'), zoom: t('places.map_remote_zoom') };
}

/**
 * Give a Leaflet map its remote mode. `words` holds enter, move and zoom: the three lines of the
 * hint. Returns a function that removes it.
 */
export function attachMapRemote(map, words = {}, doc = globalThis.document) {
    const box = map?.getContainer?.();
    if (!box || !doc) return () => {};
    let state = 'out';
    const hint = doc.createElement('div');
    hint.className = 'map-remote-hint';
    hint.setAttribute('role', 'status');
    hint.setAttribute('aria-live', 'polite');
    hint.style.cssText = 'position:absolute;inset-inline:0;inset-block-end:2.5rem;z-index:1100;display:none;justify-content:center;pointer-events:none;';
    const line = doc.createElement('span');
    line.style.cssText = 'padding:.5rem 1rem;border-radius:999px;background:rgba(16,24,39,.92);color:#fff;font-size:1.125rem;';
    hint.append(line);
    box.append(hint);

    const show = () => {
        const on = mapRemoteOn(doc) && doc.activeElement === box;
        hint.style.display = on ? 'flex' : 'none';
        line.textContent = on ? (words[state === 'out' ? 'enter' : state] || '') : '';
        if (state === 'out') delete box.dataset.tvKeys; else box.dataset.tvKeys = 'own';
        box.classList.toggle('map-remote--entered', state !== 'out');
    };
    /* On a television Leaflet's own keys are off: they take every arrow and hold the focus in the map. */
    const had = !!map.keyboard?.enabled?.(); // a page may have switched them off itself: off a television that stays
    const setLeafletKeys = () => {
        if (!map.keyboard) return;
        if (mapRemoteOn(doc)) { map.keyboard.disable(); box.tabIndex = 0; } else if (had && !map.keyboard.enabled()) map.keyboard.enable();
    };
    const onFocus = () => { setLeafletKeys(); show(); };
    const onBlur = () => { state = 'out'; show(); };
    const onKey = (e) => {
        if (!mapRemoteOn(doc) || e.target !== box || e.defaultPrevented) return;
        const next = mapRemoteStep(state, e);
        if (!next.take) return;
        e.preventDefault();
        e.stopPropagation();
        state = next.state;
        if (next.act?.[0] === 'pan') {
            const size = map.getSize();
            map.panBy([Math.round(next.act[1] * size.x * MAP_PAN_PART), Math.round(next.act[2] * size.y * MAP_PAN_PART)]);
        } else if (next.act?.[0] === 'zoom') {
            if (next.act[1] > 0) map.zoomIn(); else map.zoomOut();
        }
        show();
    };
    box.addEventListener('focus', onFocus);
    box.addEventListener('blur', onBlur);
    box.addEventListener('keydown', onKey);
    setLeafletKeys();
    return () => {
        box.removeEventListener('focus', onFocus);
        box.removeEventListener('blur', onBlur);
        box.removeEventListener('keydown', onKey);
        hint.remove?.();
    };
}
