// node --experimental-vm-modules --test tests/js/a11yCivicOrganizationsLearn.test.mjs
//
// Work row W-1110: the repairs of the accessibility sweep of 2026-12-25 on the civic, organization,
// people, economy, sign-in and video pages. Source pins; the sweep itself (tests/browser/sweep) looks at the pages.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const read = (rel) => readFileSync(new URL('../../resources/' + rel, import.meta.url), 'utf8');
const page = (name) => read('js/Pages/' + name + '.vue');

test('a guide card directly below the page title has a heading of level 2', () => {
    for (const name of ['Civic/Halls', 'Organizations/Registry', 'Organizations/CoDetermination', 'Proceedings/Body', 'Rooms/Institution']) {
        const cards = page(name).match(/<FlowLaunchCards [^>]*(?:>|\/>)/g);
        assert.ok(cards?.length, name + ' shows guide cards');
        // The room page also has cards inside a page card; those stay at level 3.
        for (const c of name === 'Rooms/Institution' ? cards.slice(0, 1) : cards) assert.match(c, /:level="2"/, name);
    }
});

test('the sections of the proceedings page follow the page title in order, with or without a guide card', () => {
    const levels = [...page('Proceedings/Body').matchAll(/<h([1-6])[ >]/g)].map((m) => Number(m[1]));
    assert.deepEqual(levels, [2, 2, 3, 2, 2, 3]);
});

test('the marks of the co-determination scale carry no name that their role forbids', () => {
    const marks = read('js/Components/Organizations/CoDetScale.vue').match(/<span class="meter-threshold"[^\n]*/g);
    assert.equal(marks.length, 2);
    for (const m of marks) {
        assert.doesNotMatch(m, /aria-label/);
        assert.match(m, /aria-hidden="true"/); // the line under the scale says the same in words
    }
});

test('the step line of a journey takes the focus, and needs no room to the side on a narrow screen', () => {
    const src = page('Civic/Journey');
    assert.match(src, /class="civ-scroll ra-gap" tabindex="0" role="region" :aria-label=/);
    assert.match(src, /@media \(min-width: 40\.01rem\) \{ \.ra-line \{ min-inline-size/);
});

test('long words and long lines stay inside their box', () => {
    const v2 = read('css/cga/components-v2.css');
    const rule = (sel) => v2.slice(v2.indexOf('\n' + sel + ' {')).split('}')[0];
    assert.match(rule('.profile-tab'), /flex: none/);
    assert.doesNotMatch(rule('.vplayer-status'), /display: flex/);
    assert.match(rule('.vtrack .select'), /min\(100%, 14rem\)/);
    assert.match(page('Auth/ForgotPassword'), /\.forgot-page h1 \{ overflow-wrap: anywhere; \}/);
    assert.doesNotMatch(page('Learn/VideoLibrary'), /frame-chip[^"]*vl-note/);
    assert.match(read('css/cga/frame.css'), /\.frame-card-head \{ flex-wrap: wrap; \}/);
});

test('the open tab of a profile shows its mark', () => {
    assert.match(page('Social/PersonProfile'), /'is-active': activeTab === key/);
});
