// node --test tests/js/tabletMapEditing.test.mjs
//
// W-0934 pin. A tablet with a finger or a pen edits a district map through the list editor of
// the keyboard wave (W-0931). The map keeps pan and zoom by finger. The editor is usable on a
// screen of 1024 by 600.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { detectDeviceMode } from '../../resources/js/lib/deviceMode.js';
import { mapToolsFor } from '../../resources/js/Components/Legislature/mapTools.js';

const read = (rel) => readFile(new URL('../../' + rel, import.meta.url), 'utf8');
const REM = 16;

test('W-0934 a touch screen of 1024 by 600 is a tablet, and a tablet gets the list editor', () => {
    const mode = detectDeviceMode({ width: 1024, height: 600, coarse: true, fine: false });
    assert.equal(mode, 'tablet');
    const tools = mapToolsFor(mode);
    assert.equal(tools.listEditor, true, 'the list editor shows');
    assert.equal(tools.editors, false, 'the pointer editors stay on the desktop');
    assert.equal(tools.readOnlyList, true, 'the list to read stays');
    assert.equal(tools.listPlace, 'beside', 'the panel is beside the map');
});

test('W-0934 touch pan and zoom stay on the tablet map', async () => {
    assert.equal(mapToolsFor('tablet').touchMap, true);
    const page = await read('resources/js/Pages/Legislature/Districts.vue');
    // The map is made with the Leaflet defaults for a finger: no option turns drag or pinch off.
    const init = page.slice(page.indexOf("_map = L.map('legislature-map', {"));
    const options = init.slice(0, init.indexOf('})'));
    assert.ok(options.length > 0, 'the map is made on this page');
    assert.doesNotMatch(options, /dragging|touchZoom|tap\s*:|doubleClickZoom|boxZoom/, 'no finger move is turned off');
    // The only code that stops the drag is the paint and the drawing of the pointer editors, and
    // every way into them is refused when the editors are off (tests/js/mapReadOnlyTools.test.mjs).
    for (const fn of ['startEdit', 'startNewDistrict', 'enterDrawMode']) {
        assert.match(page, new RegExp(`function ${fn}\\([^)]*\\) \\{\\r?\\n    if \\(!hasEditors\\.value\\) return`), fn + ' is refused on a tablet');
    }
    assert.match(page, /_map\.on\('mousedown', function \(e\) \{\r?\n\s*if \(!rubberBandActive\.value\) return/, 'a finger on the map moves the map unless the desktop paint is on');
    // The list editor files a move with a request, not with a move on the map.
    const move = page.slice(page.indexOf('async function moveByList('), page.indexOf('async function moveByList(') + 1600);
    assert.doesNotMatch(move, /dragging\.disable|touchZoom\.disable/);
});

test('W-0934 the editor is usable at 1024 by 600', async () => {
    const page = await read('resources/js/Pages/Legislature/Districts.vue');
    const style = page.slice(page.lastIndexOf('<style'));
    // The panel beside the map: 22rem wide and never more than 42% of the screen.
    assert.match(style, /\.lm-readonly \{ display: flex; flex-direction: column; flex: 0 0 22rem; max-inline-size: 42%;/);
    const panel = Math.min(22 * REM, 1024 * 0.42);
    assert.equal(panel, 352, 'the panel is 352 px wide');
    assert.ok(1024 - panel >= 600, 'the map keeps 600 px or more of the width');
    assert.match(style, /\.lm-split\.lm-split--readonly \{ flex-direction: row; \}/, 'the panel stays beside the map on a tablet');
    // While the list editor is open it takes the place of the read-only list and has no height limit of its own.
    assert.match(style, /\.lm-readonly:has\(> \.lm-listedit\[open\]\) \.lm-readonly-list \{ display: none; \}/);
    assert.match(style, /\.lm-readonly:has\(> \.lm-listedit\[open\]\) \.lm-listedit \{ flex: 1 1 auto; max-block-size: none; min-block-size: 0; \}/);
    // It scrolls inside the panel, so the page and the map do not move.
    assert.match(style, /\.lm-listedit \{[^}]*overflow-y: auto;/);
    // On a screen of 600 px height the head gives up its figures, links and notes.
    const short = [...style.matchAll(/@media \(max-height: (\d+)px\) \{([^@]*?)\n\}/g)].find((m) => m[2].includes('.lm-listedit[open]'));
    assert.ok(short && Number(short[1]) >= 600, 'a rule for a short screen holds 600 px');
    for (const part of ['stats', 'map', 'link', 'note']) {
        assert.match(short[2], new RegExp(`\\.lm-readonly:has\\(> \\.lm-listedit\\[open\\]\\) \\.lm-readonly-${part}[,\\s]`), part + ' is hidden while the editor is open');
    }
    assert.match(short[2], /display: none;/);
    // The list editor is a direct child of the panel, so the rules above reach it.
    assert.match(page, /<aside v-else class="lm-readonly"[\s\S]*?\n                <details v-if="hasListEditor" class="lm-listedit">[\s\S]*?\n            <\/aside>/);

    // Every step of a move is a button a finger can hit: 2.75rem (44 px) high and the full width of the panel.
    const editor = await read('resources/js/Components/Legislature/DistrictListEditor.vue');
    const btn = editor.match(/\.dle-btn \{([^}]*)\}/)[1];
    assert.match(btn, /inline-size: 100%/);
    const min = Number(btn.match(/min-block-size: ([\d.]+)rem/)[1]) * REM;
    assert.ok(min >= 44, 'a button is 44 px high or more');
    assert.match(page, /\.lm-listedit-open \{[^}]*min-block-size: var\(--target-min, 2\.75rem\)/, 'the bar that opens the editor is 44 px high');
    // A move with the most to show (the title of the move, one target chosen, the seat effect, Save and Cancel)
    // fits a panel of 600 px less the bar of the frame and the short head; more targets scroll inside the panel.
    const room = 600 - 56 /* frame bar */ - 120 /* short head */ - min /* the bar that opens the editor */;
    assert.ok(room >= 5 * min, 'five buttons of a move show at once at 1024 by 600: ' + room + ' px');
    // No step needs a hover, a drag, a right click or a held key.
    const template = editor.slice(editor.indexOf('<template>'), editor.lastIndexOf('</template>'));
    assert.doesNotMatch(template, /@mouseenter|@mouseover|@contextmenu|draggable|@dragstart|title=/);
});
