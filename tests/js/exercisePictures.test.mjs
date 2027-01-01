/** The moving figure and the muscle map: every drawn exercise is one of the library, limbs keep their length, and the areas are those of the node. */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { between, frontBody, motionOf, moving, sideBody } from '../../resources/js/lib/exerciseMotion.js';
import { SHAPES, figure, roleOf } from '../../resources/js/lib/muscleMap.js';

const php = f => readFileSync(new URL(`../../app/Services/Workouts/${f}.php`, import.meta.url), 'utf8');
const far = (a, b) => Math.hypot(a[0] - b[0], a[1] - b[1]);

test('a movement belongs to an exercise of the library', () => {
    const slugs = [...php('ExerciseCatalogue').matchAll(/^ {8}\['([a-z0-9-]+)', '/gm)].map(m => m[1]);
    assert.ok(slugs.length > 80);
    for (const slug of moving()) { assert.ok(slugs.includes(slug), slug); assert.equal(motionOf(slug).poses.length, 2); }
    assert.equal(motionOf('stationary-bike'), null);
    assert.equal(motionOf(null), null);
});

test('an arm and a leg keep their length through the whole movement', () => {
    for (const slug of moving()) {
        const plan = motionOf(slug);
        for (let k = 0; k <= 1.0001; k += 0.1) {
            const p = between(plan, k);
            const b = plan.view === 'side' ? sideBody(p) : frontBody(p, plan.view);
            const arms = plan.view === 'side' ? [b.arm, b.arm2] : b.arms, legs = plan.view === 'side' ? [b.leg, b.leg2] : b.legs;
            for (const a of arms.filter(Boolean)) { assert.ok(Math.abs(far(a[0], a[1]) - 27) < 1, `${slug} upper arm`); assert.ok(far(a[1], a[2]) < 32, `${slug} forearm ${far(a[1], a[2])}`); }
            for (const l of legs.filter(Boolean)) { assert.ok(Math.abs(far(l[0], l[1]) - 40) < 1, `${slug} thigh`); assert.ok(far(l[1], l[2]) < 46, `${slug} shin ${far(l[1], l[2])}`); }
        }
    }
});

test('the map has the areas the node names, and marks the main and the helping muscles', () => {
    const areas = [...php('ExerciseMuscles').match(/const AREAS = \[([\s\S]*?)\];/)[1].matchAll(/'([a-z-]+)'/g)].map(m => m[1]).sort();
    assert.deepEqual([...Object.keys(SHAPES.front), ...Object.keys(SHAPES.back)].sort(), areas);
    const m = { main: ['triceps'], help: ['chest'] };
    assert.equal(roleOf(m, 'triceps'), 'main');
    assert.equal(roleOf(m, 'abs'), '');
    assert.match(figure('back', m), /mm-main" data-area="triceps"/);
    assert.match(figure('front', m), /mm-help" data-area="chest"/);
});
