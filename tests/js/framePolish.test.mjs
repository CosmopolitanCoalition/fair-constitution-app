// node --test tests/js/framePolish.test.mjs
//
// Lane F2 (frame polish, design public/design/frame):
//   1. one owner of setup progress: the This box home and the Finish setting up card read the
//      same server count (SetupProgress::tally), each half with one name;
//   3. nothing floats over the page: Messages opens from the header, the display mode sits in the
//      person menu, and the call pill shows only while a call runs;
//   4. the paired-screen name is in the person menu, not in the header row;
//   7. "Set your home" opens the one named link.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { SET_HOME_HREF } from '../../resources/js/lib/spaces.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');
const en = JSON.parse(read('resources/js/i18n/locales/en/c_frame.json'));

test('1: the box home and the setup card read the one count, each half named once', () => {
    const box = read('resources/js/Pages/Frame/BoxHome.vue');
    assert.doesNotMatch(box, /setup_complete/, 'the stamp flag no longer names box setup');
    assert.match(box, /setup: \{ type: Object, default: null \}/);
    assert.match(box, /t\('c_frame\.pg_box_setup'\)/);
    assert.match(box, /t\('c_frame\.setup_count', \{ done: setup\.closed, total: setup\.total \}\)/);
    const card = read('resources/js/Components/Setup/FinishCard.vue');
    assert.match(card, /answer\.value\?\.progress/);
    assert.match(card, /t\('c_frame\.pg_box_setup'\)/);
    assert.match(card, /t\('c_frame\.setup_you_name'\)/);
    assert.match(card, /t\('c_frame\.setup_count'/);
    const bar = read('resources/js/Components/Setup/FinishStartedBar.vue');
    assert.match(bar, /t\('c_frame\.setup_you_name'\)/, 'the person notice has the same name as the person half');
    const ctl = read('app/Http/Controllers/Frame/SpacesController.php');
    assert.match(ctl, /'setup' => \$owner \? rescue\(fn \(\) => app\(SetupProgress::class\)->progress\(SetupContext::real\(\$request\), \$request->user\(\)\)\['box'\]/);
    assert.doesNotMatch(ctl, /'setup_complete'/);
    const api = read('app/Http/Controllers/Setup/SetupStepsController.php');
    assert.match(api, /'progress' => \$card\['progress'\]/);
    for (const k of ['pg_box_setup', 'setup_box_done', 'setup_box_open', 'setup_box_owner_only', 'setup_you_name', 'setup_count', 'messages']) {
        assert.ok(en[k], k);
        assert.ok(!/[—–]/.test(en[k]), 'no long dash in ' + k);
    }
    assert.equal(en.box_setup_done, undefined, 'the old "Setup is done" words are gone');
});

test('3: Messages is in the header; no launcher floats over the page', () => {
    const shell = read('resources/js/Layouts/AppShellV2.vue');
    assert.match(shell, /class="frame-icon-btn frame-messages"[^>]*@click="messenger\.togglePanel\(\)"/);
    assert.match(shell, /<DockHost header-launch \/>/);
    const host = read('resources/js/Components/Shell/DockHost.vue');
    assert.match(host, /<DockWindow :launcher="!props\.headerLaunch" \/>/);
    assert.match(host, /\.dock-host--head \{ inset-block-start: calc\(var\(--frame-head-h/);
    const win = read('resources/js/Components/Shell/DockWindow.vue');
    assert.match(win, /<div v-else-if="callOn \|\| props\.launcher" class="dock-win__pill">/, 'the pill shows only for a call when the header holds the button');
});

test('3: the display mode is drawn in the person menu, not as a chip over the page', () => {
    const chip = read('resources/js/Components/Jarvis/ModeChip.vue');
    assert.match(chip, /<Teleport defer to="#frame-mode-slot">/);
    assert.doesNotMatch(chip, /position: fixed/);
    const shell = read('resources/js/Layouts/AppShellV2.vue');
    assert.match(shell, /<div id="frame-mode-slot" class="frame-mode-slot"><\/div>/);
    // The parts that float while something runs stand clear of the rail and the touch bar.
    for (const [file, cls] of [['resources/js/Components/Jarvis/VoiceLoopChip.vue', '.vlp'], ['resources/js/Components/Timers/TimerStrip.vue', '.tmr-strip']]) {
        const src = read(file);
        const rule = src.slice(src.indexOf(cls + ' {'));
        assert.match(rule, /var\(--shell-rail-w, 0rem\)/, file);
        assert.match(rule, /var\(--frame-foot-h, 0rem\)/, file);
    }
});

test('4 and 5: the header shows the logo and the box name; the paired name is in the person menu', () => {
    const shell = read('resources/js/Layouts/AppShellV2.vue');
    assert.match(shell, /<span class="frame-boxname">\{\{ appName \}\}<\/span>/);
    assert.doesNotMatch(shell, /<span>\{\{ headerName \}\}<\/span>/);
    const css = read('resources/css/cga/frame.css');
    assert.match(css, /\.frame-head \.wordmark \{ flex: 0 100 auto; min-inline-size: 2rem; overflow: hidden; \}/);
    assert.match(css, /\.frame-boxname \{ line-height: 2rem; \}/); // whole on its own line, or not shown (accessibility run 2)
});

test('7: Set your home opens the one named link', () => {
    assert.equal(SET_HOME_HREF, '/civic/residency');
    const home = read('resources/js/Pages/Frame/CommunityHome.vue');
    assert.match(home, /<Link :href="SET_HOME_HREF"/);
    assert.doesNotMatch(home, /href="\/civic\/residency"/);
});
