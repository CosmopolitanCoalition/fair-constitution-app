// The pages of the main menu for the fake node: what the server really sends for each page on an empty box.
//
// The data is not in the repository. tests/Feature/Frame/MenuPagesOpenTest.php writes it when MENU_PAGES_OUT
// names a file; GUIDES_PAGES names that file here. Without it the fake node serves the guides only.
import { existsSync, readFileSync } from 'node:fs';

const file = process.env.GUIDES_PAGES || '';
export const MENU_PAGES = file && existsSync(file) ? JSON.parse(readFileSync(file, 'utf8')) : {};

/** The component and the props of one page of the menu, or null. A query ("?owner=me") names its own page. */
export function menuPage(url) {
    return MENU_PAGES[url] ?? MENU_PAGES[url.split('?')[0]] ?? null;
}
