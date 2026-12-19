/**
 * Lane F29-W5: the input rules of the flow page (Pages/Flows/Run.vue), kept free of Vue so a test
 * runs them over every step of every flow.
 *
 *   isBackKey(e, typing)   the Back of a keyboard and of every TV remote (Escape, BrowserBack,
 *                          GoBack, the key numbers of a webOS and a Tizen remote, Backspace outside a field)
 *   guardsGo(step)         true on a step where a press of the page's Next or of OK on the title could
 *                          do the step's act: an act step, and a screen with its own go-on button
 *   entryTarget(...)       the element that takes the focus after a step change
 *   ENTRY                  the controls that may take that focus: a choice, a switch, a field
 *
 * THE FOCUS RULE. After a step change the focus lands on the chosen option, else the first option or
 * field of the step, else the page's Next. It never lands on a button of the screen, so a second OK
 * cannot press the act of the new step (the ranked ballot page gives its review card the focus, never
 * Commit: this is the same rule). On a step that guards Next, the title takes the focus in place of
 * Next, and OK on the title does nothing there. A pointer user gets the title, for a screen reader.
 */
const BACK_KEYS = ['Escape', 'BrowserBack', 'GoBack'];
/* Back on a webOS remote and on a Tizen remote (lib/tvInput.js reads the same numbers). */
const BACK_CODES = [461, 10009];

export function isBackKey(e, typing = false) {
    if (!e) return false;
    return BACK_KEYS.includes(e.key) || BACK_CODES.includes(e.keyCode) || (e.key === 'Backspace' && !typing);
}

export function guardsGo(step) {
    return Boolean(step && (step.kind === 'act' || step.act || step.ownButtons === true));
}

export const ENTRY = 'input, textarea, select, button.fs-opt, button.fs-switch, [role="radio"], [role="checkbox"], [role="switch"]';

const usable = (el, shown) => {
    if (!el || !shown(el)) return false;
    const type = String(el.getAttribute?.('type') || el.type || '').toLowerCase();
    if (type === 'hidden') return false;
    if (el.disabled === true || el.getAttribute?.('aria-disabled') === 'true') return false;
    return !el.closest?.('[data-fs-next], [inert], [aria-hidden="true"]');
};

/**
 * @param {object} o
 * @param {Element} o.stage       the stage element (querySelector, querySelectorAll)
 * @param {object}  o.step        the step definition
 * @param {boolean} o.remote      a TV, or the last input was a key
 * @param {(id: string) => Element|null} o.byId
 * @param {(el: Element) => boolean} [o.shown]
 * @returns {Element|null}
 */
export function entryTarget({ stage, step, remote, byId, shown = (el) => Boolean(el) }) {
    // The title: #fs-h, or the first heading of a screen that draws its own (a screen with its own buttons).
    const title = byId('fs-h') || stage?.querySelector?.('h1') || stage?.querySelector?.('h2') || null;
    if (!remote) return title;
    if (!stage) return title;
    let el = stage.querySelector?.('[aria-checked="true"]') || null;
    if (!usable(el, shown)) el = [...(stage.querySelectorAll?.(ENTRY) || [])].find((x) => usable(x, shown)) || null;
    if (el && !step?.hero) return el;
    return guardsGo(step) ? title : byId('fs-next') || title;
}
