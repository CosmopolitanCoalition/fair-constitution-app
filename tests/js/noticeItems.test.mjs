// node --test tests/js/noticeItems.test.mjs
//
// Work row W-0919: a phone notice opens its item. The address of a task reminder names the task, and
// the task page opens that row. The service worker keeps every item address on this node, and the
// phone app opens it inside the app. Needs no installed package and no database.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { itemFromAddress } from '../../resources/js/lib/noticeItem.js';

const read = (path) => readFileSync(new URL('../../' + path, import.meta.url), 'utf8');
const ORIGIN = 'https://box.example.test';
const context = { URL };
context.self = context;
vm.createContext(context);
vm.runInContext(read('public/sw-rules.js'), context);
const { safePath } = context.swRules;

const ID = '1b4e28ba-2fa1-11d2-883f-0016d3cca427';

test('the task page reads the task id from the address of the notice', () => {
    assert.equal(itemFromAddress(`/workspace/tasks?task=${ID}`, 'task'), ID);
    assert.equal(itemFromAddress(`/workspace/tasks?task=${ID.toUpperCase()}#x`, 'task'), ID);
    assert.equal(itemFromAddress('/workspace/tasks', 'task'), null);
    assert.equal(itemFromAddress('/workspace/tasks?task=1;DROP', 'task'), null);
    assert.equal(itemFromAddress(`/workspace/tasks?other=${ID}`, 'task'), null);
    assert.equal(itemFromAddress(null, 'task'), null);
});

test('the service worker keeps each item address on this node', () => {
    for (const path of [`/workspace/tasks?task=${ID}`, `/elections/${ID}/ranked-ballot`, `/legislatures/${ID}/emergency-powers`,
        `/cases/${ID}`, `/rooms/committee/${ID}`, `/civic/petitions/${ID}`, '/system/clocks?clock=CLK-04', '/economy/stipend']) {
        assert.equal(safePath(path, ORIGIN), ORIGIN + path, path);
    }
    // An address of another site falls back to the app of this node.
    assert.equal(safePath('https://evil.example.test/cases/1', ORIGIN), ORIGIN + '/system/app');
    assert.equal(safePath('//evil.example.test/x', ORIGIN), ORIGIN + '/system/app');
});

test('a tap opens the item inside the app, and the pages open the item they are given', () => {
    const sw = read('public/sw.js');
    assert.match(sw, /safePath\(/, 'the worker passes the notice address through safePath');
    const phone = read('resources/js/lib/phoneApp.js');
    assert.match(phone, /router\.visit/, 'the app opens the address through the router');
    const tasks = read('resources/js/Pages/Personal/Tasks.vue');
    assert.match(tasks, /itemFromAddress\(usePage\(\)\.url, 'task'\)/);
    assert.match(tasks, /data-task-in-front/);
    assert.match(tasks, /openEdit\(task\)/);
    const clocks = read('resources/js/Pages/System/Clocks.vue');
    assert.match(clocks, /data-clock-in-front/);
});
