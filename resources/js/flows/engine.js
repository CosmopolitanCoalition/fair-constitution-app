/**
 * Lane GF1: the path of a flow. Which steps show, in which order, where a run resumes, where Back
 * and Next go, and the progress. One owner in the front end; the server twin is
 * App\Services\Flows\FlowPath. The first start is a flow like the others (lane GF7).
 *
 * A step shows when: it is no overlay, it is not planned, the run's variant is one of the step's
 * `variants`, and its `when` holds. `when` is a condition (condition.js).
 * The facts: { variant, mode, signed_in, subject }. mode is the run mode (real | practice); variant
 * is the variant the run follows (the first start: box | owner | person), or null.
 */
import { evaluate } from './condition.js';

function holds(cond, answers, facts) {
    if (cond === undefined || cond === null) return true;
    return evaluate(cond, { answers: answers || {}, facts: facts || {} });
}

/** True when the step shows in this run. */
export function isShown(step, answers = {}, facts = {}) {
    if (!step || step.overlay || step.planned) return false;
    const variants = step.variants;
    if (Array.isArray(variants) && !variants.includes(facts?.variant)) return false;
    return holds(step.when, answers, facts);
}

/** The ids of the steps this run shows, in order. */
export function pathFor(steps, answers = {}, facts = {}) {
    return steps.filter((s) => isShown(s, answers, facts)).map((s) => s.id);
}

export function firstStep(steps, answers = {}, facts = {}) {
    return pathFor(steps, answers, facts)[0] || null;
}

/** The next shown step after this one, or null at the end. */
export function nextStep(steps, id, answers = {}, facts = {}) {
    const at = steps.findIndex((s) => s.id === id);
    for (let i = at + 1; i < steps.length; i++) {
        if (isShown(steps[i], answers, facts)) return steps[i].id;
    }
    return null;
}

/** The shown step before this one, or null on the first. Back follows the branch the answers took. */
export function prevStep(steps, id, answers = {}, facts = {}) {
    const at = steps.findIndex((s) => s.id === id);
    for (let i = at - 1; i >= 0; i--) {
        if (isShown(steps[i], answers, facts)) return steps[i].id;
    }
    return null;
}

/**
 * Where a run resumes: the kept position when it still shows; else the next step that shows after
 * it; else the first step.
 */
export function resumeAt(steps, at, answers = {}, facts = {}) {
    const step = steps.find((s) => s.id === at) || null;
    if (step && isShown(step, answers, facts)) return at;
    if (step) {
        const next = nextStep(steps, at, answers, facts);
        if (next) return next;
    }
    return firstStep(steps, answers, facts);
}

/** True when Next may go on from this step: its `valid` holds (absent: always). */
export function canGoOn(steps, id, answers = {}, facts = {}) {
    const step = steps.find((s) => s.id === id);
    return !step || holds(step.valid, answers, facts);
}

/** The progress of a step: position, count, percent and chapter (null when the step has none). */
export function progress(steps, id, answers = {}, facts = {}) {
    const path = pathFor(steps, answers, facts);
    const index = Math.max(0, path.indexOf(id));
    const count = path.length;
    return {
        index,
        count,
        pct: count > 1 ? Math.round((index / (count - 1)) * 100) : 100,
        chapter: steps.find((s) => s.id === id)?.chapter || null,
    };
}
