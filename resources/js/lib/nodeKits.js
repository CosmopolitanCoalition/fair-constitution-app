/* Node kits in the menu (W-0533). The node sends every page the paths of the kits that are
   switched off. A link to one of those paths is left out of the menu. The node itself refuses
   the page too, so this only keeps dead links off the screen. */

/** True when the link may be shown: its path is not under a path of a kit that is off. */
export function kitAllows(href, offPaths) {
    if (!href || !Array.isArray(offPaths) || offPaths.length === 0) return true;
    const path = String(href).split(/[?#]/)[0].replace(/\/+$/, '') || '/';
    return !offPaths.some(p => path === p || path.startsWith(p + '/'));
}

/** The items of a menu list that may be shown. */
export function kitFilter(items, offPaths) {
    return items.filter(i => kitAllows(i.href, offPaths));
}
