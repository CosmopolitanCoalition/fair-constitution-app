/* ============================================================================
   CGA — composables/useThisItem.js
   "This" (W-0598): a detail page states the one item it has in front.

     import { useThisItem } from '@/composables/useThisItem';
     useThisItem(() => ({ kind: 'bill', id: props.bill.id, title: props.bill.title }));

   The kinds are: election, race, bill, petition, case, organization, place.
   The assistant drawer sends the kind and the id with a turn, so "what is this?"
   and an act on "this" mean that item. The same item goes to the Continue record,
   so another screen of the person can open it.

   A page never passes a ballot, a ranking, a password or a key. The rules are in
   lib/thisItem.js. The item is cleared when the page closes.
   ============================================================================ */
import { onBeforeUnmount, toValue, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { useContinue } from '@/composables/useContinue';
import { clearItem, putItem } from '@/lib/thisItem';

/**
 * @param {object|Function|import('vue').Ref} source  the item, a ref of it, or a function that returns it. Null means no item.
 */
export function useThisItem(source) {
    const { setItem } = useContinue();
    const home = typeof window === 'undefined' ? '' : window.location.pathname;
    let stated = null;

    const apply = (value) => {
        stated = putItem(value);
        setItem(stated);
    };
    watch(() => toValue(source), apply, { immediate: true, deep: true });

    // The Continue record clears its item when a page opens. That can run after this page stated
    // its item, so the item is stated again once the page is open. A page that is closing does not.
    const off = router.on('navigate', () => {
        if (stated && typeof window !== 'undefined' && window.location.pathname === home) {
            putItem(stated);
            setItem(stated);
        }
    });

    onBeforeUnmount(() => {
        off();
        clearItem(stated);
        stated = null;
    });
}

export default useThisItem;
