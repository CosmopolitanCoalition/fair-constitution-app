// node --experimental-vm-modules --test tests/js/setupConnectPages.test.mjs
//
// Setup flow wave V7, lane connect (W-0781, W-0778). Pins on the page templates, read with the Vue
// template parser, so a control is checked by the condition that shows it:
//   - S7.2 (Personal/Services): the network look shows only when the server sends a scan address.
//     A later person gets no scan address (S7_2::extra), so the page shows only "add by address".
//   - the shared screen picker shows the guest button only when the household takes screen guests.
//   - the theme has one page (Settings/ThemeChoice on the security page). S6.1 links there and has no
//     theme control of its own.
//   - S2.2: the household page carries the registration control for the box owner, and the control
//     posts to the registration address of the setup flow. S6.1 shows the same control and saves no mode itself.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { parse } from '@vue/compiler-sfc';

const read = (file) => readFileSync(new URL('../../resources/js/' + file, import.meta.url), 'utf8');
const ELEMENT = 1;

/** Every element of a template, with the chain of its parents. */
function elements(file) {
    const { descriptor } = parse(read(file));
    const out = [];
    const walk = (node, parents) => {
        if (node.type === ELEMENT) out.push({ node, parents });
        for (const child of node.children || []) walk(child, node.type === ELEMENT ? [...parents, node] : parents);
    };
    walk(descriptor.template.ast, []);
    return { list: out, script: descriptor.scriptSetup?.content || descriptor.script?.content || '' };
}
/** The text of one attribute or directive of an element: v-if gives its expression. */
function attr(node, name) {
    for (const p of node.props || []) {
        if (p.type === 6 && p.name === name) return p.value?.content ?? '';
        if (p.type === 7) {
            const full = p.arg ? `${p.name === 'bind' ? ':' : p.name === 'on' ? '@' : 'v-' + p.name + ':'}${p.arg.content}` : `v-${p.name}`;
            if (full === name) return p.exp?.content ?? '';
        }
    }
    return null;
}
/** The v-if conditions on the element and every parent. */
const conditions = ({ node, parents }) => [...parents, node].map((n) => attr(n, 'v-if')).filter((c) => c !== null);

test('S7.2: the network look shows only with a scan address, so a later person never sees it', () => {
    const { list, script } = elements('Pages/Personal/Services.vue');
    const scanButtons = list.filter((e) => attr(e.node, '@click') === 'scan');
    assert.equal(scanButtons.length, 1, 'one button starts the look');
    assert.ok(conditions(scanButtons[0]).includes('extra.discovery.scan_url'), 'the look button waits for a scan address');
    // The look asks the address the server gave, never a fixed one.
    assert.match(script, /postJson\(props\.extra\.discovery\.scan_url\)/);
    assert.doesNotMatch(script, /['"]\/api\/setup\/connect\/discover['"]/);
    // Adding a device by its address has no such condition.
    const manualForm = list.find((e) => e.node.tag === 'form' && attr(e.node, '@submit') === 'addByAddress');
    assert.ok(manualForm, 'the add by address form exists');
    assert.ok(!conditions(manualForm).some((c) => c.includes('scan_url')), 'a later person still adds a device by address');
    // The server side: only the owner gets the scan address (S7_2::extra).
    const s72 = readFileSync(new URL('../../app/Services/Setup/Steps/S7_2.php', import.meta.url), 'utf8');
    assert.match(s72, /'scan_url' => \$owner \? '\/api\/setup\/connect\/discover' : null/);
});

test('the shared screen shows the guest button only when the household takes screen guests', () => {
    const { list, script } = elements('Pages/Personal/DisplayPicker.vue');
    const guest = list.filter((e) => attr(e.node, '@click') === 'guest');
    assert.equal(guest.length, 1);
    assert.ok(conditions(guest[0]).includes('guests_allowed'), 'the guest button waits for guests_allowed');
    // The prop has the server's name, and a page without it keeps the button.
    assert.match(script, /guests_allowed: \{ type: Boolean, default: true \}/);
});

test('the theme has one page: S6.1 links there and has no theme control', () => {
    const { list, script } = elements('Pages/Setup/Steps/ConnectStep.vue');
    assert.ok(!list.some((e) => e.node.tag === 'select' && /theme/.test(attr(e.node, 'v-model') || '')), 'no theme select on S6.1');
    assert.doesNotMatch(script, /theme:\s*choice\.theme/, 'S6.1 sends no theme');
    // Each row with an address gets a Change link; the theme row has one.
    const change = list.find((e) => e.node.tag === 'a' && attr(e.node, ':href') === 'r.href');
    assert.ok(change && conditions(change).some((c) => c.includes('r.href')));
    const s61 = readFileSync(new URL('../../app/Services/Setup/Steps/S6_1.php', import.meta.url), 'utf8');
    assert.doesNotMatch(s61, /ThemeChoice::save/);
    assert.match(s61, /'id' => 'theme'.*'href' => ThemeChoice::PAGE/);
    const settings = readFileSync(new URL('../../app/Http/Controllers/Personal/SettingsController.php', import.meta.url), 'utf8');
    assert.match(settings, /'id' => 'theme'.*'href' => ThemeChoice::PAGE/);
    // The one page that sets the theme.
    assert.ok(elements('Pages/Personal/Security.vue').list.some((e) => e.node.tag === 'ThemeChoice'));
});

test('S2.2: the household page carries the registration control for the box owner', () => {
    const { list } = elements('Pages/Personal/Household.vue');
    const control = list.find((e) => e.node.tag === 'RegistrationChoice');
    assert.ok(control, 'the household page shows the registration control');
    assert.ok(conditions(control).some((c) => c.includes('box_owner') && c.includes('registration')), 'for the box owner only');
    assert.equal(attr(control.node, ':registration'), 'registration');
    const choice = elements('Components/Setup/RegistrationChoice.vue');
    assert.match(choice.script, /'\/api\/setup\/connect\/registration'/);
    assert.match(choice.script, /JSON\.stringify\(\{ mode: value \}\)/);
    // "Use the settings file" sends 'file', which the server takes to clear the stored choice.
    assert.ok(choice.list.some((e) => attr(e.node, '@click') === "save('file')"));
    const controller = readFileSync(new URL('../../app/Http/Controllers/Personal/HouseholdController.php', import.meta.url), 'utf8');
    assert.match(controller, /'registration' => \$owner \?/);
});

test('S6.1 shows the same registration control and has no second save path', () => {
    const { list, script } = elements('Pages/Setup/Steps/ConnectStep.vue');
    const control = list.find((e) => e.node.tag === 'RegistrationChoice');
    assert.ok(control, 'S6.1 shows the registration control');
    assert.ok(conditions(control).some((c) => c.includes("part === 'defaults'") && c.includes('is_owner') && c.includes('registration')), 'on S6.1, for the owner only');
    // The control has its own form, so it is not inside the step form.
    assert.ok(!control.parents.some((n) => n.tag === 'form'), 'not inside another form');
    assert.ok(!list.some((e) => attr(e.node, 'name') === 'registration-mode'), 'no second radio group');
    assert.doesNotMatch(script, /registration_mode/, 'the step save sends no registration mode');
    const s61 = readFileSync(new URL('../../app/Services/Setup/Steps/S6_1.php', import.meta.url), 'utf8');
    assert.doesNotMatch(s61, /registration_mode|RegistrationGate::set/);
});
