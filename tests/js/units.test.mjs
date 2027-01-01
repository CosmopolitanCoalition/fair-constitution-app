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
async function page(style) {
    const { h } = await import('vue');
    const { createLoader, mount, settle } = await import('./lib/sfcMount.mjs');
    const sent = [];
    const current = { name: 'Dumbbell fly', reps: 12, weight_kg: 11.34, seconds: null, sets: 3 };
    const live = { session: { id: 's', name: 'Vanity', sets: [] }, plan: [current], index: 0, set: 1, current, next_name: null, plan_done: false, steps: 1, round: 1, rounds: 1, timed: false, work: null, paused: false, rest: null, rev: 1, server_now: new Date().toISOString() };
    const slot = { setup: (p, { slots }) => () => h('div', [slots.intro?.(), slots.actions?.(), slots.default?.()]) };
    const loader = createLoader({
        stubs: {
            '@/lib/csrf': { csrfFetch: async (url, o) => { sent.push(JSON.parse(o.body)); return { ok: true, status: 200, json: async () => ({ live: { ...live, rev: 2 }, said: '' }) }; } },
            '@/Components/Me/MePage.vue': { default: slot },
            '@/composables/useChangeFeed.js': { useChangeFeed: () => ({}) },
            '@/lib/units.js': await import('../../resources/js/lib/units.js'),
        },
        globals: { fetch: async () => ({ ok: true, status: 200, json: async () => ({ ready: true, live, programs: [], can_change: true, server_now: live.server_now }) }) },
    });
    unitStyle.value = style;
    const m = mount(await loader.load('resources/js/Pages/Personal/WorkoutMode.vue'));
    await settle();
    return { m, sent, settle };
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
