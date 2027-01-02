import test from 'node:test';
import assert from 'node:assert/strict';
import { distanceShown, maxWeight, unitStyle, weightKept, weightShown } from '../../resources/js/lib/units.js';
import { applyAppearance, resolveAppearance } from '../../resources/js/composables/useAppearance.js';

test('metric: a weight and a distance stay as they are', () => {
    unitStyle.value = 'metric';
    assert.equal(weightShown(22.46), 22.46);
    assert.equal(weightKept('22.5'), 22.5);
    assert.equal(distanceShown(5), 5);
});

test('imperial: every half pound a person types reads the same after it is kept in kilograms', () => {
    unitStyle.value = 'imperial';
    for (let lb = 0; lb <= maxWeight(); lb += 0.5) {
        const kg = weightKept(String(lb));
        assert.ok(kg <= 1000);
        assert.equal(weightShown(kg), lb);
    }
    assert.equal(weightKept('25'), 11.34);
    assert.equal(distanceShown(5), 3.1);
    assert.equal(distanceShown(42), 26);
});

test('an empty field is no weight', () => {
    for (const style of ['metric', 'imperial']) {
        unitStyle.value = style;
        for (const v of ['', null, undefined, 'x']) { assert.equal(weightShown(v), null); assert.equal(weightKept(v), null); }
    }
});

test('the choice of the person sets the units; with no choice they are metric', () => {
    applyAppearance(resolveAppearance({ values: { units: 'imperial' }, chosen: { units: 'imperial' } }, null), null);
    assert.equal(unitStyle.value, 'imperial');
    applyAppearance(resolveAppearance(null, null), null);
    assert.equal(unitStyle.value, 'metric');
});

/* The real workout page, with a stub of the network. */
async function page(style, more = {}) {
    const { h } = await import('vue');
    const { createLoader, mount, settle } = await import('./lib/sfcMount.mjs');
    const sent = [];
    const shown = [];
    const current = { name: 'Dumbbell fly', reps: 12, weight_kg: 11.34, seconds: null, sets: 3 };
    const live = { session: { id: 's', name: 'Vanity', sets: [] }, plan: [current], index: 0, set: 1, current, next_name: null, plan_done: false, steps: 1, round: 1, rounds: 1, timed: false, work: null, paused: false, rest: null, rev: 1, server_now: new Date().toISOString(), ...more };
    const slot = { setup: (p, { slots }) => () => h('div', [slots.intro?.(), slots.actions?.(), slots.default?.()]) };
    const loader = createLoader({
        stubs: {
            '@/lib/csrf': { csrfFetch: async (url, o) => { sent.push(JSON.parse(o.body)); return { ok: true, status: 200, json: async () => ({ live: { ...live, rev: 2 }, said: '' }) }; } },
            '@/Components/Me/MePage.vue': { default: slot },
            '@/Components/Music/SoundNow.vue': { default: { render: () => h('div') } },
            '@/lib/timersOnPage.js': { pageShows: (ids = []) => shown.push(ids[0] ?? null) },
            '@/composables/useChangeFeed.js': { useChangeFeed: () => ({}) },
            '@/lib/units.js': await import('../../resources/js/lib/units.js'),
        },
        globals: { fetch: async () => ({ ok: true, status: 200, json: async () => ({ ready: true, live, programs: [], can_change: true, server_now: live.server_now }) }) },
    });
    unitStyle.value = style;
    const m = mount(await loader.load('resources/js/Pages/Personal/WorkoutMode.vue'));
    await settle();
    return { m, sent, settle, shown };
}

test('workout page: a person on imperial reads pounds, types pounds, and the node gets kilograms', async () => {
    const { m, sent, settle } = await page('imperial');
    assert.match(m.text(), /25 lb/);
    assert.doesNotMatch(m.text(), /\bkg\b/);
    const text = (n) => (n.type === 'text' ? n.text : '') + (n.children || []).map(text).join('');
    const open = m.find((n) => n.tag === 'button' && text(n).trim() === 'Change reps or weight');
    assert.equal(open.length, 1, 'the fields open with one press');
    await open[0].props.onClick({});
    await settle();
    const field = m.find((n) => n.tag === 'input' && n.props.max === 2204);
    assert.equal(field.length, 1, 'one weight field in pounds');
    assert.equal(Number(field[0].props.value), 25);
    field[0].props.onInput({ target: { value: '30' } });
    await settle();
    assert.match(m.text(), /30 lb/);
    const done = m.find((n) => n.tag === 'button' && /Set done/.test(text(n)));
    assert.equal(done.length, 1);
    await done[0].props.onClick({});
    await settle();
    assert.equal(sent[0].act, 'done');
    assert.equal(sent[0].weight_kg, 13.61);
    m.unmount();
});

test('workout page: the clock and the exercise are on the page together, and the clock stays when the rest is over', async () => {
    const at = (s) => new Date(Date.now() + s * 1000).toISOString();
    const clockOf = (m) => m.find((n) => n.props?.['data-clock']);
    const cases = [
        ['rest', { rest: { ends_at: at(45), seconds_left: 45, paused: false, timer_id: 't1' } }, /Rest\s*0:4\d/],
        ['over', { rest: { ends_at: at(-90), seconds_left: 0, paused: false, timer_id: 't1' } }, /Rest is over\s*0:00/],
        ['rest', { paused: true, rest: { ends_at: null, seconds_left: 30, paused: true, timer_id: 't1' } }, /Rest\s*0:30/],
        ['work', { timed: true, work: { ends_at: at(20), seconds_left: 20, paused: false } }, /Work\s*0:(20|19)/],
    ];
    for (const [kind, more, words] of cases) {
        const { m, shown } = await page('metric', more);
        assert.deepEqual(clockOf(m).map((n) => n.props['data-clock']), [kind], 'one clock');
        assert.match(m.text(), words);
        assert.match(m.text(), /Dumbbell fly\s*Set 1 of 3/);
        if (more.rest) assert.equal(shown.at(-1), 't1', 'the page names its timer, so no ring covers the workout');
        m.unmount();
    }
    const { m } = await page('metric', { plan_done: true });
    assert.equal(clockOf(m).length, 0);
    m.unmount();
});
