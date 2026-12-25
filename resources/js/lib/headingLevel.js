/* The level of the title of an empty state (Components/Frame/EmptyState.vue).
   It follows the last heading that stands before it in the page: after the h1 of the page (or with no heading before it) the
   title is an h2, in every other place an h3. The titles of other empty states do not count, so two empty states below one h1
   have the same level. */
export function emptyTitleLevel(el) {
    const page = el?.closest?.('main') ?? el?.ownerDocument?.body;
    if (!page?.querySelectorAll) return 3;
    let before = null;
    for (const h of page.querySelectorAll('h1, h2, h3, h4, h5, h6')) {
        if (el.contains(h) || h.closest('.frame-empty')) continue;
        if (!(h.compareDocumentPosition(el) & 4)) break; // 4: the empty state follows the heading
        if (h.checkVisibility && !h.checkVisibility()) continue; // a heading no one can read gives no level
        before = h;
    }
    return before && before.tagName !== 'H1' ? 3 : 2;
}
