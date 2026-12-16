/* Setup flow wave V1 (W-0766): the one step list of the setup flow.
 *
 * The list lives in setupSteps.json. The server reads the same file (config/cga/setup_steps.php,
 * App\Support\SetupSteps), so the real flow, the rehearsal and the Finish card never disagree.
 * The English words of each step are in i18n/locales/en/c_setupflow.json:
 *   stage_<stage>, <slug>_title, <slug>_sees, <slug>_c1 .. <slug>_c<choices>
 * where <slug> is the step id with its dot written as an underscore (S1.2 -> S1_2).
 * The order rules are in lib/setupFlow.js. */
import data from './setupSteps.json';
import {
    backStep, contextForVariant, firstStep, hiddenReason, nextStep, stepScopes, stepSlug, visibleSteps,
} from '../lib/setupFlow.js';

export const SETUP_STEPS = data.steps;
export const SETUP_STAGES = data.stages;
export const SETUP_VARIANTS = data.variants;
export const SETUP_DEVICES = data.devices;

export { contextForVariant, stepSlug };

/** One step row by id, or null. */
export const setupStep = (id) => SETUP_STEPS.find((row) => row.id === id) ?? null;

export const setupVisible = (ctx, flow = null) => visibleSteps(data, ctx, flow);
export const setupHiddenReason = (id, ctx) => hiddenReason(data, id, ctx);
export const setupNext = (id, ctx) => nextStep(data, id, ctx);
export const setupBack = (id, ctx) => backStep(data, id, ctx);
export const setupFirst = (ctx, stage = null) => firstStep(data, ctx, stage);
export const setupScopes = (id, ctx) => stepScopes(data, id, ctx);

/** The catalogue keys of one step: title, sees and each choice line. */
export function setupStepKeys(id) {
    const row = setupStep(id);
    if (!row) return null;
    const base = 'c_setupflow.' + stepSlug(id);
    return {
        title: base + '_title',
        sees: base + '_sees',
        choices: Array.from({ length: row.choices }, (_, i) => `${base}_c${i + 1}`),
        stage: 'c_setupflow.stage_' + row.stage,
    };
}
