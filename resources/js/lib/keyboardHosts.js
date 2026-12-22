/* Which on-screen keyboards are on the page (W-0582). The frame mounts one for a paired display and
   one for a television that is not paired. A guest page mounts its own. A page with no frame (the
   sign-in page, the first-start pages, an error page) mounts none, so the app keeps one more at its
   root: it shows only while no page keyboard is mounted, so two keyboards never open for one field. */
import { readonly, ref } from 'vue';

const count = ref(0);

/** The number of page keyboards that are mounted now. */
export const pageKeyboards = readonly(count);

/** A page keyboard was mounted. Returns the function that says it is gone. */
export function keyboardMounted() {
    count.value += 1;
    let gone = false;
    return () => {
        if (gone) return;
        gone = true;
        count.value = Math.max(0, count.value - 1);
    };
}
