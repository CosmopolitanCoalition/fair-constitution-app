/* ============================================================================
   CGA — composables/useChangeFeed.js
   Keeps a page in step with the person's other screens (W-0590).

       useChangeFeed(['task'], changes => reloadQuietly(changes.ids));

   onChange receives { ids, removed, byKind, all }. "all" is true when the page
   must load its whole list. The feed reads only while the page is visible and
   stops when the page is closed. It carries ids and kinds only.
   ============================================================================ */

import { onBeforeUnmount, onMounted } from 'vue';
import { createChangeFeed, readChanges } from '@/lib/changeFeed.js';

export function useChangeFeed(kinds, onChange) {
    const feed = createChangeFeed({
        kinds,
        onChange,
        read: readChanges,
        visible: () => typeof document === 'undefined' || document.visibilityState !== 'hidden',
    });
    const seen = () => feed.visibilityChanged();
    onMounted(() => {
        document.addEventListener('visibilitychange', seen);
        feed.start();
    });
    onBeforeUnmount(() => {
        document.removeEventListener('visibilitychange', seen);
        feed.stop();
    });
    return feed;
}
