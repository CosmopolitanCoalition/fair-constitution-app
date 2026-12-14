// node --test tests/js/cuts.test.mjs
//
// Lane cuts-formats (W-0636): the time words and range checks of the cut page, and the English keys they use.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { CUT_SHAPES, cutCropValue, cutFormatTime, cutKindFor, cutParseTime, cutRangeProblem } from '../../resources/js/lib/cuts.js';

const en = JSON.parse(readFileSync(new URL('../../resources/js/i18n/locales/en/c_personal.json', import.meta.url), 'utf8'));
const page = readFileSync(new URL('../../resources/js/Pages/Personal/ContentCuts.vue', import.meta.url), 'utf8');

test('a typed time is read as seconds, minutes and seconds, or hours', () => {
    assert.equal(cutParseTime('83.5'), 83.5);
    assert.equal(cutParseTime('1:05'), 65);
    assert.equal(cutParseTime('1:05,5'), 65.5);
    assert.equal(cutParseTime('1:02:03'), 3723);
    assert.equal(cutParseTime(12), 12);
    assert.equal(cutParseTime('1:75'), null);
    assert.equal(cutParseTime('-3'), null);
    assert.equal(cutParseTime('soon'), null);
    assert.equal(cutParseTime(''), null);
});

test('a time is written so it can be typed again', () => {
    assert.equal(cutFormatTime(65), '1:05');
    assert.equal(cutFormatTime(65.5), '1:05.5');
    assert.equal(cutFormatTime(3723), '1:02:03');
    assert.equal(cutFormatTime(null), '');
    for (const s of [0, 5.25, 59.999, 61, 3600.5]) assert.equal(cutParseTime(cutFormatTime(s)), s);
});

test('each shape has its job kind', () => {
    assert.deepEqual(CUT_SHAPES.map(s => cutKindFor(s.shape)), ['cut_clip', 'cut_vertical', 'cut_square', 'cut_short']);
});

test('the range checks match the server rules', () => {
    assert.equal(cutRangeProblem(5, 20, 'clip', 120), null);
    assert.equal(cutRangeProblem(null, 20, 'clip', 120), 'cut_bad_time');
    assert.equal(cutRangeProblem(5, 5.2, 'clip', 120), 'cut_too_short');
    assert.equal(cutRangeProblem(100, 130, 'clip', 120), 'cut_outside');
    assert.equal(cutRangeProblem(0, 61, 'short', 120), 'cut_short_too_long');
    assert.equal(cutRangeProblem(0, 60, 'short', 120), null);
    assert.equal(cutRangeProblem(0, 61, 'vertical', 120), null);
});

test('the crop is a word or a number from 0 to 100', () => {
    assert.equal(cutCropValue('left', ''), 'left');
    assert.equal(cutCropValue('number', '30'), 30);
    assert.equal(cutCropValue('number', '130'), null);
    assert.equal(cutCropValue('number', ''), null);
});

test('every key the page uses is in the English file', () => {
    const keys = new Set();
    for (const m of page.matchAll(/c_personal\.([a-z0-9_]+)/g)) keys.add(m[1]);
    for (const shape of ['clip', 'vertical', 'square', 'short']) { keys.add(`cut_shape_${shape}`); keys.add(`cut_shape_${shape}_hint`); }
    for (const f of ['vertical', 'square', 'original']) keys.add(`cut_frame_${f}`);
    for (const w of ['left', 'centre', 'right']) keys.add(`cut_crop_${w}`);
    for (const k of ['cut_bad_time', 'cut_too_short', 'cut_outside', 'cut_short_too_long']) keys.add(k);
    for (const k of keys) {
        if (k.endsWith('_')) continue;
        assert.ok(en[k] !== undefined, `missing key c_personal.${k}`);
    }
});
