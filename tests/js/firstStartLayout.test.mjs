// node --test tests/js/firstStartLayout.test.mjs
//
// Lane S6: the first-start frame on every screen class, and two texts of the This box home.
//   1. The frame is exactly the viewport (100dvw x 100dvh, no transform) and is never a scroll box:
//      it clips. With overflow: hidden, focus() and scrollIntoView() moved it by up to the aura's
//      20% of room, which cut the top bar and the left edge on the TV.
//   2. The rows are top bar (auto), stage (minmax(0, 1fr), the only part that scrolls), nav (auto).
//   3. The nav always holds Next. On a screen with its own buttons, Next presses the button the
//      screen marks with data-fs-next, which hides in the stage.
//   4. The two sound buttons are inside the frame on every step, Welcome included.
//   5. Compact tiles (language names) size to their words and never break inside a word.
//   7. The step "Where is this box?" on a narrow screen: smaller parts for this step only, and the
//      assistant row leaves the screen while it says the words of the title.
//   6. A linked box's state reads as plain words with a shape; the copy times read as sentences.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { PEER_STATES, backupWhen, peerState } from '../../resources/js/lib/spaces.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');
const css = read('resources/css/cga/first-start.css');
// Lane GF7: the first start runs on the flow page (presentation "welcome").
const flow = read('resources/js/Pages/Flows/Run.vue');
const rule = (sel) => {
    const i = css.indexOf('\n' + sel + ' {');
    assert.ok(i >= 0, 'rule ' + sel + ' exists');
    return css.slice(i, css.indexOf('}', i));
};

test('1: the frame is the viewport, clips, and has no transform', () => {
    const fs = rule('.fs');
    assert.match(fs, /position: fixed; inset: 0 auto auto 0; transform: none;/);
    assert.match(fs, /width: 100dvw;/);
    assert.match(fs, /height: 100dvh;/);
    assert.match(fs, /overflow: clip;/);
    assert.match(css, /html\.fs-on, html\.fs-on body \{[^}]*overflow: clip;/);
    assert.match(rule('.fs-stage-wrap'), /overflow: clip;/);
    assert.match(rule('.fs-asst'), /overflow: clip;/);
    // The light of the aura reaches 20% past the frame. The aura itself is the size of the frame and clips,
    // so it gives the frame nothing wider than the screen and no room to scroll.
    assert.match(rule('.fs-aura'), /inset: 0;[^}]*overflow: clip;/);
    assert.match(css, /\.fs-aura::before \{ content: ''; position: absolute; inset: -20%;/);
    // No rule of this file scales or moves the frame itself.
    assert.doesNotMatch(css, /\.fs\s*\{[^}]*transform: (?!none)/);
});

test('2: rows top / stage minmax(0, 1fr) / nav, and only the stage scrolls', () => {
    assert.match(rule('.fs'), /grid-template-rows: auto minmax\(0, 1fr\) auto;/);
    assert.match(css, /\.fs\.fs-hero \{[^}]*grid-template-rows: auto auto minmax\(0, 1fr\) auto;/);
    assert.match(rule('.fs-stage'), /overflow-x: hidden; overflow-y: auto;/);
    // Every layout that redefines the rows keeps the stage row flexible and bounded.
    for (const m of css.matchAll(/grid-template-rows: ([^;]+);/g)) assert.match(m[1], /minmax\(0, 1fr\)/);
});

test('3: the nav always renders Next; a screen with its own buttons marks the one it presses', () => {
    const nav = flow.slice(flow.indexOf('<footer class="fs-nav"'), flow.indexOf('</footer>'));
    assert.match(nav, /<button id="fs-next" type="button"/);
    assert.doesNotMatch(nav, /v-if="[^"]*"[^>]*id="fs-next"/, 'Next has no v-if');
    assert.match(flow, /querySelectorAll\('\[data-fs-next\]'\)/);
    assert.match(flow, /el\.form\.requestSubmit\(el\)/);
    assert.match(css, /\.fs-stage \[data-fs-next\] \{ display: none; \}/);
    // The frame never scrolls for focus: focus without scroll, then the stage alone moves.
    assert.doesNotMatch(flow, /preventScroll: false/);
    // Lane GF1: the step list is data now (resources/flows/first-start.json); ownButtons is the own flag.
    const own = JSON.parse(read('resources/flows/first-start.json')).steps.filter((s) => s.ownButtons).map((s) => s.screen);
    assert.ok(own.length >= 9, 'own steps found');
    const lane = {
        StartPoint: 'Components/FirstStart/StartPointStep.vue', FindBox: 'Components/FirstStart/FindBoxStep.vue',
        Restore: 'Components/FirstStart/RestoreStep.vue', Who: 'Components/FirstStart/WhoStep.vue',
        Home: 'Components/FirstStart/HomeStep.vue', Uses: 'Components/FirstStart/UsesStep.vue',
        Where: 'Components/FirstStart/WhereStep.vue', Places: 'Components/FirstStart/PlacesStep.vue',
        Ready: 'Components/FirstStart/ReadyStep.vue', Reach: 'Components/Reach/ReachCheckStep.vue',
    };
    for (const name of own) {
        assert.ok(lane[name], 'own step ' + name + ' has a known component');
        assert.match(read('resources/js/' + lane[name]), /data-fs-next/, name + ' marks its go-on button');
    }
    // The join check's "the digits match" is a decision of the person, never pressed by Next.
    assert.doesNotMatch(read('resources/js/Components/FirstStart/FindBoxStep.vue'), /data-fs-next[^>]*confirmDigits/);
});

test('4: the two sound buttons sit inside the frame on every step', () => {
    const tpl = flow.slice(flow.indexOf('<template>'));
    const fsOpen = tpl.indexOf('<div class="fs"');
    const sound = tpl.indexOf('<div class="fs-sound">');
    assert.ok(fsOpen >= 0 && sound > fsOpen, 'the sound buttons are a child of the frame');
    assert.doesNotMatch(tpl.slice(sound, tpl.indexOf('>', sound) + 1), /v-if|v-show/, 'no step hides them');
    // Lane GF7: the welcome look has the two buttons (music, all sound); the plain look has one.
    const box = tpl.slice(sound, tpl.indexOf('</div>', sound));
    assert.match(box, /<template v-if="welcome">[\s\S]*music_button[\s\S]*sound_button[\s\S]*<\/template>/);
    assert.match(rule('.fs-sound'), /position: absolute; z-index: 30; top: [^;]+; inset-inline-end:/);
    assert.match(css, /\.fs > :not\(\.fs-aura, \.fs-tap, \.fs-sound\)/);
});

test('5: compact tiles size to their words', () => {
    assert.match(css, /\.fs-opts--compact \{[^}]*display: flex; flex-wrap: wrap;/);
    assert.match(css, /\.fs-opts--compact > \.fs-opt \{ flex: 1 1 auto; width: auto;/);
    assert.match(css, /\.fs-opts--compact \.fs-opt-t \{ overflow-wrap: normal; word-break: normal; hyphens: none; \}/);
    assert.doesNotMatch(css, /overflow-wrap: anywhere; \}\n\.fs-opt-d/, 'option titles never break anywhere');
    assert.match(css, /:root\[data-screen='tv'\] \.fs\.fs-hero \.fs-cap \{ max-width: 40ch; \}/);
});

test('6: link states and copy times are plain sentences', () => {
    const en = JSON.parse(read('resources/js/i18n/locales/en/c_frame.json'));
    const model = read('app/Models/FederationPeer.php');
    const states = [...model.matchAll(/const STATUS_\w+ = '(\w+)'/g)].map((m) => m[1]);
    assert.ok(states.includes('trust_established'));
    assert.deepEqual(Object.keys(PEER_STATES).sort(), [...states].sort(), 'every state the code can return');
    for (const s of [...states, 'nonsense']) {
        const p = peerState(s);
        assert.ok(en[p.key.replace('c_frame.', '')], p.key + ' has words');
        assert.ok(p.icon && p.tone, s + ' has a shape');
        assert.doesNotMatch(en[p.key.replace('c_frame.', '')], /_/);
    }
    const box = read('resources/js/Pages/Frame/BoxHome.vue');
    assert.doesNotMatch(box, /\{\{ p\.status \}\}/, 'the raw code never shows');
    assert.match(box, /<Icon :name="peerState\(p\.status\)\.icon"/);
    assert.deepEqual(backupWhen('hourly'), ['c_frame.box_backup_hourly', {}]);
    assert.deepEqual(backupWhen('dailyAt 02:40'), ['c_frame.box_backup_daily_at', { time: '02:40' }]);
    assert.deepEqual(backupWhen('weekly'), ['c_frame.box_backup_weekly', {}]);
    assert.deepEqual(backupWhen('30 * * * *'), ['c_frame.box_backup_cron', { cron: '30 * * * *' }]);
    assert.equal(en.box_backup_people, 'A copy of the people is made {when}.');
    assert.match(en.box_backup_daily_at, /\{time\}/);
    assert.equal(en.box_backup_when, undefined, 'the joined line is gone');
});

test('7: the Where step on a narrow screen', () => {
    const at = css.indexOf('.fs-stage:has(.fs-where)');
    const block = css.slice(css.lastIndexOf('@media', at), css.indexOf('/* Short and wide', at));
    assert.match(block, /^@media \(max-aspect-ratio: 1\/1\) and \(max-width: 63\.99rem\), \(max-width: 29\.99rem\) \{/);
    // Each rule of the block names the step, so no other step or flow changes.
    for (const m of block.replace(/\/\*[\s\S]*?\*\//g, '').matchAll(/^ {2}(\S[^{]*)\{/gm)) assert.match(m[1], /\.fs-where|data-fs-title-said/, m[1]);
    // The row is cut from the screen and stays for a screen reader; the line about a missing voice keeps it.
    assert.match(block, /\.fs:has\(\[data-fs-title-said\]\):not\(:has\(\.fs-novoice\)\) > \.fs-asst \{[^}]*clip-path: inset\(50%\)/);
    assert.doesNotMatch(block, /display: none|visibility: hidden/);
    const where = read('resources/js/Components/FirstStart/WhereStep.vue');
    assert.match(where, /class="fs-where /);
    assert.match(where, /tile\.scrollIntoView\(\{ block: 'start' \}\)/);
    // A row of buttons wraps on a narrow screen.
    for (const name of ['WhereStep', 'PlacesStep', 'WhoStep']) {
        assert.doesNotMatch(read('resources/js/Components/FirstStart/' + name + '.vue'), /class="flex (items-center )?gap-3"/, name);
    }
});
