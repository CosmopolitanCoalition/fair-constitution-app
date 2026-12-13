// Pin: the five device modes and how a screen is sorted into one of them.
import test from 'node:test';
import assert from 'node:assert/strict';
import { DEVICE_MODES, detectDeviceMode } from '../../resources/js/lib/deviceMode.js';

test('there are five modes', () => {
    assert.deepEqual(DEVICE_MODES, ['phone', 'tablet', 'desktop', 'tv', 'car']);
});

test('a screen is sorted by plain facts', () => {
    assert.equal(detectDeviceMode({ width: 390, coarse: true, fine: false }), 'phone');
    assert.equal(detectDeviceMode({ width: 820, coarse: true, fine: false }), 'tablet');
    assert.equal(detectDeviceMode({ width: 1440, coarse: false, fine: true }), 'desktop');
    // A touch laptop has both pointers: it stays a desktop.
    assert.equal(detectDeviceMode({ width: 1000, coarse: true, fine: true }), 'desktop');
    // A narrow desktop window is drawn as a phone page.
    assert.equal(detectDeviceMode({ width: 480, coarse: false, fine: true }), 'phone');
});

test('a television is known by its browser or by having no pointer', () => {
    assert.equal(detectDeviceMode({ width: 1920, agent: 'Mozilla/5.0 (SMART-TV; Linux; Tizen 7.0)' }), 'tv');
    assert.equal(detectDeviceMode({ width: 1920, agent: 'Mozilla/5.0 (Web0S; Linux/SmartTV)' }), 'tv');
    assert.equal(detectDeviceMode({ width: 1920, coarse: false, fine: false }), 'tv');
});

test('a paired car screen is a car, whatever its size', () => {
    assert.equal(detectDeviceMode({ width: 1280, coarse: true, car: true }), 'car');
    assert.equal(detectDeviceMode({ width: 1024, agent: 'Mozilla/5.0 (Linux; Android Automotive 12)' }), 'car');
});
