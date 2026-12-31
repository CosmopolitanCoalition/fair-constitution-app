// Pin (W-0585, W-0573): the node, host, device, sign-in, support and room pages use the shared
// components for every button and field, and every page under /node sits in the one node frame.
//
// A control is "plain" when its tag is written in a page outside the control slot of the shared
// Field component. A plain control is allowed only when it is in the list below, with its reason.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { PAGES } from '../../resources/js/registry/surfaces.js';

const jsRoot = fileURLToPath(new URL('../../resources/js', import.meta.url));
const FOLDERS = ['Pages/Node', 'Pages/Operator', 'Pages/Device', 'Pages/Auth', 'Pages/Support', 'Pages/Rooms', 'Components/Node'];

// [file, the most plain controls it may hold, why the shared component does not fit].
const ALLOWED = [
    ['Pages/Node/Home.vue', 2, 'Two choices that each show a note under the name. RadioGroup takes one plain line for a choice.'],
    ['Components/Node/WhichBox.vue', 3, 'A chip that opens a small panel, and two small buttons inside that panel. The chip holds a status badge and two lines of text, which the shared button does not take.'],
    ['Pages/Device/Car.vue', 3, 'The car screen needs targets 5rem tall and large text. Btn and Field have no large size.'],
    ['Pages/Device/Pair.vue', 2, 'The pairing screen is read from across a room. Btn has no large size.'],
    ['Pages/Node/AssistantStart.vue', 1, 'A large help tile that toggles on and off with aria-pressed, the same as the person tiles of a shared screen. Btn always adds the .btn look and has no tile variant.'],
    ['Components/Node/AssistantDrawer.vue', 1, 'The message box has a label that is not shown. Field always shows its label.'],
];

function vueFiles() {
    const out = [];
    for (const folder of FOLDERS) {
        for (const name of fs.readdirSync(path.join(jsRoot, folder))) {
            if (name.endsWith('.vue')) out.push(folder + '/' + name);
        }
    }
    return out.sort();
}

function templateOf(rel) {
    const src = fs.readFileSync(path.join(jsRoot, rel), 'utf8');
    const from = src.indexOf('<template>');
    const to = src.lastIndexOf('</template>');
    return from < 0 ? '' : src.slice(from, to);
}

const CONTROL = /<(button|input|select|textarea)\b[^>]*/g;
const SLOT = /<template #control[^>]*>[\s\S]*?<\/template>/g;

/** The controls of one page: those inside a Field control slot, and the plain ones outside. */
export function scan(template) {
    const inSlot = (template.match(SLOT) || []).flatMap((block) => block.match(CONTROL) || []);
    const plain = template.replace(SLOT, '').match(CONTROL) || [];
    return { inSlot, plain };
}

test('no plain button, input, select or textarea outside the allow list', () => {
    const allowed = Object.fromEntries(ALLOWED.map(([file, most]) => [file, most]));
    const over = [];
    let total = 0;
    for (const rel of vueFiles()) {
        const { plain } = scan(templateOf(rel));
        total += plain.length;
        if (plain.length > (allowed[rel] ?? 0)) over.push(`${rel}: ${plain.length} plain, ${allowed[rel] ?? 0} allowed`);
    }
    assert.deepEqual(over, []);
    // The count can go down, never up: 13 plain controls remain (9, plus 3 of the box chip added 2026-12-14,
    // plus the help tile of the assistant interview, f46510d6), all in the allow list.
    assert.ok(total <= 13, `plain controls: ${total}`);
});

test('every allowed file exists and gives a reason', () => {
    const files = new Set(vueFiles());
    for (const [file, most, why] of ALLOWED) {
        assert.ok(files.has(file), `${file} is a page of this scan`);
        assert.ok(most > 0 && why.length > 20, `${file} has a count and a reason`);
    }
});

test('a control inside a Field slot carries the shared class', () => {
    const wrong = [];
    for (const rel of vueFiles()) {
        for (const tag of scan(templateOf(rel)).inSlot) {
            const shared = /^<select/.test(tag) ? /class="[^"]*\bselect\b/ : /class="[^"]*\bfield-input\b/;
            if (!shared.test(tag)) wrong.push(`${rel}: ${tag.slice(0, 60)}`);
        }
    }
    assert.deepEqual(wrong, []);
});

test('every page under /node sits in the node frame and names a page of the registry', () => {
    const ids = new Set(PAGES.map((page) => page.id));
    for (const rel of vueFiles().filter((file) => file.startsWith('Pages/Node/'))) {
        const template = templateOf(rel);
        assert.match(template, /<NodeFrame[\s>]/, `${rel} uses NodeFrame`);
        assert.doesNotMatch(template, /<(PageScaffold|SettingsShell|NodeNav)\b/, `${rel} has no frame of its own`);
        // One page can stand for two rows of the registry (:page="a ? 'one' : 'two'"): both must be there.
        const either = [...(template.match(/<NodeFrame :page="([^"]*)"/)?.[1].matchAll(/[?:] '([^']+)'/g) || [])].map((m) => m[1]);
        const named = either.length && either.every((id) => ids.has(id)) ? [null, either[0]] : template.match(/<NodeFrame page="([^"]*)"/);
        // The page shown in place of a switched-off kit stands for many pages, so it marks none.
        if (rel !== 'Pages/Node/KitOff.vue') assert.ok(named && ids.has(named[1]), `${rel} names a registry page`);
    }
});

test('the node menu of its own is gone: the frame holds the only navigation', () => {
    assert.equal(fs.existsSync(path.join(jsRoot, 'Components/Node/NodeNav.vue')), false);
    assert.doesNotMatch(fs.readFileSync(path.join(jsRoot, 'Components/Node/NodeFrame.vue'), 'utf8'), /import NodeNav/);
});

test('no light-only colour and no password-type key field in these pages', () => {
    const lightOnly = /\b(bg-white|text-white|(?:bg|text|border|divide)-(?:slate|gray|sky|amber|emerald|rose|red|green|blue)-\d{2,3})\b/;
    for (const rel of vueFiles()) {
        const template = templateOf(rel);
        assert.doesNotMatch(template, lightOnly, `${rel} takes its colours from tokens`);
        if (!rel.startsWith('Pages/Auth/')) assert.doesNotMatch(template, /type="password"/, `${rel} has no password-type field`);
    }
});
