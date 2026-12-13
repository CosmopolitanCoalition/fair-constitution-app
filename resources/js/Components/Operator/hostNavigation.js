/* The host pages and their groups. The list and every address come from the
   page registry (registry/surfaces.js, HOST_MENU). This file holds no address. */
import { HOST_NAV } from '../../registry/surfaces.js';

export const HOST_PAGES = Object.fromEntries(HOST_NAV.map(({ key, href, group, label }) => [key, { href, group, label }]));

/* The top row of the host menu. Each section opens one page of its group. */
export const HOST_SECTIONS = [
    { key: 'overview', page: 'overview', label: 'Overview' },
    { key: 'roles', page: 'roles', label: 'Capabilities' },
    { key: 'network', page: 'mesh', label: 'Network' },
    { key: 'settings', page: 'operations', label: 'Host settings' },
];

export function hostSubpages(current) {
    const group = HOST_PAGES[current]?.group;
    const pages = Object.entries(HOST_PAGES).filter(([, page]) => page.group === group);
    return pages.length > 1 ? pages.map(([key, page]) => ({ key, ...page })) : [];
}
