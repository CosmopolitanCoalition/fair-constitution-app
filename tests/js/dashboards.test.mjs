// node --experimental-vm-modules --test tests/js/dashboards.test.mjs
// Work row W-0557: the dashboards page draws what the server sends, the routines and the dashboards
// have a menu entry, and every word the page can show is in the English catalogue.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { DASHBOARDS, RUN_STATES, WARN_FIGURES, boardView } from '../../resources/js/lib/dashboards.js';
import { SPACES, spaceOfPath } from '../../resources/js/lib/spaces.js';
import { JARVIS_GROUPS, WORKSPACE_TILES, pageById, pageHref } from '../../resources/js/registry/surfaces.js';

const en = JSON.parse(readFileSync(new URL('../../resources/js/i18n/locales/en/c_personal.json', import.meta.url), 'utf8'));
const frame = JSON.parse(readFileSync(new URL('../../resources/js/i18n/locales/en/c_frame.json', import.meta.url), 'utf8'));
const service = readFileSync(new URL('../../app/Services/Home/Dashboards.php', import.meta.url), 'utf8');

test('a dashboard of the server is drawn with the address of the page that holds its records', () => {
    const view = boardView({ id: 'tasks', figures: [{ key: 'tasks_open', n: 4, page: 'workspace-tasks' }, { key: 'tasks_late', n: 1, page: 'workspace-tasks' }, { key: 'tasks_today', n: 'x', page: 'workspace-tasks' }],
        rows: [{ id: 'a', title: 'Pay the rent', at: '2026-12-20T10:00:00+00:00', note: 'late', href: 'https://example.org/' }] }, pageHref);
    assert.equal(view.href, '/workspace/tasks');
    assert.deepEqual(view.figures.map((f) => [f.key, f.n, f.href, f.warn]), [['tasks_open', 4, '/workspace/tasks', false], ['tasks_late', 1, '/workspace/tasks', true], ['tasks_today', 0, '/workspace/tasks', false]]);
    // A row of a personal dashboard never carries an address of its own.
    assert.equal(view.rows[0].href, '');
    assert.equal(boardView({ id: 'weather', figures: [] }, pageHref), null);
    assert.equal(boardView(null, pageHref), null);
});

test('a late figure of zero asks for no attention, and a run state the page does not know reads as stopped', () => {
    const view = boardView({ id: 'routines', figures: [{ key: 'runs_waiting', n: 0, page: 'workspace-routines' }], rows: [{ id: 'r1', title: 'Wake', note: 'waiting' }, { id: 'r2', title: 'Sleep', note: 'new-state' }] }, pageHref);
    assert.equal(view.figures[0].warn, false);
    assert.deepEqual(view.rows.map((r) => r.noteKey), ['waiting', 'stopped']);
});

test('a community row opens its own record on this site only', () => {
    const view = boardView({ id: 'community', place: 'Niue', figures: [{ key: 'elections_open', n: 1, page: 'home' }],
        rows: [{ id: 'e', type: 'election', phase: 'ranked_open', href: '/elections/e' }, { id: 'p', type: 'petition', title: 'A', href: '//example.org/x' }] }, pageHref);
    assert.equal(view.place, 'Niue');
    assert.equal(view.space, 'community');
    assert.deepEqual(view.rows.map((r) => r.href), ['/elections/e', '']);
    assert.equal(view.figures[0].href, pageById('home').href);
});

test('every dashboard and every figure of the server has its words in the English catalogue', () => {
    const ids = [...service.matchAll(/'id' => '([a-z]+)',\n\s+'(?:figures|place)'/g)].map((m) => m[1]);
    assert.deepEqual(ids, Object.keys(DASHBOARDS), 'the page knows every dashboard the server sends, in the same order');
    const keys = [...service.matchAll(/(?:figure\('|\['key' => ')([a-z_]+)'/g)].map((m) => m[1]);
    assert.ok(keys.length >= 13, 'the figures of the server are read from its source');
    for (const key of keys) assert.ok(en['dsh_fig_' + key], `dsh_fig_${key} is in the catalogue`);
    for (const id of ids) {
        assert.ok(en['dsh_board_' + id], `dsh_board_${id}`);
        assert.ok(en['dsh_empty_' + id], `dsh_empty_${id}`);
        assert.ok(pageById(DASHBOARDS[id].page), `the page of ${id} is in the registry`);
    }
    for (const state of RUN_STATES) assert.ok(en['dsh_run_' + state], `dsh_run_${state}`);
    for (const key of WARN_FIGURES) assert.ok(keys.includes(key), `${key} is a figure of the server`);
    for (const key of ['dsh_title', 'dsh_intro', 'dsh_late']) assert.ok(en[key], key);
});

test('the routines and the dashboards have a menu entry: the Me space, the home tiles and the assistant menu', () => {
    const me = SPACES.find((s) => s.id === 'me');
    for (const [id, href, labelKey, page] of [['routines', '/workspace/routines', 'pg_me_routines', 'workspace-routines'], ['dashboards', '/workspace/dashboards', 'pg_me_dashboards', 'workspace-dashboards']]) {
        const row = me.pages.find((p) => p[0] === id);
        assert.ok(row, `${id} is a page of the Me space`);
        assert.equal(row[1], href);
        assert.equal(row[2], 'c_frame.' + labelKey);
        assert.equal(frame[labelKey], row[3]);
        assert.equal(spaceOfPath(href), 'me');
        assert.equal(pageHref(page), href);
        assert.ok(WORKSPACE_TILES.some((t) => t.id === page), `${page} is a home tile`);
        assert.ok(JARVIS_GROUPS.some((g) => JSON.stringify(g).includes(href)), `${page} is in the assistant menu`);
    }
});
