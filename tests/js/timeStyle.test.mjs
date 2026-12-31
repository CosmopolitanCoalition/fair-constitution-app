import test from 'node:test';
import assert from 'node:assert/strict';
import { clockStyle, isoText, startTimeStyle } from '../../resources/js/lib/timeStyle.js';

const at = new Date('2026-12-31T19:05:09Z'), NY = { timeZone: 'America/New_York' };

test('the ISO form writes the day and the 24 hour time, and leaves names of days and months to the language', () => {
    assert.equal(isoText(at, 'both', 'en', { ...NY, dateStyle: 'medium', timeStyle: 'short' }), '2026-12-31 14:05');
    assert.equal(isoText(at, 'time', 'en', { ...NY, hour: 'numeric', minute: '2-digit' }), '14:05');
    assert.equal(isoText(at, 'date', 'en', { ...NY, month: 'short', day: 'numeric' }), '2026-12-31');
    assert.equal(isoText(at, 'date', 'en', { ...NY, weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' }), 'Thursday 2026-12-31');
    assert.equal(isoText(at, 'both', 'en', { ...NY, weekday: 'short', hour: 'numeric', minute: '2-digit' }), 'Thu 14:05');
    assert.equal(isoText(at, 'both', 'en', NY), '2026-12-31 14:05:09');
    assert.equal(isoText(at, 'date', 'en', { weekday: 'long' }), null);
    assert.equal(isoText(at, 'date', 'en', { month: 'long', year: 'numeric' }), null);
    assert.equal(isoText(new Date('x'), 'both', 'en'), null);
    assert.equal(isoText(new Date('2026-12-31T05:00:00Z'), 'time', 'en', { ...NY, hour: 'numeric' }), '00:00');
});

test('the choice acts on every page through the functions of Date, and the language form is unchanged', () => {
    const before = at.toLocaleString('en-US', { ...NY, dateStyle: 'medium', timeStyle: 'short' });
    startTimeStyle();
    assert.equal(at.toLocaleString('en-US', { ...NY, dateStyle: 'medium', timeStyle: 'short' }), before);
    clockStyle.value = 'iso';
    assert.equal(at.toLocaleString('en-US', { ...NY, dateStyle: 'medium', timeStyle: 'short' }), '2026-12-31 14:05');
    assert.equal(at.toLocaleDateString('en-US', { ...NY, weekday: 'long' }), 'Thursday');
    clockStyle.value = 'language';
});
