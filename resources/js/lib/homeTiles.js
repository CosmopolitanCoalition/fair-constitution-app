/* ============================================================================
   CGA — lib/homeTiles.js
   Which tiles the one home page shows on each kind of screen (W-0593).

   The tiles themselves come from the page registry (WORKSPACE_TILES). This file
   names pages by id only and holds no address. A phone, a tablet and a desktop
   show every tile. A television and a car show a short list, in the order given
   here, because a person there picks with a remote or with one glance.
   ============================================================================ */
import { kitAllows } from './nodeKits.js';

/** The short lists. A mode with no list shows every tile. */
export const HOME_SHORT_LISTS = {
    tv: ['workspace-media', 'workspace-calendar', 'workspace-tasks', 'workspace-devices', 'workspace-jarvis', 'workspace-voice'],
    car: ['workspace-phone', 'workspace-texts', 'workspace-media', 'workspace-voice'],
};

/**
 * The tiles for one mode. A tile whose page belongs to a kit that is off is left out.
 * @param {string} mode       phone, tablet, desktop, tv or car
 * @param {Array<{id: string, href: string}>} tiles   the registry tiles
 * @param {string[]} [offPaths]  the paths of the kits that are off on this node
 */
export function homeTilesFor(mode, tiles, offPaths) {
    const open = tiles.filter((tile) => kitAllows(tile.href, offPaths));
    const short = HOME_SHORT_LISTS[mode];
    if (!short) return open;
    return short.map((id) => open.find((tile) => tile.id === id)).filter(Boolean);
}

/** True when the tiles are drawn large: across the room, or at a glance. */
export function homeLargeTiles(mode) {
    return mode === 'tv' || mode === 'car';
}

/** The community block is not for a driver. Every other screen may show it. */
export function homeShowsCommunity(mode) {
    return mode !== 'car';
}
