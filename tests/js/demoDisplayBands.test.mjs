// node --test tests/js/demoDisplayBands.test.mjs
//
// W-0828 display-only demo, the page side. Pins the pure helpers in lib/demoDisplay.js against
// the English c_demo catalog, and pins that DemoDisplayBands.vue uses theme tokens only, marks
// each band as made-up data in its heading, and links to no detail page.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import {
    activityLine, daysAgoText, demoKey, demoText, districtsLeftOut, formatParams, isDemoKey, listView, moreText, organizationName, organizationType,
    PREVIEW_ROWS, toggleText,
} from '../../resources/js/lib/demoDisplay.js';

const en = JSON.parse(await readFile(new URL('../../resources/js/i18n/locales/en/c_demo.json', import.meta.url), 'utf8'));
const vue = await readFile(new URL('../../resources/js/Components/Demo/DemoDisplayBands.vue', import.meta.url), 'utf8');
const jurisdictionHome = await readFile(new URL('../../resources/js/Pages/Jurisdictions/Home.vue', import.meta.url), 'utf8');
const civicHome = await readFile(new URL('../../resources/js/Components/Home/CommunityToday.vue', import.meta.url), 'utf8');

// A small stand-in for vue-i18n: reads c_demo.<key> from the English catalog and fills {name}.
const t = (full, params = {}) => {
    const [ns, key] = full.split('.');
    assert.equal(ns, 'c_demo', `unexpected namespace in ${full}`);
    const text = en[key];
    assert.equal(typeof text, 'string', `missing key ${key}`);
    return text.replace(/\{(\w+)\}/g, (_, p) => (p in params ? String(params[p]) : `{${p}}`));
};
const grouped = (n) => new Intl.NumberFormat('en-US').format(n);

test('only demo_ keys are accepted', () => {
    assert.ok(isDemoKey('demo_role_head'));
    assert.equal(demoKey('demo_role_head'), 'c_demo.demo_role_head');
    for (const bad of ['', null, undefined, 'places.map_intro', 'c_demo.demo_role_head', 'demo-role', 'DEMO_X']) {
        assert.equal(isDemoKey(bad), false, String(bad));
        assert.equal(demoKey(bad), null, String(bad));
    }
    assert.equal(demoText(t, 'c_civic.home.intro'), '');
});

test('numbers in params go through the formatter and text stays as it is', () => {
    assert.deepEqual(formatParams({ count: 12345, person: 'Ana Silva', none: null }, grouped), { count: '12,345', person: 'Ana Silva', none: '' });
});

test('organization names are assembled from the pattern and its param', () => {
    const coop = { name_key: 'demo_org_name_cooperative', name_params: { place: 'Lisbon' }, type_key: 'demo_org_type_cooperative' };
    assert.equal(organizationName(coop, t), 'Lisbon Food Cooperative');
    assert.equal(organizationType(coop, t), 'Cooperative');
    const school = { name_key: 'demo_org_name_school', name_params: { family: 'Okafor' }, type_key: 'demo_org_type_school' };
    assert.equal(organizationName(school, t), 'Okafor Learning Center');
    assert.equal(organizationName({ name_key: 'not_a_demo_key', name_params: {} }, t), '');
});

test('activity lines read their params, numbers formatted', () => {
    assert.equal(activityLine({ kind_key: 'demo_activity_vote_held', params: { yes: 1200, no: 3 }, days_ago: 0 }, t, grouped),
        'The legislature voted: 1,200 for, 3 against.');
    assert.equal(activityLine({ kind_key: 'demo_activity_member_seated', params: { person: 'Mei Tan', district: 4 } }, t, grouped),
        'Mei Tan took a seat for district 4.');
    assert.equal(activityLine({ kind_key: 'demo_activity_petition_opened', params: { count: 4321 } }, t, grouped),
        'A petition opened and has 4,321 signatures.');
});

test('relative day text: today, one day, many days', () => {
    assert.equal(daysAgoText(0, t, grouped), 'Today');
    assert.equal(daysAgoText(-2, t, grouped), 'Today');
    assert.equal(daysAgoText(undefined, t, grouped), 'Today');
    assert.equal(daysAgoText(1, t, grouped), '1 day ago');
    assert.equal(daysAgoText(14, t, grouped), '14 days ago');
});

test('"and n more" and the districts left out', () => {
    assert.equal(moreText(0, t, grouped), '');
    assert.equal(moreText(1959, t, grouped), 'and 1,959 more');
    assert.equal(districtsLeftOut({ district_count: 282, districts: new Array(40).fill({}) }), 242);
    assert.equal(districtsLeftOut({ district_count: 1, districts: [{ n: 1, seats: 5 }] }), 0);
    assert.equal(districtsLeftOut(null), 0);
});

test('every c_demo key the component and pages name exists in English', () => {
    const named = [...`${vue}\n${jurisdictionHome}\n${civicHome}`.matchAll(/c_demo\.(demo_[a-z0-9_]+)/g)].map((m) => m[1]);
    assert.ok(named.length >= 15, `only ${named.length} keys found`);
    for (const k of named) assert.equal(typeof en[k], 'string', k);
    for (const k of ['demo_days_ago_today', 'demo_days_ago_one', 'demo_days_ago', 'demo_more']) assert.ok(en[k], k);
});

test('the bands use theme tokens, no dark-only colour literal', () => {
    const banned = /\b(?:text|bg|border)-(?:white|black|gray-\d{2,3}|slate-\d{2,3}|zinc-\d{2,3}|neutral-\d{2,3})\b|#[0-9a-fA-F]{3,8}\b|rgba?\(/;
    assert.equal(banned.test(vue), false, 'DemoDisplayBands.vue holds a fixed colour');
    assert.match(vue, /var\(--gov-fg\)/);
});

test('every band is marked as made-up data in its heading and links to no detail page', () => {
    const headings = [...vue.matchAll(/<h2>[^<]*<span class="demo-flag">\(\{\{ flag \}\}\)<\/span><\/h2>/g)];
    const sections = [...vue.matchAll(/<Card[^>]*\sas="section"/g)];
    assert.equal(headings.length, sections.length, 'one flagged heading per band');
    assert.ok(sections.length >= 7);
    assert.doesNotMatch(vue, /<Link|href=|\/legislatures\/|\/executives\/|\/judiciaries\//);
});

test('both pages render the bands only when the node sends demo data', () => {
    assert.match(jurisdictionHome, /<DemoDisplayBands v-if="demo" :demo="demo" \/>/);
    assert.match(civicHome, /<DemoDisplayBands v-if="demo\.demo" :demo="demo\.demo" \/>/);
    assert.match(civicHome, /demo_home_no_place/);
});

test('show all: folded shows the preview, open shows every sent row, "and n more" only when nothing sent is hidden', () => {
    const rows = Array.from({ length: 40 }, (_, i) => ({ n: i + 1 }));
    const folded = listView(rows, false, 1960);
    assert.equal(folded.shown.length, PREVIEW_ROWS);
    assert.equal(folded.hidden, 40 - PREVIEW_ROWS);
    assert.equal(folded.canToggle, true);
    assert.equal(folded.more, 0);
    const open = listView(rows, true, 1960);
    assert.equal(open.shown.length, 40);
    assert.equal(open.hidden, 0);
    assert.equal(open.canToggle, true);
    assert.equal(open.more, 1960);
    const short = listView(rows.slice(0, 5), false, 0);
    assert.equal(short.shown.length, 5);
    assert.equal(short.canToggle, false);
    assert.equal(short.more, 0);
    assert.deepEqual(listView(null, false, 3), { shown: [], hidden: 0, canToggle: false, more: 3 });
    assert.equal(toggleText(false, 40, t, grouped), 'Show all 40');
    assert.equal(toggleText(true, 40, t, grouped), 'Show fewer');
});

test('the bands open their lists with a button, list departments, and still link nowhere', () => {
    assert.match(vue, /<button v-if="memberList\.canToggle" type="button"/);
    assert.match(vue, /<button v-if="districtList\.canToggle" type="button"/);
    assert.match(vue, /:aria-expanded=/);
    assert.match(vue, /m\.department_key/);
    for (const k of ['finance', 'health', 'education', 'transport', 'environment', 'housing', 'justice', 'culture']) {
        assert.equal(typeof en[`demo_dept_${k}`], 'string', k);
        assert.equal(typeof en[`demo_role_minister_${k}`], 'string', k);
    }
});
