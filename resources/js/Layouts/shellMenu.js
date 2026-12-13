/**
 * The shell menu: one list of entries, drawn in the form that fits the device mode.
 *
 *   phone            a bar along the bottom
 *   tablet, desktop  a rail down the side
 *   tv               a large bar
 *   car              a very large bar
 *
 * The entries do not depend on the mode. They come from the page registry (PLAYER_NAV),
 * less the pages of a kit that is switched off on this node. A screen paired with the car
 * layout is the one exception: the node limits that session to a short set of pages, so the
 * entries are that set. This is a rule of the session, not of the mode.
 *
 * This file holds plain functions only, so a test can run them with no browser.
 */
import { DEVICE_MODES } from '../lib/deviceMode.js';
import { kitAllows } from '../lib/nodeKits.js';
import { PLAYER_NAV } from '../registry/surfaces.js';

/** The form of the menu in each device mode. */
export const MENU_FORMS = {
    phone: 'bottom-bar',
    tablet: 'side-rail',
    desktop: 'side-rail',
    tv: 'large-bar',
    car: 'very-large-bar',
};

/** The form for one mode. An unknown mode gets the desktop form. */
export function menuForm(mode) {
    return MENU_FORMS[mode] ?? MENU_FORMS.desktop;
}

/** True for the three forms that lie along the bottom edge. */
export function isBarForm(form) {
    return form !== 'side-rail';
}

/* The signs of the car pages. The car set is short and fixed (DeviceDisplay::CAR_PAGES). */
const CAR_GLYPH = { assistant: '✦', calls: '☎', messages: '✉', media: '▶' };

/**
 * The entries of the shell menu. The mode is not an input: every mode shows the same list.
 * @param {{offPaths?: string[], carPages?: {id: string, href: string}[]|null}} session
 */
export function menuEntries({ offPaths = [], carPages = null } = {}) {
    if (Array.isArray(carPages) && carPages.length) {
        return carPages.map((p) => ({
            id: p.id,
            href: p.href,
            labelKey: 'c_personal.dvs_car_' + p.id,
            label: p.id,
            glyph: CAR_GLYPH[p.id] || '•',
            icon: null,
        }));
    }
    return PLAYER_NAV.filter((item) => kitAllows(item.href, offPaths)).map((item) => ({
        id: item.id,
        href: item.href,
        labelKey: item.labelKey ?? 'c_navigation.' + item.id,
        label: item.label,
        glyph: null,
        icon: item.icon,
    }));
}

/**
 * The id of the entry that is the current page, or null. The same rule in every mode.
 * `navId` is the id the shell worked out from the registry. `path` is the address of the
 * page; it is used when the id names no entry (the car set).
 */
export function currentEntryId(entries, { navId = null, path = '' } = {}) {
    if (navId && entries.some((e) => e.id === navId)) return navId;
    const here = String(path || '').split('?')[0];
    let best = null;
    let bestLen = -1;
    for (const e of entries) {
        const href = String(e.href || '').split('?')[0];
        if (!href) continue;
        const match = href === '/' ? here === '/' : here === href || here.startsWith(href + '/');
        if (match && href.length > bestLen) {
            best = e.id;
            bestLen = href.length;
        }
    }
    return best;
}

/** The choices of the control that sets the mode by hand. `auto` lets the device decide. */
export const MODE_CHOICES = ['auto', ...DEVICE_MODES];

/** The value the control shows for a kept choice. */
export function choiceValue(chosen) {
    return DEVICE_MODES.includes(chosen) ? chosen : 'auto';
}

/** The value to keep for a choice of the control. `auto` keeps nothing. */
export function choiceToMode(value) {
    return DEVICE_MODES.includes(value) ? value : null;
}
