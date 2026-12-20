// node --test tests/js/mapRemote.test.mjs
//
// THE REMOTE MODE OF A MAP (lib/mapRemote.js, lane E1, the operator's report: the map could not
// be moved with a remote and controls of the map page could not be reached). Pins: OK enters,
// the arrows move, OK changes to zoom, Up and Down zoom, Back leaves and is not passed on,
// nothing acts off a television, Leaflet's own keys are off on a television, every control of a
// map page layout is reached by the arrows, and the four map pages are wired.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { attachMapRemote, mapRemoteOn, mapRemoteStep, MAP_PAN_PART } from '../../resources/js/lib/mapRemote.js';
import { pickInDirection, unreachedByArrows } from '../../resources/js/lib/tvInput.js';

const read = p => readFile(new URL('../../' + p, import.meta.url), 'utf8');

test('the keys of the remote mode', () => {
    const step = (state, key, more = {}) => { const r = mapRemoteStep(state, { key, ...more }); return [r.state, r.act, r.take]; };
    assert.deepEqual(step('out', 'ArrowRight'), ['out', null, false], 'not entered: the arrow moves the focus on');
    assert.deepEqual(step('out', 'Escape'), ['out', null, false], 'not entered: Back goes back');
    assert.deepEqual(step('out', 'Enter'), ['move', null, true]);
    assert.deepEqual(step('move', 'ArrowRight'), ['move', ['pan', 1, 0], true]);
    assert.deepEqual(step('move', 'ArrowUp'), ['move', ['pan', 0, -1], true]);
    assert.deepEqual(step('move', 'Enter'), ['zoom', null, true]);
    assert.deepEqual(step('zoom', 'ArrowUp'), ['zoom', ['zoom', 1], true]);
    assert.deepEqual(step('zoom', 'ArrowDown'), ['zoom', ['zoom', -1], true]);
    assert.deepEqual(step('zoom', 'ArrowLeft'), ['zoom', null, true], 'taken, so the focus stays in the map');
    assert.deepEqual(step('zoom', 'Enter'), ['move', null, true]);
    assert.deepEqual(step('move', '+'), ['move', ['zoom', 1], true]);
    assert.deepEqual(step('zoom', '-'), ['zoom', ['zoom', -1], true]);
    for (const state of ['move', 'zoom']) {
        assert.deepEqual(step(state, 'Escape'), ['out', null, true]);
        assert.deepEqual(step(state, 'GoBack'), ['out', null, true]);
        assert.deepEqual(step(state, '', { keyCode: 461 }), ['out', null, true]);
        assert.deepEqual(step(state, 'a'), [state, null, false]);
        assert.deepEqual(step(state, 'ArrowUp', { ctrlKey: true }), [state, null, false]);
    }
});

function scene(device) {
    const heard = {};
    const classes = new Set();
    const box = {
        dataset: {}, kids: [], tabIndex: -1,
        classList: { toggle(c, on) { on ? classes.add(c) : classes.delete(c); } },
        addEventListener(n, f) { heard[n] = f; }, removeEventListener(n) { delete heard[n]; },
        append(k) { this.kids.push(k); },
    };
    const el = () => ({ style: {}, kids: [], setAttribute() {}, append(k) { this.kids.push(k); }, remove() { this.gone = true; } });
    const doc = { documentElement: { dataset: { device } }, activeElement: box, createElement: el };
    const acts = [];
    const keyboard = { on: true, enabled() { return this.on; }, enable() { this.on = true; }, disable() { this.on = false; } };
    const map = { keyboard, getContainer: () => box, getSize: () => ({ x: 1600, y: 800 }), panBy: by => acts.push(['pan', ...by]), zoomIn: () => acts.push(['in']), zoomOut: () => acts.push(['out']) };
    const press = (key, more = {}) => { const e = { key, target: box, taken: 0, stopped: 0, preventDefault() { this.taken++; this.defaultPrevented = true; }, stopPropagation() { this.stopped++; }, ...more }; heard.keydown(e); return e; };
    return { box, doc, map, acts, heard, classes, keyboard, press };
}

test('on a television: OK enters, the arrows move, OK changes to zoom, Back leaves and is not passed on', () => {
    const s = scene('tv');
    const off = attachMapRemote(s.map, { enter: 'E', move: 'M', zoom: 'Z' }, s.doc);
    assert.equal(s.keyboard.on, false, "Leaflet's own keys are off: they held the focus in the map");
    assert.equal(s.box.tabIndex, 0, 'the map stays a control the arrows reach');
    s.heard.focus();
    const hint = s.box.kids[0];
    assert.equal(hint.kids[0].textContent, 'E');
    assert.equal(hint.style.display, 'flex');
    assert.equal(s.press('ArrowRight').taken, 0, 'not entered: the key goes on to the focus owner');
    assert.equal(s.press('Enter').taken, 1);
    assert.equal(s.box.dataset.tvKeys, 'own');
    assert.equal(s.classes.has('map-remote--entered'), true);
    assert.equal(hint.kids[0].textContent, 'M');
    const right = s.press('ArrowRight');
    assert.equal(right.taken, 1);
    assert.equal(right.stopped, 1);
    s.press('ArrowUp');
    assert.deepEqual(s.acts, [['pan', 1600 * MAP_PAN_PART, 0], ['pan', 0, -800 * MAP_PAN_PART]]);
    s.press('Enter');
    assert.equal(hint.kids[0].textContent, 'Z');
    s.press('ArrowUp'); s.press('ArrowDown'); s.press('+');
    assert.deepEqual(s.acts.slice(2), [['in'], ['out'], ['in']]);
    const esc = s.press('Escape');
    assert.equal(esc.taken, 1, 'Back leaves the map');
    assert.equal(esc.stopped, 1, 'and the page does not go back');
    assert.equal(s.box.dataset.tvKeys, undefined);
    assert.equal(hint.kids[0].textContent, 'E');
    assert.equal(s.press('Escape').taken, 0, 'not entered: Back goes back from the page');
    // The focus left the map while entered: the mode ends.
    s.press('Enter');
    s.doc.activeElement = null;
    s.heard.blur();
    assert.equal(s.box.dataset.tvKeys, undefined);
    assert.equal(hint.style.display, 'none');
    // A key on a control inside the map is not the map's.
    s.doc.activeElement = s.box;
    assert.equal(s.press('Enter', { target: {} }).taken, 0);
    off();
    assert.equal(s.heard.keydown, undefined);
    assert.equal(hint.gone, true);
});

test('off a television nothing acts and Leaflet keeps its own keys', () => {
    for (const device of ['desktop', 'phone', 'tablet', 'car']) {
        const s = scene(device);
        assert.equal(mapRemoteOn(s.doc), false);
        attachMapRemote(s.map, {}, s.doc);
        s.heard.focus();
        assert.equal(s.keyboard.on, true);
        assert.equal(s.press('Enter').taken, 0);
        assert.equal(s.press('ArrowLeft').taken, 0);
        assert.deepEqual(s.acts, []);
        assert.equal(s.box.kids[0].style.display, 'none');
    }
    assert.equal(mapRemoteOn({ documentElement: { dataset: { screen: 'tv' } } }), true);
    assert.equal(typeof attachMapRemote(null), 'function');
});

test('every control of a map page is reached by the arrows', () => {
    // A side panel with links, the map beside it, and controls on the map: zoom at one corner, layer buttons at the other, a link at the foot.
    const b = (left, top, width, height) => ({ left, top, right: left + width, bottom: top + height });
    const page = {
        menu: b(20, 10, 120, 40), account: b(1700, 10, 120, 40),
        side1: b(20, 100, 340, 44), side2: b(20, 160, 340, 44), side3: b(20, 900, 340, 44),
        map: b(400, 80, 1500, 980),
        zoomIn: b(412, 92, 44, 44), zoomOut: b(412, 136, 44, 44),
        names: b(1790, 92, 96, 36), pop: b(1790, 132, 96, 36),
        credit: b(1700, 1036, 190, 20),
    };
    const keys = Object.keys(page), boxes = keys.map(k => page[k]);
    assert.deepEqual(unreachedByArrows(boxes).map(i => keys[i]), []);
    // Right from the side panel lands on the map. From the map the arrows go on to its controls.
    const others = keys.filter(k => k !== 'side2');
    assert.equal(others[pickInDirection(page.side2, others.map(k => page[k]), 'right')], 'map');
    const inMap = keys.filter(k => k !== 'map');
    assert.ok(['zoomIn', 'zoomOut'].includes(inMap[pickInDirection(page.map, inMap.map(k => page[k]), 'left')]));
    // From a control on the map, left leaves the map to the side panel: the map around it is not "next to" it.
    const fromZoom = keys.filter(k => k !== 'zoomIn');
    assert.equal(fromZoom[pickInDirection(page.zoomIn, fromZoom.map(k => page[k]), 'left')], 'side1');
});

test('the map pages give their map the remote mode', async () => {
    for (const p of ['Pages/Jurisdictions/Show.vue', 'Pages/Legislature/Districts.vue', 'Pages/Legislature/TypeBDistricts.vue', 'Pages/Elections/ElectionDetail.vue']) {
        const src = await read('resources/js/' + p);
        assert.match(src, /import \{ attachMapRemote, mapRemoteWords \} from '@\/lib\/mapRemote'/, p);
        assert.match(src, /attachMapRemote\(_?map, mapRemoteWords\(t\)\)/, p);
    }
    const words = JSON.parse(await read('resources/js/i18n/locales/en/places.json'));
    for (const k of ['map_remote_enter', 'map_remote_move', 'map_remote_zoom']) assert.ok(words[k], k);
});

// W-0975. The two maps of the residency page and the small map of the setup steps take the same remote mode.
test('W-0975 the residency maps and the setup mini map take the remote mode: OK enters, the arrows pan, Back leaves', async () => {
    const residency = await read('resources/js/Pages/Civic/Residency.vue');
    assert.match(residency, /import \{ attachMapRemote, mapRemoteWords \} from '@\/lib\/mapRemote'/);
    assert.match(residency, /pickerRemoteOff = attachMapRemote\(pickerMap, mapRemoteWords\(t\)\);/, 'the map where a person marks a home');
    assert.match(residency, /mapRemoteOff = attachMapRemote\(map, mapRemoteWords\(t\)\);/, 'the map of the home boundary');
    assert.equal((residency.match(/\bL\.map\(/g) || []).length, 2, 'the page has two maps and both are held above');
    assert.match(residency, /pickerRemoteOff\?\.\(\); pickerRemoteOff = null;\r?\n    if \(pickerMap\) pickerMap\.remove\(\);/, 'the remote mode ends with the map');
    assert.match(residency, /mapRemoteOff\?\.\(\); mapRemoteOff = null;\r?\n    if \(map\) map\.remove\(\);/);
    const mini = await read('resources/js/Components/Setup/MiniMap.vue');
    assert.match(mini, /import \{ attachMapRemote, mapRemoteWords \} from '@\/lib\/mapRemote'/);
    assert.match(mini, /remoteOff = attachMapRemote\(map, mapRemoteWords\(t\)\)/);
    assert.match(mini, /role="region" :aria-label="t\('c_setup_components\.mini_map\.label'\)"/, 'the stop of the arrows has a name');
    const words = JSON.parse(await read('resources/js/i18n/locales/en/c_setup_components.json'));
    assert.ok(words['mini_map.label']);

    // These three maps are made with Leaflet's own keys off (keyboard: false) and, for the mini map, with the
    // drag off. The remote mode needs neither: it moves the view itself. The scene is such a map.
    const s = scene('tv');
    s.keyboard.on = false;
    s.box.tabIndex = -1;
    attachMapRemote(s.map, { enter: 'E', move: 'M', zoom: 'Z' }, s.doc);
    assert.equal(s.box.tabIndex, 0, 'on a television the map is a stop of the arrows');
    s.heard.focus();
    assert.equal(s.press('ArrowDown').taken, 0, 'not entered: the arrows go on to the next control');
    assert.equal(s.press('Enter').taken, 1, 'OK enters');
    s.press('ArrowLeft'); s.press('ArrowDown');
    assert.deepEqual(s.acts, [['pan', -1600 * MAP_PAN_PART, 0], ['pan', 0, 800 * MAP_PAN_PART]], 'the arrows pan');
    assert.equal(s.press('Escape').taken, 1, 'Back leaves');
    assert.equal(s.box.dataset.tvKeys, undefined);
    assert.equal(s.press('ArrowLeft').taken, 0, 'after Back the arrows move the focus again');

    // Off a television the three maps stay as they were: no stop, no keys.
    for (const device of ['desktop', 'phone', 'tablet']) {
        const o = scene(device);
        o.keyboard.on = false;
        o.box.tabIndex = -1;
        attachMapRemote(o.map, {}, o.doc);
        o.heard.focus();
        assert.equal(o.box.tabIndex, -1, device + ': the map is not a stop');
        assert.equal(o.keyboard.on, false, device + ': the keys of Leaflet stay off');
        assert.equal(o.press('Enter').taken, 0);
    }

    // The sweep holds the list of maps with keys off at empty.
    const sweep = await read('tests/js/remoteReachSweep.test.mjs');
    assert.match(sweep, /const MAPS_KEYS_OFF = \{\};/);
});
