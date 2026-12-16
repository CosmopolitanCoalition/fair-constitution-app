// node --test tests/js/setupFlow.test.mjs
//
// Setup flow wave V1 (W-0766): the step list and the step reducer. Checks that:
//   - every row of registry/setupSteps.json has every field, with allowed values, in flow order;
//   - every step has its English title, its text and one line per choice in c_setupflow.json;
//   - the reducer gives the expected steps for the owner, a satellite, a light box and a later person;
//   - next, back and first follow the visible steps;
//   - the PHP twin (App\Support\SetupSteps, App\Support\SetupContext) holds the same role and variant tables.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import {
    ROLE_ASKED, backStep, contextForVariant, firstStep, hiddenReason, nextStep, stepSlug, visibleSteps,
} from '../../resources/js/lib/setupFlow.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');
const data = JSON.parse(read('resources/js/registry/setupSteps.json'));
const text = JSON.parse(read('resources/js/i18n/locales/en/c_setupflow.json'));

const KINDS = ['required', 'offered', 'deeper', 'fixed'];
const ASKED = ['box', 'person', 'head', 'host', 'call_host', 'guest', 'nobody'];
const REPEAT = ['yes', 'once', 'long'];

const EXPECTED_IDS = [
    'S0.0', 'S0.1', 'S0.2', 'S1.1', 'S1.2', 'S1.3', 'S1.4', 'S1.5',
    'S2.1', 'S2.2', 'S2.3', 'S2.4', 'S2.5', 'S2.6', 'S2.7', 'S3.1', 'S3.2', 'S3.3', 'S3.4', 'S3.5',
    'S4.1', 'S4.2', 'S4.3', 'S4.4', 'S5.1', 'S5.2', 'S5.2a', 'S5.3', 'S5.4', 'S6.1', 'S6.2',
    'S7.1', 'S7.2', 'S7.3', 'S7.4', 'S7.4a', 'S7.5', 'S8.1', 'S8.2', 'S8.3', 'S8.4', 'S8.4a', 'S8.5', 'S8.6',
    'G1', 'G2', 'G3', 'G4', 'G5', 'G6', 'G7', 'G8', 'G9', 'G10', 'G11',
    'R0', 'R1', 'R2', 'R3', 'R4', 'R5', 'R6', 'R7', 'R8', 'R9', 'R10',
    'S9.1', 'S9.2', 'S9.3', 'S9.4', 'S9.5', 'S9.6', 'S9.7', 'S9.8', 'S9.9', 'S9.10', 'S9.11', 'S9.12',
];

test('the step list holds every step of the design in flow order', () => {
    assert.deepEqual(data.steps.map((row) => row.id), EXPECTED_IDS);
    assert.deepEqual(data.stages, ['S0', 'S1', 'S2', 'S3', 'S4', 'S5', 'S6', 'S7', 'S8', 'G', 'R', 'S9']);
    assert.deepEqual(data.devices, ['phone', 'tablet', 'desktop', 'tv', 'car']);
    assert.equal(data.variants.length, 13);
    // The stages come in the order of the stage list.
    const order = data.steps.map((row) => data.stages.indexOf(row.stage));
    assert.deepEqual(order, [...order].sort((a, b) => a - b));
});

test('every row has every field with an allowed value', () => {
    for (const row of data.steps) {
        const id = row.id;
        assert.deepEqual(Object.keys(row).sort(), ['asked', 'box_kinds', 'choices', 'devices', 'id', 'kind', 'light', 'page', 'person', 'repeat', 'stage', 'terminal'], id);
        assert.ok(data.stages.includes(row.stage), id);
        assert.ok(id.startsWith(row.stage), id);
        assert.ok(KINDS.includes(row.kind), id + ' kind');
        assert.ok(row.asked.length > 0 && row.asked.every((a) => ASKED.includes(a)), id + ' asked');
        assert.ok(row.box_kinds.length > 0 && row.box_kinds.every((k) => ['full', 'satellite'].includes(k)), id + ' box_kinds');
        assert.equal(typeof row.light, 'boolean', id + ' light');
        assert.ok(row.devices.length > 0 && row.devices.every((d) => data.devices.includes(d)), id + ' devices');
        assert.ok(REPEAT.includes(row.repeat), id + ' repeat');
        assert.equal(row.terminal, ['S0.0', 'S0.1'].includes(id), id + ' terminal');
        assert.ok(row.person === null || /^P([1-9]|10)$/.test(row.person), id + ' person');
        assert.ok(Number.isInteger(row.choices) && row.choices >= 0, id + ' choices');
        if (row.page !== null) {
            assert.equal(typeof row.page.component, 'string', id);
            assert.equal(typeof row.page.part, 'string', id);
        }
    }
    const pages = Object.fromEntries(data.steps.filter((row) => row.page).map((row) => [row.id, row.page]));
    assert.deepEqual(pages, {
        'S1.1': { component: 'Setup/PersonalFirstRun', part: 'language' },
        'S1.2': { component: 'Setup/PersonalFirstRun', part: 'kind' },
        'S1.3': { component: 'Setup/PersonalFirstRun', part: 'account' },
        'S1.4': { component: 'Setup/PersonalFirstRun', part: 'finish' },
    });
    const byId = Object.fromEntries(data.steps.map((row) => [row.id, row]));
    assert.deepEqual(byId['S3.4'].box_kinds, ['full']);
    assert.equal(byId['S3.4'].light, false);
    assert.equal(byId['S1.2'].repeat, 'once');
    assert.equal(byId['S1.4'].repeat, 'once');
    assert.equal(byId['S1.3'].repeat, 'yes');
    assert.equal(byId['S4.1'].repeat, 'long');
    assert.equal(byId['S4.2'].repeat, 'long');
});

test('every step has plain English words for its stage, title, text and choices', () => {
    const keys = [];
    for (const stage of data.stages) keys.push('stage_' + stage);
    for (const row of data.steps) {
        const slug = stepSlug(row.id);
        keys.push(slug + '_title', slug + '_sees');
        for (let i = 1; i <= row.choices; i++) keys.push(`${slug}_c${i}`);
        assert.equal(text[`${slug}_c${row.choices + 1}`], undefined, row.id + ' has more choice lines than its count');
    }
    for (const key of keys) {
        const value = text[key];
        assert.equal(typeof value, 'string', 'missing c_setupflow.' + key);
        assert.ok(value.trim().length > 0, 'empty c_setupflow.' + key);
        assert.ok(!/[—–-]/.test(value), 'dash in c_setupflow.' + key);
        assert.ok(!/[@|{}]/.test(value), 'vue-i18n code character in c_setupflow.' + key);
    }
    assert.deepEqual(Object.keys(text).filter((k) => !keys.includes(k)), [], 'c_setupflow keys no step uses');
});

test('the slug writes the dot as an underscore', () => {
    assert.equal(stepSlug('S1.2'), 'S1_2');
    assert.equal(stepSlug('S7.4a'), 'S7_4a');
    assert.equal(stepSlug('S9.10'), 'S9_10');
    assert.equal(stepSlug('G1'), 'G1');
});

test('the first owner on a full box sees every box and person step, not the guest and rehearsal rows', () => {
    const ctx = contextForVariant('owner_full');
    assert.equal(ctx.role, 'owner');
    assert.equal(ctx.operator, true);
    const shown = visibleSteps(data, ctx);
    for (const id of ['S1.1', 'S1.2', 'S1.3', 'S1.4', 'S3.4', 'S4.1', 'S8.2', 'G1', 'R1']) assert.ok(shown.includes(id), id);
    for (const id of ['S0.0', 'S0.1', 'S2.5', 'G2', 'G9', 'R0', 'R8']) assert.ok(!shown.includes(id), id);
    assert.equal(hiddenReason(data, 'S0.0', ctx), 'rehearsal_only');
    assert.equal(hiddenReason(data, 'R0', ctx), 'rehearsal_only');
    assert.equal(hiddenReason(data, 'S2.5', ctx), 'box_kind');
    assert.equal(hiddenReason(data, 'G2', ctx), 'asked');
    assert.equal(firstStep(data, ctx), 'S0.2');
});

test('the rehearsal shows the terminal steps and the rows asked of nobody', () => {
    const ctx = { ...contextForVariant('owner_full'), rehearsal: true };
    const shown = visibleSteps(data, ctx);
    for (const id of ['S0.0', 'S0.1', 'G9', 'R0', 'R8']) assert.ok(shown.includes(id), id);
    assert.equal(firstStep(data, ctx), 'S0.0');
    // A later person in the rehearsal does not see the box install steps, but sees the infrastructure rows.
    const person = { ...contextForVariant('invited'), rehearsal: true };
    assert.equal(hiddenReason(data, 'S0.0', person), 'asked');
    assert.equal(hiddenReason(data, 'R0', person), null);
});

test('a satellite sees no S3.4 and pairs with its main box', () => {
    const ctx = contextForVariant('satellite');
    assert.equal(ctx.box_kind, 'satellite');
    const shown = visibleSteps(data, ctx);
    assert.ok(!shown.includes('S3.4'));
    assert.ok(!shown.includes('S4.1'));
    assert.ok(shown.includes('S2.5'));
    assert.ok(shown.includes('S4.2'));
    assert.equal(hiddenReason(data, 'S3.4', ctx), 'box_kind');
});

test('a light box sees no S3.4 and no community hosting', () => {
    const ctx = contextForVariant('light');
    assert.equal(ctx.light, true);
    const shown = visibleSteps(data, ctx);
    for (const id of ['S3.4', 'S4.1', 'S8.1', 'S8.2', 'S8.3', 'S8.5']) assert.ok(!shown.includes(id), id);
    assert.ok(shown.includes('S4.2'));
    assert.equal(hiddenReason(data, 'S3.4', ctx), 'light');
    assert.equal(hiddenReason(data, 'S8.2', ctx), 'light');
    assert.equal(hiddenReason(data, 'G1', ctx), 'light');
});

test('a later person sees no box step', () => {
    const ctx = contextForVariant('invited');
    assert.equal(ctx.role, 'person');
    assert.equal(ctx.operator, false);
    const shown = visibleSteps(data, ctx);
    const byId = Object.fromEntries(data.steps.map((row) => [row.id, row]));
    for (const id of shown) assert.ok(byId[id].asked.includes('person'), id + ' is not asked of a person');
    for (const id of ['S1.2', 'S3.4', 'S4.1', 'S5.1', 'S6.2', 'S7.1', 'S8.2']) assert.ok(!shown.includes(id), id);
    for (const id of ['S1.1', 'S1.3', 'S1.5', 'S2.1', 'S8.4', 'S8.4a']) assert.ok(shown.includes(id), id);
    assert.equal(firstStep(data, ctx), 'S1.1');
    assert.equal(nextStep(data, 'S1.1', ctx), 'S1.3');
    assert.equal(backStep(data, 'S1.3', ctx), 'S1.1');
    assert.equal(backStep(data, 'S1.1', ctx), null);
});

test('a call guest sees only the guest steps', () => {
    const shown = visibleSteps(data, contextForVariant('call_guest'));
    assert.deepEqual(shown, ['G2', 'G3', 'G4', 'G5', 'G7', 'G10', 'G11']);
});

test('a device filter hides the steps that screen does not show', () => {
    const ctx = { ...contextForVariant('invited'), device: 'tv' };
    const shown = visibleSteps(data, ctx);
    assert.ok(shown.includes('S1.1'));
    assert.ok(shown.includes('S1.5'));
    assert.equal(hiddenReason(data, 'S2.7', ctx), 'device');
});

test('next, back and first walk the visible steps', () => {
    const ctx = contextForVariant('owner_full');
    assert.equal(nextStep(data, 'S1.1', ctx), 'S1.2');
    assert.equal(nextStep(data, 'S2.4', ctx), 'S2.6'); // S2.5 is for a satellite only
    assert.equal(backStep(data, 'S2.6', ctx), 'S2.4');
    assert.equal(firstStep(data, ctx, 'S3'), 'S3.1');
    assert.equal(firstStep(data, contextForVariant('satellite'), 'S4'), 'S4.2');
    assert.equal(nextStep(data, 'S9.12', ctx), null);
    assert.equal(nextStep(data, 'NO.1', ctx), null);
    assert.equal(hiddenReason(data, 'NO.1', ctx), 'asked');
});

test('every variant has a context with every key', () => {
    for (const variant of data.variants) {
        const ctx = contextForVariant(variant);
        assert.deepEqual(Object.keys(ctx).sort(), ['box_kind', 'device', 'light', 'model_key', 'online', 'operator', 'rehearsal', 'role', 'secure', 'variant']);
        assert.equal(ctx.variant, variant);
        assert.ok(Object.keys(ROLE_ASKED).includes(ctx.role), variant);
    }
    assert.equal(contextForVariant('no_such').variant, 'owner_full');
    assert.equal(contextForVariant('offline').online, false);
});

test('the PHP twin holds the same role table and variant list', () => {
    const steps = read('app/Support/SetupSteps.php');
    for (const [role, groups] of Object.entries(ROLE_ASKED)) {
        const php = `'${role}' => [${groups.map((g) => `'${g}'`).join(', ')}]`;
        assert.ok(steps.includes(php), 'SetupSteps::ROLE_ASKED differs for ' + role);
    }
    const context = read('app/Support/SetupContext.php');
    for (const variant of data.variants) {
        const role = contextForVariant(variant).role;
        assert.match(context, new RegExp(`'${variant}' => \\[[^\\]]*'role' => '${role}'`), 'SetupContext differs for ' + variant);
    }
    const list = context.slice(context.indexOf('VARIANTS = ['), context.indexOf('];', context.indexOf('VARIANTS = [')));
    assert.deepEqual([...list.matchAll(/'([a-z_]+)'/g)].map((m) => m[1]), data.variants);
});
