/**
 * W-0548 - The answer to a press is seen. A page puts its result and its error at the top. On a phone the
 * button is often far below, so the person pressed and saw nothing. When an answer appears and is not on the
 * screen, the page moves to it. An answer that is on the screen moves nothing.
 *
 *   const answers = useAnswerInView([error, notice]);   <div ref="answers"> ... </div>
 */
import { nextTick, ref, watch } from 'vue';

/** True when the box of an element is inside the part of the screen between `top` and `bottom`. */
export const inView = (box, top, bottom) => box.top >= top && box.bottom <= bottom;

export function useAnswerInView(sources) {
    const el = ref(null);
    watch(sources, async values => {
        if (!values.some(Boolean)) return;
        await nextTick();
        if (!el.value) return;
        const root = getComputedStyle(document.documentElement);
        const head = parseFloat(root.scrollPaddingTop) || document.querySelector('.app-header')?.offsetHeight || 0;
        if (inView(el.value.getBoundingClientRect(), head, window.innerHeight)) return;
        el.value.scrollIntoView({ block: 'center', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth' });
    });
    return el;
}
