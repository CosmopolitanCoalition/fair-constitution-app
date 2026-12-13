/* The tabs on the node pages. The list and every address come from the page
   registry (registry/surfaces.js, NODE_MENU). This file holds no address. */
import { NODE_NAV } from '../../registry/surfaces.js';

export const NODE_PAGES = NODE_NAV.map(({ key, page, href, label }) => ({ key, page, href, label }));
