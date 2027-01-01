/**
 * A moving line figure for an exercise: two positions of a body, and every position between them.
 *
 * A position names the hip (h) and the shoulder (s). An arm or a leg is given by two angles (upper, lower), or by the
 * place of its hand (w) or ankle (a); then the elbow or the knee is worked out, so a limb never changes its length.
 * Angles: 0 is down, 90 is to the front (right), 180 is up. The view 'side' looks at the right side of a person.
 * The view 'front' looks at the person, and both sides move the same way. The drawings are our own.
 */
const TORSO = 50, UPPER = 27, FORE = 26, THIGH = 40, SHIN = 40;
export const FLOOR = 186;

const at = (p, angle, len) => [p[0] + Math.sin(angle * Math.PI / 180) * len, p[1] + Math.cos(angle * Math.PI / 180) * len];
const mix = (a, b, k) => (Array.isArray(a) ? a.map((v, i) => mix(v, b[i], k)) : a + (b - a) * k);

/** The joint between two points for two lengths. `side` 1 or -1 chooses on which side it bends. */
export function joint(from, to, l1, l2, side) {
    const dx = to[0] - from[0], dy = to[1] - from[1];
    const d = Math.max(Math.abs(l1 - l2) + 0.01, Math.min(l1 + l2 - 0.01, Math.hypot(dx, dy) || 0.01));
    const a = (l1 * l1 - l2 * l2 + d * d) / (2 * d), h = Math.sqrt(Math.max(0, l1 * l1 - a * a));
    const ux = dx / (Math.hypot(dx, dy) || 1), uy = dy / (Math.hypot(dx, dy) || 1);
    return [from[0] + ux * a - uy * h * side, from[1] + uy * a + ux * h * side];
}

const limb = (from, angles, l1, l2) => { const mid = at(from, angles[0], l1); return [from, mid, at(mid, angles[1], l2)]; };
const reach = (from, to, l1, l2, side) => [from, joint(from, to, l1, l2, side), to];

const stand = { h: [95, 100], s: [95, 50], a: [95, 180] };
const press = { h: [88, 142], s: [138, 142], a: [62, 180], knee: 1 };
const floorUp = { a: [30, 174], h: [105, 145], s: [152, 128], w: [152, 182], elbow: 1, toe: [-2, 9] };
const floorDown = { a: [30, 174], h: [110, 166], s: [160, 164], w: [152, 182], elbow: 1, toe: [-2, 9] };
const db = ['dumbbell'], bar = ['barbell'];
const bench = { bench: [60, 152, 160] };
const both = (base, a, b) => [{ ...base, ...a }, { ...base, ...b }];
const squat = (a, b, more) => ({ view: 'side', poses: [{ h: [95, 100], s: [95, 50], a: [95, 180], ...a }, { h: [68, 140], s: [91, 95], a: [95, 180], ...b }], ...more });
const front = (a, b, more) => ({ view: 'front', poses: [{ arm: a }, { arm: b }], ...more });

const PLANS = {
    'push-up': { view: 'side', poses: [floorUp, floorDown] },
    'incline-push-up': { view: 'side', box: [132, 142, 190], poses: [{ ...floorUp, h: [92, 122], s: [131, 90], w: [142, 140] }, { ...floorDown, h: [104, 144], s: [150, 124], w: [142, 140] }] },
    'bench-press': { view: 'side', ...bench, hold: bar, poses: both(press, { w: [138, 91], elbow: -1 }, { w: [132, 128], elbow: -1 }) },
    'dumbbell-bench-press': { view: 'side', ...bench, hold: db, poses: both(press, { w: [138, 91], elbow: -1 }, { w: [132, 128], elbow: -1 }) },
    'incline-dumbbell-press': { view: 'side', slope: [84, 154, 138, 108], hold: db, poses: [{ h: [88, 142], s: [126, 110], a: [62, 180], knee: 1, w: [130, 58], elbow: -1 }, { h: [88, 142], s: [126, 110], a: [62, 180], knee: 1, w: [124, 94], elbow: -1 }] },
    'dumbbell-fly': { view: 'lying', hold: db, poses: [{ arm: [172, 186] }, { arm: [98, 112] }] },
    'cable-crossover': front([82, 96], [28, -22], { hold: ['cable-high'] }),
    'chest-dip': { view: 'side', bars: [100, 104], poses: [{ h: [98, 101], s: [100, 51], w: [100, 102], leg: [8, -60], elbow: 1 }, { h: [94, 127], s: [110, 80], w: [100, 102], leg: [8, -60], elbow: 1 }] },
    'pull-up': { view: 'side', rig: [100, 22], poses: [{ h: [95, 124], s: [97, 74], w: [100, 22], leg: [4, -50], elbow: -1 }, { h: [90, 94], s: [93, 44], w: [100, 22], leg: [4, -50], elbow: -1 }] },
    'lat-pulldown': { view: 'side', seat: [70, 108, 148], hold: ['cable-up'], poses: [{ h: [88, 140], s: [86, 90], w: [98, 39], a: [118, 180], elbow: 1, knee: -1 }, { h: [88, 140], s: [80, 91], w: [98, 84], a: [118, 180], elbow: 1, knee: -1 }] },
    'barbell-row': { view: 'side', hold: bar, poses: [{ h: [72, 112], s: [113, 83], a: [92, 180], w: [114, 135], elbow: 1 }, { h: [72, 112], s: [113, 83], a: [92, 180], w: [98, 112], elbow: 1 }] },
    'dumbbell-row': { view: 'side', hold: db, poses: [{ h: [72, 112], s: [113, 83], a: [92, 180], w: [114, 135], elbow: 1 }, { h: [72, 112], s: [113, 83], a: [92, 180], w: [96, 106], elbow: 1 }] },
    'seated-cable-row': { view: 'side', seat: [48, 92, 158], hold: ['cable-front'], poses: [{ h: [70, 150], s: [78, 101], a: [140, 168], w: [128, 112], elbow: 1 }, { h: [70, 150], s: [66, 100], a: [140, 168], w: [86, 122], elbow: 1 }] },
    'inverted-row': { view: 'side', rig: [146, 86], poses: [{ a: [30, 174], h: [106, 153], s: [154, 138], w: [146, 86], elbow: 1 }, { a: [30, 174], h: [97, 131], s: [138, 104], w: [146, 86], elbow: 1 }] },
    deadlift: { view: 'side', hold: bar, poses: [{ h: [68, 130], s: [106, 98], a: [92, 180], w: [107, 150] }, { h: [95, 100], s: [95, 50], a: [95, 180], w: [102, 102] }] },
    'romanian-deadlift': { view: 'side', hold: bar, poses: [{ h: [95, 100], s: [95, 50], a: [95, 180], w: [102, 102] }, { h: [76, 105], s: [120, 81], a: [95, 180], w: [112, 133] }] },
    'kettlebell-swing': { view: 'side', hold: ['bell'], poses: [{ h: [72, 110], s: [112, 80], a: [95, 180], w: [84, 124] }, { h: [95, 100], s: [95, 50], a: [95, 180], w: [147, 56] }] },
    superman: { view: 'side', poses: [{ h: [92, 174], s: [142, 174], leg: [-90, -90], arm: [92, 92] }, { h: [92, 174], s: [141, 164], leg: [-102, -104], arm: [108, 108] }] },
    'face-pull': { view: 'side', hold: ['cable-front'], poses: both(stand, { w: [146, 48], elbow: 1 }, { w: [108, 36], elbow: 1 }) },
    shrug: { view: 'front', hold: db, poses: [{ arm: [8, 4], lift: 0 }, { arm: [8, 4], lift: 9 }] },
    'overhead-press': front([62, 172], [164, 184], { hold: ['bar-wide'], top: -20 }),
    'dumbbell-shoulder-press': front([62, 176], [162, 186], { hold: db, top: -20 }),
    'lateral-raise': front([10, 12], [88, 82], { hold: db }),
    'front-raise': { view: 'side', hold: db, poses: both(stand, { arm: [6, 10] }, { arm: [90, 88] }) },
    'rear-delt-fly': { view: 'bent', hold: db, poses: [{ arm: [4, -6] }, { arm: [84, 72] }] },
    'dumbbell-curl': { view: 'side', hold: db, poses: both(stand, { arm: [0, 8] }, { arm: [6, 146] }) },
    'barbell-curl': { view: 'side', hold: bar, poses: both(stand, { arm: [2, 12] }, { arm: [8, 142] }) },
    'triceps-pushdown': { view: 'side', hold: ['cable-high'], poses: both(stand, { arm: [2, 112] }, { arm: [2, 6] }) },
    'overhead-triceps-extension': { view: 'side', hold: db, poses: both(stand, { arm: [174, 306] }, { arm: [176, 182] }), top: -14 },
    'bench-dip': { view: 'side', box: [40, 132, 86], poses: [{ h: [97, 129], s: [84, 81], a: [152, 180], w: [80, 131], elbow: 1, knee: -1 }, { h: [100, 156], s: [88, 107], a: [152, 180], w: [80, 131], elbow: 1, knee: -1 }] },
    'skull-crusher': { view: 'side', ...bench, hold: bar, poses: both(press, { arm: [176, 180] }, { arm: [172, 78] }) },
    'bodyweight-squat': squat({ w: [122, 92] }, { w: [142, 92] }),
    'goblet-squat': squat({ w: [113, 66], elbow: 1 }, { w: [111, 112], elbow: 1 }, { hold: db }),
    'back-squat': squat({ w: [84, 48], elbow: -1 }, { w: [80, 92], elbow: -1 }, { hold: bar }),
    'front-squat': squat({ w: [108, 50], elbow: -1 }, { w: [106, 96], elbow: -1 }, { hold: bar }),
    thruster: { view: 'side', hold: bar, poses: [{ h: [68, 140], s: [91, 95], a: [95, 180], w: [108, 92], elbow: -1 }, { h: [95, 100], s: [95, 50], a: [95, 180], w: [99, -2], elbow: -1 }], top: -22 },
    lunge: { view: 'side', poses: [{ h: [84, 101], s: [84, 51], a: [84, 180], a2: [84, 180], arm: [0, 6] }, { h: [96, 133], s: [96, 83], a: [122, 180], a2: [42, 174], arm: [0, 6] }] },
    'reverse-lunge': { view: 'side', poses: [{ h: [114, 101], s: [114, 51], a: [114, 180], a2: [114, 180], arm: [0, 6] }, { h: [100, 133], s: [102, 83], a: [118, 180], a2: [46, 174], arm: [0, 6] }] },
    'split-squat': { view: 'side', poses: [{ h: [92, 108], s: [92, 58], a: [122, 180], a2: [56, 174], arm: [0, 6] }, { h: [96, 134], s: [97, 84], a: [122, 180], a2: [48, 174], arm: [0, 6] }] },
    'step-up': { view: 'side', box: [106, 152, 168], poses: [{ h: [92, 101], s: [95, 51], a: [126, 148], a2: [90, 180], arm: [0, 10] }, { h: [126, 69], s: [127, 19], a: [126, 148], a2: [124, 148], arm: [0, 10] }], top: -12 },
    'leg-press': { view: 'side', slope: [70, 166, 26, 110], plate: true, poses: [{ h: [74, 152], s: [42, 114], a: [112, 116], w: [66, 156] }, { h: [74, 152], s: [42, 114], a: [133, 99], w: [66, 156] }] },
    'leg-extension': { view: 'side', seat: [56, 112, 138], poses: [{ h: [76, 130], s: [70, 80], leg: [90, 2], arm: [4, 10] }, { h: [76, 130], s: [70, 80], leg: [90, 86], arm: [4, 10] }] },
    'leg-curl': { view: 'side', bench: [30, 148, 128], poses: [{ h: [88, 138], s: [38, 138], leg: [90, 90], arm: [20, 60] }, { h: [88, 138], s: [38, 138], leg: [90, 186], arm: [20, 60] }] },
    'glute-bridge': { view: 'side', poses: [{ h: [98, 174], s: [48, 174], a: [136, 180], arm: [88, 90], knee: -1 }, { h: [96, 150], s: [50, 172], a: [136, 180], arm: [84, 88], knee: -1 }] },
    'hip-thrust': { view: 'side', box: [28, 144, 66], poses: [{ h: [92, 170], s: [58, 134], a: [140, 180], arm: [70, 60], knee: -1 }, { h: [108, 139], s: [58, 136], a: [140, 180], arm: [80, 84], knee: -1 }] },
    'calf-raise': { view: 'side', poses: [{ h: [95, 100], s: [95, 50], a: [95, 180], toe: [14, 4], arm: [0, 6] }, { h: [99, 88], s: [99, 38], a: [99, 168], toe: [10, 16], arm: [0, 6] }] },
    'wall-sit': { view: 'side', wall: 58, still: true, poses: both({ h: [70, 140], s: [70, 90], a: [110, 180], arm: [30, 60] }, {}, {}) },
    plank: { view: 'side', still: true, poses: both({ a: [26, 174], h: [102, 158], s: [150, 148], arm: [0, 90], toe: [-2, 9] }, {}, {}) },
    crunch: { view: 'side', poses: [{ h: [102, 174], s: [52, 174], a: [138, 180], knee: -1, arm: [250, 120] }, { h: [102, 174], s: [60, 148], a: [138, 180], knee: -1, arm: [222, 92] }] },
    'sit-up': { view: 'side', poses: [{ h: [102, 174], s: [52, 174], a: [142, 180], knee: -1, arm: [250, 120] }, { h: [102, 174], s: [92, 125], a: [142, 180], knee: -1, arm: [180, 50] }] },
    'leg-raise': { view: 'side', poses: [{ h: [98, 176], s: [48, 176], leg: [92, 92], arm: [88, 90] }, { h: [98, 176], s: [48, 176], leg: [170, 172], arm: [88, 90] }] },
    'hanging-knee-raise': { view: 'side', rig: [100, 22], poses: [{ h: [98, 123], s: [99, 73], w: [100, 21], leg: [4, -46] }, { h: [95, 123], s: [99, 73], w: [100, 21], leg: [104, -6] }] },
    'dead-bug': { view: 'side', poses: [{ h: [98, 174], s: [48, 174], leg: [178, 90], leg2: [178, 90], arm: [180, 180], arm2: [180, 180] }, { h: [98, 174], s: [48, 174], leg: [96, 92], leg2: [178, 90], arm: [180, 180], arm2: [262, 264] }] },
    'bird-dog': { view: 'side', poses: [{ h: [76, 142], s: [126, 134], leg: [0, -90], leg2: [0, -90], arm: [0, 0], arm2: [0, 0] }, { h: [76, 142], s: [126, 134], leg: [0, -90], leg2: [-94, -92], arm: [0, 0], arm2: [98, 96] }] },
    'mountain-climber': { view: 'side', poses: [{ ...floorUp, a2: [30, 174] }, { ...floorUp, a2: [104, 172] }] },
    'hollow-hold': { view: 'side', still: true, poses: both({ h: [96, 174], s: [48, 160], leg: [104, 104], arm: [248, 248] }, {}, {}) },
    'ab-wheel-rollout': { view: 'side', hold: ['wheel'], poses: [{ h: [70, 141], s: [108, 109], a: [32, 180], w: [118, 161] }, { h: [96, 158], s: [144, 145], a: [32, 180], w: [194, 161] }] },
    'jumping-jack': { view: 'front', poses: [{ arm: [10, 8], leg: [3, 3] }, { arm: [150, 168], leg: [20, 20], lift: 4 }], top: -14 },
};
// Exercises with the movement of another one. The name and the words on the page say the difference.
const SAME = {
    'chin-up': 'pull-up', 'hammer-curl': 'dumbbell-curl', 'arnold-press': 'dumbbell-shoulder-press', 'close-grip-bench-press': 'bench-press', 'walking-lunge': 'lunge',
};

/** The movement of an exercise of the library, or null when none is drawn for it. */
export const motionOf = slug => PLANS[SAME[slug] || slug] || null;
/** Every exercise with a movement. */
export const moving = () => [...Object.keys(PLANS), ...Object.keys(SAME)];

/** A position between the two: k 0 is the first, 1 is the second. */
export function between(plan, k) {
    const [a, b] = plan.poses, out = {};
    for (const key of Object.keys(a)) out[key] = ['elbow', 'knee'].includes(key) ? a[key] : mix(a[key], b[key] ?? a[key], k);
    for (const key of Object.keys(b)) if (!(key in a)) out[key] = key === 'lift' ? b[key] * k : b[key];
    return out;
}

/** The lines of a side view: { head, torso, arm, leg, arm2, leg2, foot, foot2, hand }. */
export function sideBody(p) {
    // The back keeps its length while it turns.
    const d = Math.hypot(p.s[0] - p.h[0], p.s[1] - p.h[1]) || 1;
    const u = [(p.s[0] - p.h[0]) / d, (p.s[1] - p.h[1]) / d];
    const s = [p.h[0] + u[0] * TORSO, p.h[1] + u[1] * TORSO];
    const armTo = (angles, w) => (angles ? limb(s, angles, UPPER, FORE) : w ? reach(s, w, UPPER, FORE, p.elbow ?? 1) : null);
    const legTo = (angles, a) => (angles ? limb(p.h, angles, THIGH, SHIN) : a ? reach(p.h, a, THIGH, SHIN, p.knee ?? -1) : null);
    const arm = armTo(p.arm, p.w), leg = legTo(p.leg, p.a), arm2 = armTo(p.arm2, null), leg2 = legTo(p.leg2, p.a2);
    const toe = p.toe || [14, 4];
    const foot = l => {
        if (!l) return null;
        // A foot on the floor lies flat. In the air it stands across the shin.
        if (!p.leg && !p.leg2) return [l[2], [l[2][0] + toe[0], l[2][1] + toe[1]]];
        const shin = Math.atan2(l[2][0] - l[1][0], l[2][1] - l[1][1]) * 180 / Math.PI;
        return [l[2], at(l[2], shin + 80, 12)];
    };
    return { head: [s[0] + u[0] * 17, s[1] + u[1] * 17], torso: [p.h, s], arm, leg, arm2, leg2, foot: foot(leg), foot2: foot(leg2), hand: arm?.[2] ?? null, hand2: arm2?.[2] ?? null };
}

/** The lines of a view from the front. 'bent' is a person who leans to you, 'lying' one on a bench, seen from the feet. */
export function frontBody(p, view) {
    const lift = p.lift || 0;
    const top = view === 'lying' ? 128 : view === 'bent' ? 92 : 52, wide = 19;
    const arms = [1, -1].map(side => {
        const from = [100 + side * wide, top - lift], flip = a => (side === 1 ? a : -a);
        return limb(from, [flip(p.arm[0]), flip(p.arm[1])], UPPER, FORE);
    });
    const hip = view === 'bent' ? 104 : 102;
    const legs = view === 'lying' ? [] : [1, -1].map(side => limb([100 + side * 9, hip], (p.leg || [4, 2]).map(a => a * side), THIGH, SHIN));
    return { arms, legs, head: [100, view === 'lying' ? 124 : view === 'bent' ? 80 : 31 - lift / 3], top: top - lift, wide, hip };
}
