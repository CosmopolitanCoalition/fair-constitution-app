// node --test tests/js/cornerStack.test.mjs
//
// THE BOTTOM START CORNER (W-0628, W-0623). The microphone line and the count downs share one corner.
// On a phone nothing may stand on the large countdown of a workout: the resting microphone state is
// its mark alone, the strip stands above the mark, and a timer the page shows itself is not in the strip.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { roomOf, TIMER_STRIP, VOICE_CHIP } from '../../resources/js/composables/useCornerStack.js';
import { PAGE_BEEPS, pageShows, ringTimers, shownByPage, stripTimers } from '../../resources/js/lib/timersOnPage.js';
import { micView } from '../../resources/js/lib/voiceLoopState.js';

const read = f => readFile(new URL('../../' + f, import.meta.url), 'utf8');

test('a part of the corner takes its height and a gap; a part that is not shown takes no room', () => {
    assert.equal(roomOf(47.2), 'calc(48px + var(--space-2))');
    for (const none of [0, null, undefined, NaN]) assert.equal(roomOf(none), '0rem');
});

test('the timer the page shows large is left out of the strip, and every other timer stays', () => {
    const rest = { id: 'r1' }, tea = { id: 't1' };
    pageShows(['r1']);
    assert.deepEqual(stripTimers([rest, tea]), [tea]);
    assert.deepEqual(ringTimers([rest, tea]), [tea], 'its end does not cover the page that shows it');
    pageShows([null]); // no rest runs
    assert.deepEqual(shownByPage.value, []);
    assert.deepEqual(stripTimers([rest, tea]), [rest, tea]);
    assert.deepEqual(ringTimers([rest, tea]), [rest, tea], 'on every other page it rings');
});

test('the strip stands above the microphone line and the page keeps room for both', async () => {
    const strip = await read('resources/js/Components/Timers/TimerStrip.vue');
    assert.match(strip, new RegExp(`\\.tmr-strip \\{[^}]*bottom: calc\\([^;]*var\\(${VOICE_CHIP}, 0rem\\)`));
    assert.match(strip, /useCornerStack\(strip, TIMER_STRIP\)/);
    // A rest that ends rings on every page but the workout page, which shows the end itself and makes a few sounds.
    assert.match(strip, /const ringing = computed\(\(\) => ringTimers\(ended\.value\)\)/);
    assert.match(strip, /if \(quiet && !loud && pageBeeps\.n < PAGE_BEEPS\) \{ pageBeeps\.n \+= 1; beep\(\); \}/);
    assert.ok(PAGE_BEEPS >= 1 && PAGE_BEEPS <= 5);
    // The count down stands out: the red of the theme, filled, with the colour of the page as ink.
    assert.match(strip, /\.tmr-chip \{[^}]*background: var\(--status-danger, CanvasText\); color: var\(--gov-bg, Canvas\)/);
    const css = await read('resources/css/cga/frame.css');
    const rules = css.match(/\.main-content \{ padding-block-end:[^}]*\}/g);
    assert.equal(rules.length, 2);
    for (const r of rules) assert.ok(r.includes(`var(${VOICE_CHIP}, 0rem)`) && r.includes(`var(${TIMER_STRIP}, 0rem)`), r);
});

test('on a phone the resting microphone state is the mark alone; an open microphone and a fault keep their words', async () => {
    const chip = await read('resources/js/Components/Jarvis/VoiceLoopChip.vue');
    // Only the state "closed" with no fault is made small.
    const small = chip.match(/\[data-device="phone"\][^{]*\{/g);
    assert.equal(small.length, 2);
    for (const rule of small) assert.match(rule, /\.vlp\[data-state="closed"\]:not\(\.bad\)/);
    assert.equal(micView({ state: 'idle', mic: 'ok' }).key, 'closed');
    assert.notEqual(micView({ state: 'listening' }).key, 'closed');
    assert.notEqual(micView({ state: 'idle', mic: 'ok', fault: 'stt_down' }).key, 'closed');
    // The words stay in the page for a screen reader.
    assert.match(chip, /<span class="vlp-line" :title="line">\{\{ line \}\}<\/span>/);
});

test('a workout on a phone and a TV opens with the countdown: the head is short and the rest comes before the exercise', async () => {
    const page = await read('resources/js/Pages/Personal/WorkoutMode.vue');
    assert.match(page, /<template v-if="!shortHead" #intro>/);
    assert.match(page, /<template v-if="!shortHead" #actions>/);
    assert.match(page, /const shortHead = computed\(\(\) => \(isPhone\.value \|\| deviceMode\.value === 'tv'\) && !!live\.value\)/);
    const stage = page.slice(page.indexOf('<!-- The live workout -->'));
    assert.ok(stage.indexOf('class="wm-clock-line"') < stage.indexOf('class="wm-name"'));
    assert.ok(stage.indexOf('class="wm-main"') < stage.indexOf('data-wm-row'));
    // The link to the workouts page is still on the page, under the workout.
    assert.ok(stage.indexOf('v-if="shortHead" href="/workspace/workouts"') > stage.indexOf('data-wm-row'));
    assert.match(page, /pageShows\(\[id\]\)/);
});
