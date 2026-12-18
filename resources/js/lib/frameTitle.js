/**
 * The page title in the frame header (polish lane two). The header shows the page's own title,
 * the one its h1 shows. A page head (StepFrame, CivicPage, MePage, NodeFrame, SettingsShell,
 * SpaceHead, PageScaffold) claims the title it draws; the frame (AppShellV2) falls back to the
 * page registry only when no head claims one. The registry row of a parent address
 * (/setup for /setup/walk/S7.1) never names a child page again.
 *
 * The getter returns the head's own title, never the frame's fallback, so the two never loop.
 */
import { inject, onBeforeUnmount, watchEffect } from 'vue';

export const OWN_TITLE_KEY = 'cga:own-title';

export function claimFrameTitle(getter) {
    const slot = inject(OWN_TITLE_KEY, null);
    if (!slot) return;
    const owner = {};
    watchEffect(() => {
        const title = getter() || '';
        if (title) slot.value = { title, owner };
        else if (slot.value?.owner === owner) slot.value = null;
    });
    // A page that leaves clears its claim only if no newer page has claimed the header since.
    onBeforeUnmount(() => { if (slot.value?.owner === owner) slot.value = null; });
}
