// The theme of the page: light, dark, or follow the device (W-0583).
//
// The server writes the person's choice on the root element before the first paint:
// data-theme="light" or data-theme="dark" for a chosen theme, no data-theme for
// "follow the device". This module keeps that attribute right while the person moves
// between pages or changes the choice, with no reload.
// The style sheets read the attribute (resources/css/cga/tokens.css and theme-light.css).
// A page never reads the theme to pick a colour: colours come from the tokens.

export const THEME_CHOICES = ['light', 'dark', 'device'];

// The colour of the browser bar around the page, one per theme, as fixed values because a
// meta tag cannot read a token. Light is the light page ground (--gov-bg). Dark is the value
// the app always used. resources/views/app.blade.php writes the same two values.
export const THEME_BAR_COLOURS = { dark: '#101827', light: '#f7f3f7' };

/** A value from the server or the page, made into one of the three choices. A guest has null. */
export function normalTheme(value) {
    return THEME_CHOICES.includes(value) ? value : 'device';
}

/** The value of data-theme for a choice: 'light', 'dark', or null for follow the device. */
export function rootThemeValue(choice) {
    const theme = normalTheme(choice);
    return theme === 'device' ? null : theme;
}

/**
 * Writes the choice on the root element and on the browser-bar colour tags.
 * Returns the choice that is now on the page.
 */
export function applyTheme(choice, doc = globalThis.document) {
    const theme = normalTheme(choice);
    if (!doc?.documentElement) return theme;
    const value = rootThemeValue(theme);
    if (value) doc.documentElement.setAttribute('data-theme', value);
    else doc.documentElement.removeAttribute('data-theme');

    // Two tags: one the browser uses when the device asks for dark, one for light.
    // A chosen theme writes the same colour in both. Follow the device gives each its own.
    for (const tag of doc.querySelectorAll?.('meta[name="theme-color"][data-theme-bar]') ?? []) {
        tag.setAttribute('content', THEME_BAR_COLOURS[value ?? tag.getAttribute('data-theme-bar')] ?? THEME_BAR_COLOURS.dark);
    }
    return theme;
}

/** The choice that is on the page now, read from the root element. */
export function pageTheme(doc = globalThis.document) {
    return normalTheme(doc?.documentElement?.getAttribute('data-theme'));
}
