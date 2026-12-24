// node --test tests/js/pageVoiceCoverage.test.mjs
//
// Pin (lane V1, W-0973): every page takes voice commands, or is listed here with the reason it takes
// none. A page takes them when it mounts in the one shell (Layouts/AppShellV2.vue), which holds the
// contract derived from the controls of the page (Components/Shell/PageVoice.vue, lib/pageVoice.js).
// A new page file with a frame of its own fails this test until it is listed with its reason.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const pagesDir = path.join(root, 'resources/js/Pages');
const read = (file) => readFileSync(path.join(root, file), 'utf8');
const walk = (dir) => readdirSync(dir, { withFileTypes: true }).flatMap((e) => (e.isDirectory() ? walk(path.join(dir, e.name)) : e.name.endsWith('.vue') ? [path.join(dir, e.name)] : []));
const files = walk(pagesDir).map((f) => path.relative(pagesDir, f).split(path.sep).join('/')).sort();

/** The frames that are the one shell. */
const SHELLS = ['AppShellV2', 'DeviceShell', 'CarShell'];

/** The pages with a frame of their own, each with the reason it takes no page voice commands. */
const NO_SHELL = {
    'Auth/ForgotPassword.vue': 'public sign-in page: nobody is signed in, so no voice key of a person has this screen',
    'Auth/Login.vue': 'public sign-in page: it takes a password, which is never set by voice',
    'Auth/Register.vue': 'public sign-in page: it takes a password, which is never set by voice',
    'Auth/ResetPassword.vue': 'public sign-in page: it takes a password, which is never set by voice',
    'Auth/TwoFactor.vue': 'public sign-in page: it takes a one-time code, which is never set by voice',
    'Auth/PhoneStep.vue': 'the step a phone opens by a one-time link: two buttons on a phone in the hand, and the guide it opens has the voice contract',
    'Device/Pair.vue': 'a screen that is not paired yet: it has no person and no voice key until the pairing is approved',
    'Flows/Held.vue': 'a guided flow page: it is spoken by the guided flow runner (SpokenFlows), not by page commands',
    'Flows/Run.vue': 'a guided flow page: every step has its spoken contract or the mark that it needs a screen (SpokenScreens)',
    'Invite/GuestAfter.vue': 'a guest page: a guest has no account, so no voice key of a person has this screen',
    'Invite/GuestJoin.vue': 'a guest page: a guest has no account, so no voice key of a person has this screen',
    'Invite/Landing.vue': 'a public invitation page: nobody is signed in',
    'Personal/DeckPresent.vue': 'a full-screen presentation: the slides are the whole screen and are moved by the presenter keys',
    'Personal/DeckPrint.vue': 'a print page: it is made for paper and has no control',
    'Personal/DisplayGuest.vue': 'a shared display in guest use: a guest has no account, so no voice key of a person has this screen',
    'Personal/DisplayPicker.vue': 'a shared display before a person is chosen: no person is signed in on it',
};

/** The parts of the guided flow page that live in the Pages folder. They are no pages. */
const FLOW_PARTS = 'Flows/screens/';

/** The frame a page file names: a shell name, 'null', or null when it names none (the default frame). */
function frameOf(src) {
    let frame = null;
    for (const block of src.match(/defineOptions\(\{[\s\S]*?\}\)/g) ?? []) {
        const m = block.match(/layout:\s*(?:\([^)]*\)\s*=>\s*h\(\s*)?([A-Za-z0-9_]+)/);
        if (m) frame = m[1];
    }
    return frame;
}

test('the default frame of a page is the one shell, and the one shell holds the voice contract', () => {
    assert.match(read('resources/js/app.js'), /if \(!\('layout' in page\.default\)\) \{\s*page\.default\.layout = DeviceShell;/);
    for (const shell of ['DeviceShell', 'CarShell']) assert.match(read(`resources/js/Layouts/${shell}.vue`), /<AppShellV2 v-bind="\$attrs"><slot \/><\/AppShellV2>/, shell);
    assert.match(read('resources/js/Layouts/AppShellV2.vue'), /<PageVoice \/>\s*<main id="main"/, 'the contract is mounted beside the page, outside every condition of the page');
});

test('every page mounts in the shell that holds the voice contract, or is listed with its reason', () => {
    const covered = [], listed = [], parts = [], missing = [];
    for (const file of files) {
        if (file.startsWith(FLOW_PARTS)) { parts.push(file); continue; }
        const frame = frameOf(read(`resources/js/Pages/${file}`));
        if (frame === null || SHELLS.includes(frame)) {
            assert.ok(!(file in NO_SHELL), `${file} mounts in the shell now: take it off the list`);
            covered.push(file);
        } else if (file in NO_SHELL) {
            assert.equal(frame, 'null', `${file} names a frame of its own`);
            listed.push(file);
        } else {
            missing.push(`${file} (frame ${frame})`);
        }
    }
    assert.deepEqual(missing, [], 'a page with a frame of its own has no voice contract and no listed reason');
    assert.deepEqual(Object.keys(NO_SHELL).filter((f) => !files.includes(f)), [], 'a listed page is gone: take it off the list');
    for (const [file, why] of Object.entries(NO_SHELL)) assert.ok(why.length > 20, file);
    // The numbers, stated. A change of a number is a change of coverage: raise or lower it deliberately.
    console.log(`page voice coverage: ${covered.length} pages in the shell, ${listed.length} listed with a reason, ${parts.length} parts of the guided flow page, ${files.length} files`);
    assert.equal(covered.length + listed.length + parts.length, files.length);
    assert.equal(listed.length, 16); // W-0666: the operator sign-in page ended (one sign-in); W-1108 added the step on a phone
    assert.ok(covered.length >= 280, `${covered.length} pages take voice commands`);
});

test('a page in the shell that takes a password keeps it out of the voice contract by the rule of the library', () => {
    // No page marks a password field by hand. The rule is in one place and it is by the kind of the field.
    const lib = read('resources/js/lib/pageVoice.js');
    assert.match(lib, /f\.voice === 'secret' \|\| f\.type === 'password'/);
    assert.match(lib, /if \(entry\.kind === 'secret' \|\| \(el && isSecretField\(factsOf\(el\)\)\)\) return \{ ok: false, why: 'secret' \};/);
    assert.match(lib, /value: isButtonInput \? \(attr\(el, 'value'\) \?\? ''\) : ''/, 'the value of a field is never read');
});
