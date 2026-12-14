// node --test tests/js/styleHandColours.test.mjs
//
// COLOURS COME FROM TOKENS. Pins: the civic, economy, elections, learning, system and set-up pages
// and the shared components outside the owned component folders hold no colour written by hand.
// A colour that must stay is in ALLOWED below with its reason. A new hand-written colour fails
// this test: use a token from resources/css/cga/tokens.css instead.
import assert from 'node:assert/strict';
import { readdirSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import test from 'node:test';
import { countByFolder, findHandColours, scanHandColours } from '../../scripts/style/hand-colours.mjs';

const root = fileURLToPath(new URL('../../', import.meta.url));

// The page folders this pin covers.
const PAGE_FOLDERS = [
    'Civic', 'Economy', 'Elections', 'Executive', 'Judiciary', 'Organizations', 'Learn', 'Social',
    'System', 'Setup', 'Dev', 'Demo', 'Tour', 'Invite', 'Live', 'Build',
].map((name) => `resources/js/Pages/${name}`);

// Component folders that another pin or another owner covers. Every other entry of
// resources/js/Components is covered here, so a new component folder is covered from its first day.
const COMPONENTS_NOT_COVERED = ['Ui', 'Display', 'ShellV2', 'Legislature', 'Geodata', 'Electoral'];
const COMPONENT_FOLDERS = readdirSync(`${root}resources/js/Components`)
    .filter((name) => !COMPONENTS_NOT_COVERED.includes(name))
    .sort()
    .map((name) => `resources/js/Components/${name}`);

const FOLDERS = [...PAGE_FOLDERS, ...COMPONENT_FOLDERS];

// The colours that stay, per file: value -> how many times. Each file has one reason.
// A map layer is drawn by Leaflet from a style object in the script. Leaflet writes the value
// straight onto the drawing (and onto a canvas in some set-ups), where a CSS token is not read.
const ALLOWED = {
    'resources/js/Pages/Civic/Residency.vue': {
        reason: 'Leaflet layer style: the pin of the picked place (Wong vermilion) and the outline of the place (Wong sky blue) on the map.',
        colours: { '#d55e00': 2, '#56b4e9': 2 },
    },
    // The path is built in two parts: NavRoleGateParityTest reads a whole page path in a tests/js
    // file as 'this test mounts the page', and this test only scans its colours.
    [['resources/js/Pages/Elections', 'ElectionDetail.vue'].join('/')]: {
        reason: 'Leaflet layer style: the district outline and fill on the election map (Wong sky blue).',
        colours: { '#56b4e9': 2 },
    },
    'resources/js/Components/Setup/MiniMap.vue': {
        reason: 'Leaflet layer style: the outline and fill of the chosen place on the set-up map.',
        colours: { '#60a5fa': 1, '#1e293b': 1 },
    },
    // Lane qr-short-links (W-0702).
    'resources/js/Components/Sharing/QrCode.vue': {
        reason: 'A QR code is black modules on a white quiet zone in every theme, so a phone camera reads it.',
        colours: { '#fff': 2, '#000': 1 },
    },
    // Desk, fleet 13 merge: files of fleets 11 that this pin first met at the merge.
    'resources/js/Components/Media/DeckSlide.vue': {
        reason: 'A slide is a white sheet with dark text in every theme, the same as its exported picture.',
        colours: { '#ffffff': 1, '#111111': 1, '#eeeeee': 1 },
    },
    'resources/js/Components/Posts/PostKindViews.vue': {
        reason: 'A video and a picture post sit on a black ground with white caption text over a dark band in every theme.',
        colours: { '#000': 2, '#fff': 2, 'rgba(0, 0, 0, 0.7)': 1 },
    },
};

test('no page or component in the covered folders holds a new hand-written colour', () => {
    const problems = [];
    for (const row of scanHandColours(FOLDERS)) {
        const allowed = { ...(ALLOWED[row.file]?.colours ?? {}) };
        for (const colour of row.colours) {
            const key = colour.value.toLowerCase();
            if (allowed[key] > 0) allowed[key] -= 1;
            else problems.push(`${row.file}:${colour.line}  ${colour.value}`);
        }
    }
    assert.deepEqual(problems, [], 'use a token from resources/css/cga/tokens.css, or add the colour to ALLOWED with a reason');
});

test('every allowed colour is still in its file and has a reason', () => {
    const rows = new Map(scanHandColours(Object.keys(ALLOWED)).map((row) => [row.file, row]));
    for (const [file, entry] of Object.entries(ALLOWED)) {
        assert.ok(entry.reason.length > 20, `${file} has a reason`);
        assert.ok(FOLDERS.some((folder) => file === folder || file.startsWith(`${folder}/`)), `${file} is in a covered folder`);
        const found = {};
        for (const colour of rows.get(file)?.colours ?? []) found[colour.value.toLowerCase()] = (found[colour.value.toLowerCase()] ?? 0) + 1;
        // An entry that no longer matches is removed, so the allow list never grows stale.
        assert.deepEqual(found, entry.colours, `${file}: the allow list matches the file`);
    }
});

test('the count per folder is zero outside the allow list', () => {
    const counts = countByFolder(scanHandColours(FOLDERS), FOLDERS);
    const kept = Object.values(ALLOWED).reduce((sum, entry) => sum + Object.values(entry.colours).reduce((a, b) => a + b, 0), 0);
    assert.equal([...counts.values()].reduce((a, b) => a + b, 0), kept);
    assert.equal(counts.size, FOLDERS.length);
});

test('the scanner finds each kind of hand-written colour', () => {
    const values = (text) => findHandColours(text).map((c) => c.value);
    assert.deepEqual(values('a { color: #fff; }'), ['#fff']);
    assert.deepEqual(values('a { color: #64326480; border-color: #643264; }'), ['#64326480', '#643264']);
    assert.deepEqual(values('a { background: rgba(0, 0, 0, .5); }'), ['rgba(0, 0, 0, .5)']);
    assert.deepEqual(values('a { background: rgb(0 0 0 / 0.5); color: hsl(210 50% 40%); }'), ['rgb(0 0 0 / 0.5)', 'hsl(210 50% 40%)']);
    assert.deepEqual(values('a { fill: oklch(.7 .1 250); }'), ['oklch(.7 .1 250)']);
    assert.deepEqual(values('a { color: white; border: 1px solid Red; }'), ['white', 'red']);
    assert.deepEqual(values('<p style="color: black">x</p>'), ['black']);
    assert.deepEqual(values("const s = { fillColor: '#1e293b', backgroundColor: 'navy' };"), ['#1e293b', 'navy']);
    // A fallback inside var() is still written by hand.
    assert.deepEqual(values('a { color: var(--gov-fg, #223); }'), ['#223']);
    assert.deepEqual(values('<i class="bg-[#101827]"></i>'), ['#101827']);
});

test('the scanner leaves tokens, keywords, comments and plain words alone', () => {
    const values = (text) => findHandColours(text).map((c) => c.value);
    assert.deepEqual(values('a { color: var(--gov-fg); background: transparent; border-color: currentColor; }'), []);
    assert.deepEqual(values('a { background: color-mix(in oklch, var(--gov-fg) 8%, transparent); }'), []);
    assert.deepEqual(values('a { background: rgb(from var(--gov-fg) r g b / .5); }'), []);
    assert.deepEqual(values('/* was #fff */ a { color: inherit; } // color: red'), []);
    assert.deepEqual(values('<!-- color: #000 --><p>The white paper and the gold standard.</p>'), []);
    assert.deepEqual(values('<p>&#8212; and &#x2014;</p><a href="#top">x</a><use href="#icon" />'), []);
    assert.deepEqual(values('a { fill: url(#fade); white-space: nowrap; }'), []);
    assert.deepEqual(values('a { color: var(--cc-white); background: var(--wong-orange); }'), []);
    assert.deepEqual(values("const where = 'https://example.org/a'; // note"), []);
});

test('the scanner reports the line of each colour', () => {
    const found = findHandColours('a {\n  color: var(--gov-fg);\n  background: #abc;\n}\n');
    assert.deepEqual(found, [{ line: 3, value: '#abc' }]);
});
