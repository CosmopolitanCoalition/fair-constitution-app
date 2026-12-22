/* ============================================================================
   CGA - lib/pageParts.js

   THE PARTS OF A MERGED PAGE (work row W-0579, operator ruling 2026-12-20: pages that do
   the same job are one page). One list for each merged page. A part has an address of
   its own on the one page, so a link, a spoken page name and the back button open it.

     /workspace            the start page: my day, my community (was /civic) and this
                           screen (was /display/home)
     /settings/sharing     sharing: what one person shares, and the links of this box to
                           other boxes (was /node/sharing)

   The addresses come from the page registry. The old addresses send a person to the part.
   ============================================================================ */
import { pageHref } from '../registry/surfaces.js';

export const HOME_PARTS = [
    { id: 'me', href: pageHref('workspace-home'), labelKey: 'c_personal.part_home_me', icon: 'user' },
    { id: 'community', href: pageHref('home'), labelKey: 'c_personal.part_home_community', icon: 'landmark' },
    { id: 'display', href: pageHref('display-home'), labelKey: 'c_personal.part_home_display', icon: 'home' },
];

export const SHARING_PARTS = [
    { id: 'data', href: pageHref('settings-sharing'), labelKey: 'c_personal.part_sharing_data', icon: 'users' },
    { id: 'links', href: pageHref('node-sharing'), labelKey: 'c_personal.part_sharing_links', icon: 'globe' },
];
