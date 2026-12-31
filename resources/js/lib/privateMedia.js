/* Private media of the signed-in person: is there any, does it show on this screen now, and what opens it.
   The server decides (app/Support/LockedArea.php). The mark at the top of a page tells the pages below it through an event. */
import { reactive } from 'vue';
import { lockedCall, lockedState } from './lockedArea';

export const PRIVATE_EVENT = 'cga:private-media';
export const privateMedia = reactive({ exists: false, open: false, need: null, id: null });

const keep = state => { Object.assign(privateMedia, state?.media || {}); return privateMedia; };
export const readPrivate = async () => keep(await lockedState());
export const openPrivate = async (pin = '') => keep(await lockedCall('/media/open', 'POST', pin ? { pin } : {}));
export const closePrivate = async () => keep(await lockedCall('/close'));
/** Hide one file or folder, or put it back into the general library. */
export const hideItem = async (path, hide) => keep(await lockedCall('/media/hide', 'POST', { path, hide }));
