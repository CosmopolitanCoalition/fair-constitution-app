// node --test tests/js/frameNarrowHeader.test.mjs
//
// Lane F29-W1 (the frame on a phone): at 360 pixels the page title in the header broke to one
// letter per line. The header row was crowded: the controls kept their full width and the title
// had what was left, which was almost nothing, and it was allowed to break anywhere.
//
//   - on a phone the title is ONE line, cut with an ellipsis, never broken inside a word;
//   - the least important controls give way first (the bell, Learn and Demo at 30rem, the
//     space mark at 24rem); the back button, the assistant and the person menu always stay;
//   - each control that gives way is in the person menu then, so nothing is out of reach;
//   - the room the title keeps at 360 pixels, read from the rules of frame.css (no browser).
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { cssRules } from './lib/civicDevices.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');
const REM = 16;
const rules = cssRules(read('resources/css/cga/frame.css'));
const shell = read('resources/js/Layouts/AppShellV2.vue');

/* True when the media text of a rule holds at this width (max-width / min-width in rem or px). */
function holds(media, width) {
    for (const m of media.matchAll(/\((max|min)-width:\s*([\d.]+)(rem|px)\)/g)) {
        const v = Number(m[2]) * (m[3] === 'rem' ? REM : 1);
        if (m[1] === 'max' && width > v) return false;
        if (m[1] === 'min' && width < v) return false;
    }
    return !/print/.test(media);
}
const decl = (body, prop) => {
    const m = new RegExp('(?:^|;|\\s)' + prop.replace(/[-]/g, '\\-') + '\\s*:\\s*([^;]+)').exec(body);
    return m ? m[1].trim() : null;
};
/* The last value a property of the selector gets at this width (cascade by order, equal weight). */
function value(selector, prop, width) {
    let out = null;
    for (const r of rules) {
        if (r.media && !holds(r.media, width)) continue;
        if (!r.media.startsWith('@media') && r.media !== '') continue;
        const parts = r.selector.split(',').map((s) => s.trim());
        if (!parts.includes(selector)) continue;
        const v = decl(r.body, prop);
        if (v !== null) out = v;
    }
    return out;
}
const hidden = (selector, width) => value(selector, 'display', width) === 'none';

/* The controls of the header row at its widest, by the selector that hides it, and its width in px. */
const TARGET = 2.75 * REM; // --frame-target (--target-min)
const CONTROLS = [
    { name: 'back', sel: null, px: TARGET },
    { name: 'space mark', sel: '.frame-head .frame-mk', px: 2 * REM },
    { name: 'Learn', sel: '.frame-head #cmd-learn > .cmdbar-btn', px: TARGET },
    { name: 'Demo', sel: '.frame-head #cmd-demo > .cmdbar-btn', px: TARGET },
    { name: 'bell', sel: '.frame-head .frame-bell', px: TARGET },
    { name: 'messages', sel: '.frame-messages', px: TARGET },
    { name: 'keys', sel: '.frame-keys', px: TARGET },
    { name: 'search', sel: null, px: TARGET },
    { name: 'assistant', sel: null, px: TARGET },
    { name: 'person', sel: null, px: TARGET + 0.4 * REM },
];

test('on a phone the page title is one line with an ellipsis, never a letter per line', () => {
    for (const w of [320, 360, 390, 412, 600]) {
        assert.equal(value('.frame-page-name', 'white-space', w), 'nowrap', w + 'px: one line');
        assert.equal(value('.frame-page-name', 'text-overflow', w), 'ellipsis', w + 'px: cut with an ellipsis');
        assert.equal(value('.frame-page-name', 'overflow', w), 'hidden', w + 'px');
        assert.equal(value('.frame-page-name', 'overflow-wrap', w), 'normal', w + 'px: never broken inside a word');
        assert.equal(value('.frame-page-name', 'display', w), 'block', w + 'px: no line clamp box');
        assert.equal(value('.frame-head .frame-crumb', 'min-inline-size', w), '0', w + 'px: the crumb may shrink, the title cuts');
    }
    // A wide screen keeps the two-line title of the frame design.
    assert.equal(value('.frame-page-name', '-webkit-line-clamp', 1280), '2');
    assert.equal(value('.frame-page-name', 'white-space', 1280), null);
});

test('the least important controls give way first; back, the assistant and the person stay', () => {
    const order = (w) => CONTROLS.filter((c) => c.sel && hidden(c.sel, w)).map((c) => c.name);
    assert.deepEqual(order(1280), [], 'a wide screen shows every control');
    assert.deepEqual(order(600), ['messages', 'keys'], 'a small tablet: messages and keys are in the person menu (lane F2)');
    assert.deepEqual(order(480), ['Learn', 'Demo', 'bell', 'messages', 'keys']);
    assert.deepEqual(order(360), ['space mark', 'Learn', 'Demo', 'bell', 'messages', 'keys']);
    // The labels and the carets of Learn and Demo go before any button does.
    assert.equal(value('.frame-head .cmdbar-caret', 'display', 600), 'none');
    // The ones that stay are not touched by any hiding rule.
    for (const w of [320, 360]) {
        for (const sel of ['.frame-back', '.frame-orb', '.frame-person', '.frame-person-menu']) assert.ok(!hidden(sel, w), sel + ' stays at ' + w);
    }
});

test('the title keeps room at 360 pixels', () => {
    const room = (w) => {
        const pad = 2 * 0.5 * REM; // .frame-head .hdr-row padding-inline: var(--space-2)
        const shown = CONTROLS.filter((c) => !(c.sel && hidden(c.sel, w)));
        const gaps = (shown.length + 1) * 0.5 * REM; // the row gap and the tools gap, at most var(--space-2)
        return w - pad - gaps - shown.reduce((n, c) => n + c.px, 0);
    };
    assert.ok(room(360) >= 6 * REM, 'at 360 px the title has ' + room(360) + ' px, at least 6rem');
    assert.ok(room(390) >= 5 * REM, 'at 390 px the title has ' + room(390) + ' px');
    assert.ok(room(320) >= 3.5 * REM, 'at 320 px the title has ' + room(320) + ' px');
    assert.equal(value('.frame-head .hdr-row', 'padding-inline', 360), 'var(--space-2)');
});

test('W-0548: the row is as wide as the phone, and the empty part of it does not take the room of the title', () => {
    // .app-header wraps. A wrapping column takes the width of its widest line, so the row was 488 px on a 390 px phone.
    for (const w of [320, 390, 1280]) assert.equal(value('.app-header.frame-head', 'flex-wrap', w), 'nowrap', w + 'px');
    assert.match(shell, /class="app-header frame-head"/);
    assert.equal(value('.frame-head .header-spacer', 'display', 390), 'none');
    assert.equal(value('.frame-head .header-spacer', 'display', 1280), null, 'a wide header keeps it');
});

test('W-0548: a phone on its side keeps the title and the person button on the screen', () => {
    for (const w of [667, 844, 932]) {
        for (const sel of ['.frame-messages', '.frame-keys', '.frame-head .frame-tools .which-box']) assert.ok(hidden(sel, w), sel + ' at ' + w);
        assert.equal(value('.frame-head .cmdbar-lbl', 'position', w), 'absolute', 'Learn and Demo show their picture only at ' + w);
        assert.equal(value('.frame-head .frame-crumb', 'min-inline-size', w), '8rem');
        assert.equal(value('.frame-narrow-dot', 'display', w), 'grid', 'what waits shows on the person button at ' + w);
    }
    assert.equal(value('.frame-narrow-dot', 'display', 1280), 'none');
    assert.match(shell, /v-if="messagesUnread \+ unread \+ noticeNeeds > 0" class="frame-dot frame-narrow-dot"/);
});

test('W-0548: the header buttons that open a panel are round, as the others', () => {
    assert.equal(value('.frame-head .popover > summary.frame-icon-btn', 'padding', 390), '0');
    assert.equal(value('.frame-head .popover > summary.frame-icon-btn', 'border-radius', 390), 'var(--radius-full)');
    assert.equal(value('.frame-head .popover > summary.frame-person', 'padding', 390), '.2rem');
});

test('what gives way is in the person menu on a phone', () => {
    assert.equal(value('.frame-person-menu .frame-narrow-only', 'display', 1280), 'none', 'the wide header has them in the row');
    assert.equal(value('.frame-person-menu .frame-narrow-only', 'display', 360), 'flex');
    const menu = shell.slice(shell.indexOf('<details class="popover frame-person-menu">'), shell.indexOf('</details>', shell.indexOf('<details class="popover frame-person-menu">')));
    assert.match(menu, /href="\/settings\/notifier"[^>]*class="frame-narrow-only"[^>]*icon="bell"/, 'the notifications');
    assert.match(menu, /class="frame-narrow-only"[^>]*icon="graduation-cap" @click="openLearnFromMenu"/, 'Learn');
    assert.match(menu, /v-if="demoOn"[^>]*class="frame-narrow-only"[^>]*@click="openDemoFromMenu"/, 'Demo, only where demo mode is on');
    // A flyout of the command bar opens after the click, as the bar closes its flyouts on an outside click.
    assert.match(shell, /function openLearnFromMenu\(\) \{\s*closePersonMenu\(\);\s*setTimeout\(\(\) => \{ if \(!openLearnDrawer\(\)\) router\.visit\(LEARN_FALLBACK_HREF\); \}, 0\);/);
    assert.match(shell, /document\.getElementById\('cmd-demo'\)/);
    // The ids the hiding rules name are the ids of the command bar.
    const bar = read('resources/js/Components/ShellV2/CmdBar.vue');
    assert.match(bar, /class="cmdbar-fly" id="cmd-learn"/);
    assert.match(bar, /class="cmdbar-fly" id="cmd-demo"/);
});

test('W-1110: a television of 1280 pixels gives its header the room of a small tablet, and the chip of the box obeys', () => {
    for (const sel of ['.frame-head .frame-tools .which-box', '.frame-messages', '.frame-keys']) {
        assert.ok(hidden('[data-screen="tv"] ' + sel, 1280), sel);
        assert.ok(!hidden('[data-screen="tv"] ' + sel, 1920), sel + ' stays on a wide television');
        assert.ok(hidden('[data-device="car"] ' + sel, 1024), sel + ' in a car');
    }
    assert.equal(value('[data-screen="tv"] .frame-narrow-dot', 'display', 1280), 'grid');
    // The name on the person button ran out of the side; a reader still hears it (not display: none).
    for (const on of ['[data-screen="tv"]', '[data-device="car"]']) {
        assert.equal(value(on + ' .frame-pname', 'position', 1280), 'absolute', on);
        assert.ok(hidden(on + ' .frame-head .wordmark', 1024), on);
        assert.ok(!hidden(on + ' .frame-head .wordmark', 1280), on);
    }
    // A rule in the component has no cascade layer and wins over frame.css, so the chip must not set its display there.
    const chip = read('resources/js/Components/Node/WhichBox.vue');
    assert.doesNotMatch(chip.slice(chip.indexOf('<style')), /\.which-box \{[^}]*display/);
});
