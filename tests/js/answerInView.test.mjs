/* W-0548 - on a phone a person presses a button far below the top of a page. The error or the result
   stands at the top, so the page moves to it. Without this the person pressed "Start" and saw nothing. */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { inView } from '../../resources/js/composables/useAnswerInView.js';

const read = p => readFileSync(new URL('../../' + p, import.meta.url), 'utf8').replace(/\r\n/g, '\n');

test('an answer above the screen or under the header is out of view', () => {
    assert.equal(inView({ top: -900, bottom: -860 }, 88, 772), false);
    assert.equal(inView({ top: 40, bottom: 80 }, 88, 772), false);
    assert.equal(inView({ top: 100, bottom: 140 }, 88, 772), true);
    assert.equal(inView({ top: 760, bottom: 800 }, 88, 772), false);
});

test('the pages a phone uses for messages, notices, calendar sync and the watch move to their answer', () => {
    for (const page of ['Messages', 'Notifications', 'DavSync', 'NodeCare']) {
        const vue = read(`resources/js/Pages/Personal/${page}.vue`);
        assert.match(vue, /const answers = useAnswerInView\(\[error, notice\]\)/, page);
        const box = vue.slice(vue.indexOf('<div ref="answers" class="page-answers">')).split('\n        </div>')[0];
        assert.match(box, /v-if="error" role="alert"/, page);
        assert.match(box, /v-if="notice" role="status"/, page);
    }
    assert.match(read('resources/css/cga/frame.css'), /\.page-answers:empty \{ display: none; \}/);
});

test('the people of the household are one touch away on the messages page', () => {
    const vue = read('resources/js/Pages/Personal/Messages.vue');
    assert.match(vue, /v-for="p in housemates"[^>]*@click="startWith\(p\)"/);
    assert.match(vue, /api\('', 'POST', \{ user_id: person\.id \}\)/);
});
