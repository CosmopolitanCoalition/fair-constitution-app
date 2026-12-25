// node --test tests/js/frameNarrowHeader.test.mjs
//
// Lane F29-W1 (the frame on a phone): at 360 pixels the page title in the header broke to one
// letter per line. The header row was crowded: the controls kept their full width and the title
// had what was left, which was almost nothing, and it was allowed to break anywhere.
//
//   - on a phone the title is a row of its own under the buttons (accessibility run 1, W-1110): it is
//     read whole, in whole words. Before, it was one line beside the buttons, cut with an ellipsis;
//   - the least important controls give way first (the bell, Learn and Demo at 30rem, the
//     space mark at 24rem); the back button, the assistant and the person menu always stay;
//   - each control that gives way is in the person menu then, so nothing is out of reach;
//   - the buttons fit the row at 320 pixels, also with the largest text (no browser).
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

test('on a phone the page title is a row of its own, read whole and in whole words', () => {
    for (const w of [320, 360, 390, 412, 600]) {
        assert.equal(value('.frame-head .hdr-row', 'flex-wrap', w), 'wrap', w + 'px: the title may take its own row');
        assert.equal(value('.frame-head .frame-crumb', 'order', w), '1', w + 'px: after the buttons');
        assert.equal(value('.frame-head .frame-crumb', 'flex', w), '1 1 100%', w + 'px: the whole row');
        assert.equal(value('.frame-page-name', 'white-space', w), null, w + 'px: a long title takes a second line');
        assert.equal(value('.frame-page-name', 'text-overflow', w), null, w + 'px: never cut');
        assert.equal(value('.frame-page-name', 'overflow', w), 'visible', w + 'px');
        assert.equal(value('.frame-page-name', '-webkit-line-clamp', w), 'none', w + 'px');
        assert.equal(value('.frame-page-name', 'overflow-wrap', w), 'break-word', w + 'px: a word breaks only when it is longer than the row');
        assert.equal(value('.frame-page-name', 'display', w), 'block', w + 'px: no line clamp box');
    }
    assert.match(shell, /class="frame-page-name" :title="pageTitle"/, 'on a wide screen a long title is read whole on the pointer');
    // A wide screen gives a long title up to four lines, so that long words are read whole.
    assert.equal(value('.frame-page-name', '-webkit-line-clamp', 1280), '4');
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

test('the buttons fit the row at 320 pixels, also with the largest text', () => {
    const need = (w, text) => {
        const shown = CONTROLS.filter((c) => c.name !== 'space mark' && !(c.sel && hidden(c.sel, w))); // the mark is in the row of the title
        const pad = 2 * 0.5 * REM; // .frame-head .hdr-row padding-inline: var(--space-2)
        const gaps = 0.5 * REM + (shown.length - 2) * 0.25 * REM; // the row gap after back, var(--space-1) between the tools
        return text * (pad + gaps + shown.reduce((n, c) => n + c.px, 0));
    };
    for (const text of [1, 1.15, 1.3]) assert.ok(need(320, text) <= 320, `text ${text}: the buttons take ${need(320, text)} px of 320`);
    assert.equal(value('.frame-head .hdr-row', 'padding-inline', 360), 'var(--space-2)');
});

test('the "served by" chip obeys the header: its own style sets no display', () => {
    const chip = read('resources/js/Components/Node/WhichBox.vue');
    const root = /^\.which-box \{([^}]*)\}/m.exec(chip);
    assert.ok(root && !/display/.test(root[1]), 'a scoped rule has no layer and would win over frame.css');
    assert.equal(value('.frame-tools .which-box', 'display', 1280), 'inline-block');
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
