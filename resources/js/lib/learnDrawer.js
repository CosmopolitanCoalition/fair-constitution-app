/* Setup flow S8.6 (W-0788): a link that opens the Learn drawer of the command bar.
 *
 * The drawer is the 'Learn' flyout of Components/ShellV2/CmdBar.vue. CmdBar listens for the
 * document event LEARN_OPEN_EVENT and opens the flyout. A page links to the drawer with the
 * component Components/ShellV2/LearnLink.vue, which calls openLearnDrawer(). On a page with no
 * command bar the link goes to the Learn page (LEARN_FALLBACK_HREF). */

export const LEARN_OPEN_EVENT = 'cga:learn-open';

export const LEARN_FALLBACK_HREF = '/learn';

/**
 * Asks the command bar to open the Learn drawer. True when a command bar opened it; false when
 * the page has none (the caller then follows the link to the Learn page).
 */
export function openLearnDrawer(doc = typeof document === 'undefined' ? null : document) {
    if (!doc || typeof doc.dispatchEvent !== 'function' || typeof CustomEvent === 'undefined') return false;
    const detail = { opened: false };
    doc.dispatchEvent(new CustomEvent(LEARN_OPEN_EVENT, { detail }));
    return detail.opened === true;
}
