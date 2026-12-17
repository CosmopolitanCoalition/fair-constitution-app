// node --test tests/js/setupFlow.test.mjs
//
// Setup flow wave V1 (W-0766): the step list and the step reducer. Checks that:
//   - every row of registry/setupSteps.json has every field, with allowed values, in flow order;
//   - every step has its English title, its text and one line per choice in c_setupflow.json;
//   - the reducer gives the expected steps for the owner, a satellite, a light box, an offline box
//     and each kind of later person (head of a household of one, adult, child, house guest);
//   - next, back and first follow the visible steps and stay inside one walk;
//   - a later person on a TV or a car screen sees P1 and P3 only;
//   - each row states its progress scope (box, person, both, none);
//   - the PHP twin (App\Support\SetupSteps, App\Support\SetupContext) holds the same role and variant tables;
//   - a partial context reads the same defaults as the PHP twin, and the head switch of S9.5 shows a hidden step.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import {
    ROLE_ASKED, backStep, contextForVariant, firstStep, hiddenReason, nextStep, stepScopes, stepSlug, visibleSteps,
} from '../../resources/js/lib/setupFlow.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');
const data = JSON.parse(read('resources/js/registry/setupSteps.json'));
const text = JSON.parse(read('resources/js/i18n/locales/en/c_setupflow.json'));

const KINDS = ['required', 'offered', 'deeper', 'fixed'];
const ASKED = ['box', 'person', 'head', 'host', 'call_host', 'guest', 'nobody'];
const REPEAT = ['yes', 'once', 'long'];
const SCOPES = ['box', 'person', 'both', 'none'];
const FLOWS = ['setup', 'fallback', 'guest', 'tool', 'about'];
const FIELDS = ['asked', 'box_kinds', 'choices', 'devices', 'flow', 'hidden_for', 'id', 'kind', 'later_devices', 'light', 'needs_online', 'page', 'person', 'repeat', 'scope', 'stage', 'terminal'];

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
        assert.deepEqual(Object.keys(row).sort(), FIELDS, id);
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
        assert.ok(SCOPES.includes(row.scope), id + ' scope');
        assert.ok(FLOWS.includes(row.flow), id + ' flow');
        assert.ok(row.later_devices.length > 0 && row.later_devices.every((d) => row.devices.includes(d)), id + ' later_devices');
        assert.ok(row.hidden_for.every((r) => ['child', 'house_guest'].includes(r)), id + ' hidden_for');
        assert.equal(typeof row.needs_online, 'boolean', id + ' needs_online');
        // The scope follows the asked column: box and host are box groups, the rest are person groups.
        const boxSide = row.asked.some((a) => a === 'box' || a === 'host');
        const personSide = row.asked.some((a) => ['person', 'head', 'call_host', 'guest'].includes(a));
        const scope = row.asked.every((a) => a === 'nobody') ? 'none' : boxSide && personSide ? 'both' : boxSide ? 'box' : 'person';
        assert.equal(row.scope, scope, id + ' scope follows asked');
        // The flow follows the stage: G is the guest walk, R the rehearsal tool, S9 the later-person notes.
        const flow = id === 'S0.2' ? 'fallback' : { G: 'guest', R: 'tool', S9: 'about' }[row.stage] ?? 'setup';
        assert.equal(row.flow, flow, id + ' flow follows stage');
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
        // Wave V2 lane personal: the two steps with their own pages.
        'S1.5': { component: 'Node/AssistantStart', part: 'get_to_know' },
        // Wave V7: every step with a handler names the page and the part of that handler
        // (SetupStepsParityTest holds the server twin against the handlers themselves).
        'S2.3': { component: 'Setup/Steps/JoinSteps', part: 'household_here' },
        'S2.4': { component: 'Setup/Steps/JoinSteps', part: 'household_away' },
        'S2.5': { component: 'Setup/Steps/JoinSteps', part: 'pair' },
        'S2.6': { component: 'Setup/Steps/JoinSteps', part: 'calendar' },
        'S2.7': { component: 'Setup/Steps/JoinSteps', part: 'organization' },
        'S3.2': { component: 'Setup/Steps/JoinSteps', part: 'search' },
        'S3.3': { component: 'Setup/Steps/JoinSteps', part: 'community' },
        'S3.4': { component: 'Setup/Steps/CommunityData', part: 'where' },
        'S3.5': { component: 'Setup/Steps/JoinSteps', part: 'tree_name' },
        'S4.1': { component: 'Setup/Steps/CommunityData', part: 'data' },
        'S4.2': { component: 'Setup/Steps/CommunityData', part: 'background' },
        'S4.3': { component: 'Setup/Steps/CommunityData', part: 'downloads' },
        'S4.4': { component: 'Setup/Steps/CommunityData', part: 'films' },
        'S5.1': { component: 'Node/Reach', part: 'reach' },
        'S5.2': { component: 'Personal/Services', part: 'no_account' },
        'S5.2a': { component: 'Setup/Steps/ConnectStep', part: 'screen' },
        'S5.3': { component: 'Personal/Services', part: 'token' },
        'S5.4': { component: 'Personal/Services', part: 'provider_app' },
        'S6.1': { component: 'Setup/Steps/ConnectStep', part: 'defaults' },
        'S6.2': { component: 'Setup/Steps/ConnectStep', part: 'box_defaults' },
        'S7.1': { component: 'Node/Bundles', part: 'features' },
        'S7.2': { component: 'Personal/Services', part: 'devices' },
        'S7.3': { component: 'Personal/Services', part: 'monitoring' },
        'S7.4': { component: 'Node/Bundles', part: 'server_tools' },
        'S7.4a': { component: 'Setup/Steps/FirstCall', part: 'first_call' },
        'S7.5': { component: 'Setup/Steps/ConnectStep', part: 'routine' },
        'S8.1': { component: 'Setup/Steps/Stage8', part: 'data' },
        'S8.2': { component: 'Setup/Steps/Stage8', part: 'rules' },
        'S8.3': { component: 'Setup/Steps/Stage8', part: 'roles' },
        'S8.4': { component: 'Setup/Steps/Stage8', part: 'home' },
        'S8.4a': { component: 'Personal/Payments', part: 'money' },
        'S8.5': { component: 'Setup/Steps/Stage8', part: 'host' },
        'S8.6': { component: 'Setup/Steps/Stage8', part: 'walk' },
    });
    const byId = Object.fromEntries(data.steps.map((row) => [row.id, row]));
    assert.deepEqual(byId['S3.4'].box_kinds, ['full']);
    assert.equal(byId['S3.4'].light, false);
    assert.equal(byId['S1.2'].repeat, 'once');
    assert.equal(byId['S1.4'].repeat, 'once');
    assert.equal(byId['S1.3'].repeat, 'yes');
    assert.equal(byId['S4.1'].repeat, 'long');
    assert.equal(byId['S4.2'].repeat, 'long');
    // The split steps of the design: a box half and a person half.
    assert.deepEqual(data.steps.filter((row) => row.scope === 'both').map((row) => row.id),
        ['S1.3', 'S1.4', 'S2.2', 'S3.1', 'S5.2', 'S5.4', 'S6.1', 'G11', 'R9', 'R10']);
    // S9.11: a later person on a TV or a car screen sees P1 and P3 only.
    assert.deepEqual(data.steps.filter((row) => row.later_devices.includes('tv')).map((row) => row.id), ['S1.1', 'S1.5']);
    assert.deepEqual(data.steps.filter((row) => row.later_devices.includes('car')).map((row) => row.id), ['S1.1', 'S1.5']);
    // S9.5, S5.4, S8.4a: hidden by default for a child.
    assert.deepEqual(data.steps.filter((row) => row.hidden_for.includes('child')).map((row) => row.id), ['S2.7', 'S5.4', 'S8.4a']);
    // An offline box: stage 5 shows only page 1 (the design, 'Offline box').
    assert.deepEqual(data.steps.filter((row) => row.needs_online).map((row) => row.id), ['S5.1', 'S5.3', 'S5.4']);
    assert.deepEqual(data.lead, { resident_public: ['S1.1', 'S1.3', 'S8.4', 'S1.5', 'S8.4a'] });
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

test('the first owner on a full box walks S1.1 to S8.6, not the guest, rehearsal and later-person rows', () => {
    const ctx = contextForVariant('owner_full');
    assert.equal(ctx.role, 'owner');
    assert.equal(ctx.operator, true);
    const shown = visibleSteps(data, ctx);
    for (const id of ['S1.1', 'S1.2', 'S1.3', 'S1.4', 'S3.4', 'S4.1', 'S8.2', 'G1']) assert.ok(shown.includes(id), id);
    for (const id of ['S0.0', 'S0.1', 'S0.2', 'S2.5', 'G2', 'G9', 'R0', 'R1', 'R8', 'S9.1', 'S9.12']) assert.ok(!shown.includes(id), id);
    assert.equal(hiddenReason(data, 'S0.0', ctx), 'rehearsal_only');
    assert.equal(hiddenReason(data, 'R0', ctx), 'rehearsal_only');
    assert.equal(hiddenReason(data, 'R1', ctx), 'rehearsal_only');
    assert.equal(hiddenReason(data, 'S9.2', ctx), 'rehearsal_only');
    assert.equal(hiddenReason(data, 'S0.2', ctx), 'fallback');
    assert.equal(hiddenReason(data, 'S2.5', ctx), 'box_kind');
    assert.equal(hiddenReason(data, 'G2', ctx), 'asked');
    assert.equal(firstStep(data, ctx), 'S1.1');
    // The setup walk ends at S8.6. It never runs into stage G, R or S9.
    assert.equal(nextStep(data, 'S8.6', ctx), null);
    assert.equal(backStep(data, 'S1.1', ctx), null);
    assert.equal(visibleSteps(data, ctx, 'setup').at(-1), 'S8.6');
    assert.deepEqual(visibleSteps(data, ctx, 'guest'), ['G1', 'G3', 'G6', 'G8', 'G11']);
    assert.equal(nextStep(data, 'G1', ctx), 'G3');
    // large_host is the same list as owner_full: the design says 'Same steps' for a large host.
    assert.deepEqual(visibleSteps(data, contextForVariant('large_host')), shown);
});

test('an offline box shows only page 1 of stage 5', () => {
    const ctx = contextForVariant('offline');
    const shown = visibleSteps(data, ctx);
    for (const id of ['S5.1', 'S5.3', 'S5.4']) assert.equal(hiddenReason(data, id, ctx), 'online', id);
    for (const id of ['S5.2', 'S5.2a', 'S3.4', 'S4.1']) assert.ok(shown.includes(id), id);
});

test('the rehearsal shows the terminal steps and the rows asked of nobody', () => {
    const ctx = { ...contextForVariant('owner_full'), rehearsal: true };
    const shown = visibleSteps(data, ctx);
    for (const id of ['S0.0', 'S0.1', 'G9', 'R0', 'R8']) assert.ok(shown.includes(id), id);
    assert.equal(firstStep(data, ctx), 'S0.0');
    assert.equal(nextStep(data, 'S0.1', ctx), 'S0.2');
    assert.equal(nextStep(data, 'S0.2', ctx), 'S1.1');
    for (const id of ['S0.2', 'R1', 'S9.1']) assert.ok(shown.includes(id), id);
    // In the rehearsal each walk stays apart too: the tool rows and the notes have their own Next.
    assert.equal(nextStep(data, 'S8.6', ctx), null);
    assert.equal(nextStep(data, 'R1', ctx), 'R2');
    assert.equal(nextStep(data, 'R10', ctx), null);
    assert.equal(nextStep(data, 'S9.1', ctx), 'S9.2');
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
    // Every person is the head of a household of one (S9.2).
    assert.equal(ctx.role, 'head');
    assert.equal(ctx.operator, false);
    const shown = visibleSteps(data, ctx);
    const byId = Object.fromEntries(data.steps.map((row) => [row.id, row]));
    for (const id of shown) {
        assert.ok(byId[id].asked.some((a) => ['person', 'head', 'call_host'].includes(a)), id + ' is not asked of a person');
        assert.notEqual(byId[id].scope, 'box', id + ' is a box step');
    }
    for (const id of ['S1.2', 'S3.4', 'S4.1', 'S5.1', 'S6.2', 'S7.1', 'S8.2']) assert.ok(!shown.includes(id), id);
    // P4 of a later person holds S2.1 to S2.3 and S2.6 (S9.2).
    for (const id of ['S1.1', 'S1.3', 'S1.5', 'S2.1', 'S2.2', 'S2.3', 'S2.6', 'S8.4', 'S8.4a']) assert.ok(shown.includes(id), id);
    for (const id of ['R9', 'R10', 'S9.1', 'S9.12']) assert.equal(hiddenReason(data, id, ctx), 'rehearsal_only', id);
    assert.equal(firstStep(data, ctx), 'S1.1');
    assert.equal(nextStep(data, 'S1.1', ctx), 'S1.3');
    assert.equal(backStep(data, 'S1.3', ctx), 'S1.1');
    assert.equal(backStep(data, 'S1.1', ctx), null);
});

test('each kind of later person gets the steps of the design', () => {
    const adult = visibleSteps(data, contextForVariant('household_adult'));
    for (const id of ['S2.2', 'S2.6']) assert.ok(!adult.includes(id), id + ' is for the head');
    assert.ok(adult.includes('S2.7'));

    // S9.5: P5, page 3 of P7 and P10 are hidden by default for a child.
    const childCtx = contextForVariant('child');
    const child = visibleSteps(data, childCtx);
    for (const id of ['S2.7', 'S5.4', 'S8.4a']) assert.equal(hiddenReason(data, id, childCtx), 'role', id);
    for (const id of ['S1.1', 'S1.3', 'S1.5', 'S2.1', 'S6.1', 'S5.2', 'S5.2a']) assert.ok(child.includes(id), id);

    // S9.6: a house guest gets P1, P2, P3, the P4 line, P8 and P9.
    const guestCtx = contextForVariant('house_guest');
    assert.deepEqual(visibleSteps(data, guestCtx), ['S1.1', 'S1.3', 'S1.4', 'S1.5', 'S2.1', 'S5.2', 'S5.2a', 'S6.1']);
    assert.equal(hiddenReason(data, 'S8.4', guestCtx), 'role');

    // S9.8: a resident from the public page takes P6 right after P1 and P2, then P3 and P10.
    const residentCtx = contextForVariant('resident_public');
    assert.deepEqual(visibleSteps(data, residentCtx).slice(0, 6), ['S1.1', 'S1.3', 'S8.4', 'S1.5', 'S8.4a', 'S1.4']);
    assert.equal(nextStep(data, 'S1.3', residentCtx), 'S8.4');
    assert.equal(nextStep(data, 'S8.4', residentCtx), 'S1.5');
    assert.equal(backStep(data, 'S1.4', residentCtx), 'S8.4a');
    assert.equal(firstStep(data, residentCtx), 'S1.1');

    // S9.4, S9.7, S9.9: an organization member and a person from another box walk the list of a
    // person invited by link; their differences are on the pages, not in the list.
    const invited = visibleSteps(data, contextForVariant('invited'));
    assert.deepEqual(visibleSteps(data, contextForVariant('org_member')), invited);
    assert.deepEqual(visibleSteps(data, contextForVariant('other_box')), invited);
});

test('the halves of a split step follow the role', () => {
    const owner = contextForVariant('owner_full');
    const head = contextForVariant('invited');
    assert.deepEqual(stepScopes(data, 'S1.3', owner), ['box', 'person']);
    assert.deepEqual(stepScopes(data, 'S1.3', head), ['person']);
    assert.deepEqual(stepScopes(data, 'S2.2', head), ['person']);
    assert.deepEqual(stepScopes(data, 'S1.2', owner), ['box']);
    assert.deepEqual(stepScopes(data, 'S8.1', owner), ['box']);
    assert.deepEqual(stepScopes(data, 'S1.1', owner), ['person']);
    assert.deepEqual(stepScopes(data, 'R0', owner), []);
    assert.deepEqual(stepScopes(data, 'NO.1', owner), []);
});

test('a call guest sees only the guest steps', () => {
    const shown = visibleSteps(data, contextForVariant('call_guest'));
    assert.deepEqual(shown, ['G2', 'G3', 'G4', 'G5', 'G7', 'G10', 'G11']);
});

test('a device filter hides the steps that screen does not show', () => {
    // S9.11: a later person on a TV or a car screen sees P1 and P3 only.
    for (const device of ['tv', 'car']) {
        for (const variant of ['invited', 'household_adult', 'child', 'house_guest', 'resident_public']) {
            const ctx = { ...contextForVariant(variant), device };
            assert.deepEqual(visibleSteps(data, ctx), ['S1.1', 'S1.5'], variant + ' on ' + device);
        }
    }
    const tv = { ...contextForVariant('invited'), device: 'tv' };
    for (const id of ['S1.3', 'S2.2', 'S5.2', 'S6.1', 'S2.7']) assert.equal(hiddenReason(data, id, tv), 'device', id);
    // The first owner may set up the box from the TV.
    const owner = visibleSteps(data, { ...contextForVariant('owner_full'), device: 'tv' });
    for (const id of ['S1.1', 'S1.2', 'S1.3', 'S5.2', 'S6.1']) assert.ok(owner.includes(id), id);
    assert.ok(!owner.includes('S2.7'));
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
        assert.deepEqual(Object.keys(ctx).sort(), ['box_kind', 'device', 'light', 'model_key', 'online', 'operator', 'rehearsal', 'role', 'secure', 'shown', 'variant']);
        assert.deepEqual(ctx.shown, []);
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

test('a partial context reads the defaults of the PHP twin: box_kind full, shown none', () => {
    // Wave V1 note: the JS reducer hid every row when box_kind was absent; SetupSteps.php reads 'full'.
    const partial = { role: 'head' };
    const full = contextForVariant('invited');
    assert.deepEqual(visibleSteps(data, partial), visibleSteps(data, full));
    assert.ok(visibleSteps(data, partial).length > 0);
    assert.equal(hiddenReason(data, 'S1.1', partial), null);
    assert.equal(hiddenReason(data, 'S2.5', { role: 'owner' }), 'box_kind'); // a satellite step on the default full box
    assert.equal(hiddenReason(data, 'S2.7', { role: 'child' }), 'role');
    assert.equal(firstStep(data, partial), 'S1.1');
    assert.equal(nextStep(data, 'S1.1', partial), 'S1.3');
    // An empty context hides by the asked column only, the same as the PHP twin.
    assert.equal(hiddenReason(data, 'S1.1', {}), 'asked');
});

test('the head switch shows a step the step list hides from a child (S9.5)', () => {
    const child = contextForVariant('child');
    assert.equal(hiddenReason(data, 'S2.7', child), 'role');
    const switched = { ...child, shown: ['S2.7'] };
    assert.equal(hiddenReason(data, 'S2.7', switched), null);
    assert.ok(visibleSteps(data, switched).includes('S2.7'));
    // The other defaults stay until the head switches them too.
    for (const id of ['S5.4', 'S8.4a']) assert.equal(hiddenReason(data, id, switched), 'role', id);
    // The switch never shows a step the child is not asked (a box step), nor a step of another box kind.
    assert.equal(hiddenReason(data, 'S1.2', { ...child, shown: ['S1.2'] }), 'asked');
    assert.equal(hiddenReason(data, 'S2.5', { ...child, shown: ['S2.5'] }), 'box_kind');
    // The steps a head may switch are the rows hidden from a child.
    assert.deepEqual(data.steps.filter((row) => row.hidden_for.includes('child')).map((row) => row.id), ['S2.7', 'S5.4', 'S8.4a']);
});
