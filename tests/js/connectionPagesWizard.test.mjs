// node --test tests/js/connectionPagesWizard.test.mjs
//
// W-0834: every connection page opens the provider wizard. A connection page is a page where a person
// types a key or a secret of an outside account (it holds a Wizard/SecretInput that is not read-only).
// The list is read from resources/js/Pages, so a new connection page is in the test from its first day.
// The wizard is Pages/Personal/ServiceSetup.vue, at /connections/services/<service>/setup and
// /connections/setup/<box service>; its steps are in resources/js/lib/setupRecipes.json.
//
// The clause on secret values: a typed key is allowed in a hidden text field (Wizard/SecretInput).
// The field is type=text, hidden by a font mark until Show, and never type=password.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');
const recipes = JSON.parse(read('resources/js/lib/setupRecipes.json'));
const words = JSON.parse(read('resources/js/i18n/locales/en/c_personal.json'));

function vueFiles(dir) {
    const out = [];
    for (const name of readdirSync(path.join(root, dir))) {
        const rel = `${dir}/${name}`;
        if (statSync(path.join(root, rel)).isDirectory()) out.push(...vueFiles(rel));
        else if (name.endsWith('.vue')) out.push(rel);
    }
    return out;
}

/* A SecretInput tag that takes typed text (no readonly attribute). */
const typedSecret = (src) => [...src.matchAll(/<SecretInput\b[^>]*>/g)].some((m) => !/\breadonly\b/.test(m[0]));
const CONNECTION_PAGES = vueFiles('resources/js/Pages').filter((rel) => typedSecret(read(rel))).sort();

// The wizard itself, and the pages that are a step of a guided flow already. Each has a reason.
const ARE_GUIDED = {
    'resources/js/Pages/Personal/ServiceSetup.vue': 'This page is the provider wizard.',
    'resources/js/Pages/Setup/Steps/ConnectStep.vue': 'This page is a step of the guided box setup (Setup/StepFrame), which leads the person field by field.',
};

// The box services each page must open, by the address of their "open" step in setupRecipes.json.
const PAGE_OF_HREF = {
    '/node/reach': 'resources/js/Pages/Node/Reach.vue',
    '/node/backups': 'resources/js/Pages/Node/Backups.vue',
    '/operator/dns': 'resources/js/Pages/Operator/Dns.vue',
    '/connections/payments': 'resources/js/Pages/Personal/Payments.vue',
    '/connections': 'resources/js/Pages/Personal/Connections.vue',
};

/* The wizard addresses a page links: box services by id, and the service wizard by its address pattern. */
function wizardLinks(src) {
    const node = [...src.matchAll(/\/connections\/setup\/([a-z_]+)/g)].map((m) => m[1]);
    const listed = [...src.matchAll(/v-for="rid in \[([^\]]+)\]"[^>]*:href="`\/connections\/setup\/\$\{rid\}`"/g)].flatMap((m) => [...m[1].matchAll(/'([a-z_]+)'/g)].map((x) => x[1]));
    const service = /\/connections\/services\/(\$\{[^}]+\}|[a-z_]+)\/setup/.test(src);
    return { node: [...new Set([...node, ...listed])], service };
}

test('the list of connection pages is read from the page files', () => {
    assert.deepEqual(CONNECTION_PAGES, [
        'resources/js/Pages/Node/Backups.vue',
        'resources/js/Pages/Node/Reach.vue',
        'resources/js/Pages/Operator/Dns.vue',
        'resources/js/Pages/Personal/Connections.vue',
        'resources/js/Pages/Personal/Payments.vue',
        'resources/js/Pages/Personal/ServiceSetup.vue',
        'resources/js/Pages/Personal/Services.vue',
        'resources/js/Pages/Setup/Steps/ConnectStep.vue',
    ], 'a new page that takes a typed key: give it a link to its wizard, then add it to this list');
});

test('every connection page opens the provider wizard', () => {
    const problems = [];
    for (const rel of CONNECTION_PAGES) {
        if (ARE_GUIDED[rel]) { assert.ok(ARE_GUIDED[rel].length > 20); continue; }
        const links = wizardLinks(read(rel));
        if (!links.service && links.node.length === 0) problems.push(`${rel}: no link to /connections/setup/<id> or /connections/services/<id>/setup`);
        for (const id of links.node) if (!recipes.node[id]) problems.push(`${rel}: the wizard ${id} is not in setupRecipes.json`);
    }
    assert.deepEqual(problems, []);
    for (const rel of Object.keys(ARE_GUIDED)) assert.ok(CONNECTION_PAGES.includes(rel), `${rel} still takes a typed key`);
});

test('each box service that sends the person to a connection page is linked from that page', () => {
    for (const [id, recipe] of Object.entries(recipes.node)) {
        for (const step of recipe.steps.filter((s) => s.kind === 'open' && PAGE_OF_HREF[s.href])) {
            const links = wizardLinks(read(PAGE_OF_HREF[step.href]));
            assert.ok(links.node.includes(id), `${PAGE_OF_HREF[step.href]} links the wizard ${id}`);
        }
    }
    for (const id of ['backup_target', 'dns_credential', 'payment_account']) {
        const r = recipes.node[id];
        assert.ok(r, `${id} is a box service with a wizard`);
        assert.deepEqual(r.steps.map((s) => s.kind), ['need', 'open', 'check', 'finish']);
        const keys = [`srp_${id}_name`, `srp_${id}_need`, `srp_${id}_done`, `srp_${id}_enter_t`, `srp_${id}_enter_b`, ...r.steps[1].fields.map((f) => `srp_${id}_f_${f}`)];
        for (const key of keys) assert.ok(words[key] && !words[key].includes('\u2014'), `c_personal.${key} is in the catalogue`);
    }
    assert.equal(recipes.node.backup_target.operator_only, true);
    assert.equal(recipes.node.dns_credential.operator_only, true);
    assert.ok(!recipes.node.payment_account.operator_only, 'a person sets up their own payment account');
});

test('a typed key goes in a hidden text field, never a password field', () => {
    const field = read('resources/js/Components/Wizard/SecretInput.vue');
    assert.match(field, /<input[^>]*type="text"[^>]*class="field-input settings-secret"/s);
    assert.match(field, /'is-hidden': !shown/);
    assert.match(field, /autocomplete="off"/);
    for (const rel of [...CONNECTION_PAGES, ...vueFiles('resources/js/Components/Wizard')]) {
        // A password field is the person's own sign-in password only (the browser may fill it). A key is never one.
        for (const tag of read(rel).match(/<input\b[^>]*type=["']password["'][^>]*>/g) ?? []) {
            assert.match(tag, /autocomplete="(current|new)-password"/, `${rel}: a key field is never type=password`);
        }
    }
});
