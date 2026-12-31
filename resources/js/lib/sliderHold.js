/**
 * Sliders and the arrows of a remote (operator, 2026-12-31). On a television the arrows go past a slider, as past
 * any other control. OK takes hold of it: left and right then move its value, and OK or Back lets it go.
 * With a mouse, a finger or a keyboard at a desk nothing changes.
 */
const TV = doc => doc?.documentElement?.dataset?.screen === 'tv';
export const isSlider = el => el?.tagName === 'INPUT' && el.type === 'range';

/** True when left and right move the value of this slider. */
export const sliderHeld = el => isSlider(el) && (!TV(el.ownerDocument) || el.dataset.held !== undefined);

export function letSliderGo(el) { if (isSlider(el)) delete el.dataset.held; }

/** OK on a slider: takes hold of it, or lets it go. Answers false where the arrows move it without that. */
export function pressSlider(el) {
    if (!isSlider(el) || !TV(el.ownerDocument)) return false;
    if (el.dataset.held !== undefined) { letSliderGo(el); return true; }
    el.dataset.held = '';
    el.addEventListener('blur', () => letSliderGo(el), { once: true });
    return true;
}
