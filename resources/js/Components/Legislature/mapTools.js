/**
 * Map tools by device mode.
 *
 * A map page asks this one helper which tools it may show. The editors (draw, split, merge,
 * activate, composite, mass actions, drag handles) need a mouse and a keyboard, so they show
 * in the desktop mode only. Every other mode gets the same map to read, with a list of the
 * districts or places next to it.
 *
 * This decides what a page SHOWS. It is not a permission: the server checks every write
 * itself and refuses one from any device as before.
 *
 * Pure: the same mode gives the same answer. The mode comes from lib/deviceMode.js.
 */

/** The modes that get the editors. */
export const EDITOR_MODES = ['desktop'];

/**
 * The modes that get the list way to change a map (work row W-0931): move a child place from one
 * district to another with buttons and keys. It needs no pointer, so a tablet and a television get
 * it beside the read-only list, and the desktop gets it in the editor panel.
 */
export const LIST_EDITOR_MODES = ['desktop', 'tablet', 'tv'];

/** Where the read-only list sits for each mode that has one. */
const LIST_PLACE = { phone: 'below', tablet: 'beside', tv: 'beside', car: 'below' };

/**
 * @param {string} mode one of the five device modes; anything else is read as a mode with no editors
 * @returns {{editors:boolean, listEditor:boolean, readOnlyList:boolean, listPlace:('beside'|'below'|null), arrowKeyList:boolean, touchMap:boolean}}
 */
export function mapToolsFor(mode) {
    const editors = EDITOR_MODES.includes(mode);
    return {
        // Draw, split, merge, activate, composite, mass actions and drag handles.
        editors,
        // The list way to move a child place between districts, with buttons and keys.
        listEditor: LIST_EDITOR_MODES.includes(mode),
        // The plain list of districts or places that a person taps to move the map.
        readOnlyList: !editors,
        // Beside the map on a wide screen, below it on a narrow one.
        listPlace: editors ? null : (LIST_PLACE[mode] || 'below'),
        // On a television the list takes the arrow keys of the remote.
        arrowKeyList: mode === 'tv',
        // Pan and zoom by finger stay on for every mode; a television has no finger.
        touchMap: mode !== 'tv',
    };
}

/** True when the page may show its editors. */
export function showsMapEditors(mode) {
    return mapToolsFor(mode).editors;
}

/**
 * The next row for an arrow key in a list of `count` rows. The move stops at both ends,
 * so a held key never jumps from the last row to the first.
 * @param {number} index the row that has the focus now (-1 when none has)
 * @param {string} key the key name from the keyboard event
 * @param {number} count how many rows the list has
 * @returns {number} the row to focus, or the same index when the key is not a list key
 */
export function nextListIndex(index, key, count) {
    if (count <= 0) return -1;
    const at = Math.min(Math.max(index, -1), count - 1);
    if (key === 'ArrowDown') return Math.min(at + 1, count - 1);
    if (key === 'ArrowUp') return Math.max(at - 1, 0);
    if (key === 'Home') return 0;
    if (key === 'End') return count - 1;
    return index;
}
