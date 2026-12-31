import test from 'node:test';
import assert from 'node:assert/strict';
import { letSliderGo, pressSlider, sliderHeld } from '../../resources/js/lib/sliderHold.js';

const slider = screen => ({ tagName: 'INPUT', type: 'range', dataset: {}, on: {}, addEventListener(n, f) { this.on[n] = f; }, ownerDocument: { documentElement: { dataset: { screen } } } });

test('on a television OK takes hold of a slider, and OK or a lost focus lets it go', () => {
    const s = slider('tv');
    assert.equal(sliderHeld(s), false);
    assert.equal(pressSlider(s), true); assert.equal(sliderHeld(s), true);
    assert.equal(pressSlider(s), true); assert.equal(sliderHeld(s), false);
    pressSlider(s); s.on.blur(); assert.equal(sliderHeld(s), false);
    pressSlider(s); letSliderGo(s); assert.equal(sliderHeld(s), false);
});

test('at a desk the arrows move a slider at once, and other controls are left alone', () => {
    const s = slider('monitor');
    assert.equal(sliderHeld(s), true); assert.equal(pressSlider(s), false);
    assert.equal(sliderHeld({ tagName: 'BUTTON' }), false); assert.equal(pressSlider(null), false); letSliderGo(null);
});
