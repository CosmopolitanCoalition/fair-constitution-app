import test from 'node:test';
import assert from 'node:assert/strict';
import { distanceShown, maxWeight, unitStyle, weightKept, weightShown } from '../../resources/js/lib/units.js';
import { applyAppearance, resolveAppearance } from '../../resources/js/composables/useAppearance.js';

test('metric: a weight and a distance stay as they are', () => {
    unitStyle.value = 'metric';
    assert.equal(weightShown(22.46), 22.46);
    assert.equal(weightKept('22.5'), 22.5);
    assert.equal(distanceShown(5), 5);
});

test('imperial: every half pound a person types reads the same after it is kept in kilograms', () => {
    unitStyle.value = 'imperial';
    for (let lb = 0; lb <= maxWeight(); lb += 0.5) {
        const kg = weightKept(String(lb));
        assert.ok(kg <= 1000);
        assert.equal(weightShown(kg), lb);
    }
    assert.equal(weightKept('25'), 11.34);
    assert.equal(distanceShown(5), 3.1);
    assert.equal(distanceShown(42), 26);
});

test('an empty field is no weight', () => {
    for (const style of ['metric', 'imperial']) {
        unitStyle.value = style;
        for (const v of ['', null, undefined, 'x']) { assert.equal(weightShown(v), null); assert.equal(weightKept(v), null); }
    }
});

test('the choice of the person sets the units; with no choice they are metric', () => {
    applyAppearance(resolveAppearance({ values: { units: 'imperial' }, chosen: { units: 'imperial' } }, null), null);
    assert.equal(unitStyle.value, 'imperial');
    applyAppearance(resolveAppearance(null, null), null);
    assert.equal(unitStyle.value, 'metric');
});
