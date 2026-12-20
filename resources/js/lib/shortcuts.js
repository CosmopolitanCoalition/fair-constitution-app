/* ============================================================================
   CGA — lib/shortcuts.js
   The keyboard shortcuts of the frame (work row W-0929).

     a      open the assistant
     /      put the focus in the search field
     1..5   go to a space: Me, Household, Organizations, Community, This box
     ?      show this list (the help card)

   A shortcut is one key with no Ctrl, Alt or system key. It is off while the
   focus is in a text field, a list box or any part a person types in, and
   while a card or a window that keeps its own keys is open. A person can
   switch all shortcuts off on the help card; the choice is kept in this browser.

   This file holds data and plain functions only, so a test runs it with no browser.
   ============================================================================ */
import { SPACE_IDS } from './spaces.js';

/** Every shortcut of the frame, in the order the help card lists them. */
export const SHORTCUTS = [
    { id: 'assistant', key: 'a', labelKey: 'c_frame.sc_assistant' },
    { id: 'search', key: '/', labelKey: 'c_frame.sc_search' },
    ...SPACE_IDS.map((space, i) => ({ id: 'space-' + space, key: String(i + 1), space, labelKey: 'c_frame.sc_space_' + space })),
    { id: 'help', key: '?', labelKey: 'c_frame.sc_help' },
];

/** The browser storage key of the on/off choice. The value 'off' switches the shortcuts off. */
export const SHORTCUTS_KEY = 'cga.shortcuts';

/** The message that opens the help card (the person menu sends it too). */
export const SHORTCUTS_EVENT = 'cga:shortcuts-help';

const TYPING = 'input, textarea, select, [contenteditable=""], [contenteditable="true"], [role="textbox"], [role="searchbox"], [role="combobox"], [role="spinbutton"], [role="slider"]';
/* Parts that keep their own keys: the question card of the assistant, an open window, the on-screen keyboard, a map. */
const OWN_KEYS = '[data-jarvis-card], dialog[open], [aria-modal="true"], .osk, .leaflet-container, [data-shortcuts="off"]';

/** True when the element is one a person types in, or sits inside one. */
export function inTextField(el) {
    if (!el) return false;
    if (el.isContentEditable) return true;
    return !!(el.matches?.(TYPING) || el.closest?.(TYPING));
}

/** True when the shortcuts are on in this browser. */
export function shortcutsOn(store = globalThis.localStorage) {
    try { return store?.getItem(SHORTCUTS_KEY) !== 'off'; } catch { return true; }
}

/** Keeps the on/off choice. */
export function setShortcuts(on, store = globalThis.localStorage) {
    try { if (on) store?.removeItem(SHORTCUTS_KEY); else store?.setItem(SHORTCUTS_KEY, 'off'); } catch { /* storage blocked: the choice lasts for this page */ }
    return !!on;
}

/**
 * The shortcut one key press means, or null.
 * Null inside a text field, with Ctrl, Alt or the system key held, for a held key that repeats,
 * for a key a page already handled, and while a part that keeps its own keys is open or in focus.
 */
export function shortcutFor(e, { doc = globalThis.document, on = true } = {}) {
    if (!on || !e || e.defaultPrevented || e.ctrlKey || e.altKey || e.metaKey || e.repeat || e.isComposing) return null;
    const target = e.target && e.target !== doc ? e.target : doc?.activeElement;
    if (inTextField(target) || inTextField(doc?.activeElement)) return null;
    if (target?.closest?.(OWN_KEYS) || doc?.querySelector?.('[data-jarvis-card], dialog[open], [aria-modal="true"], .osk')) return null;
    const key = typeof e.key === 'string' && e.key.length === 1 ? e.key.toLowerCase() : null;
    if (!key) return null;
    return SHORTCUTS.find(s => s.key === key) ?? null;
}

/**
 * Runs one shortcut. `how` gives the four acts of the frame. Returns true when the act ran.
 * @param {{ assistant: Function, search: Function, space: (id: string) => void, help: Function }} how
 */
export function runShortcut(shortcut, how) {
    if (!shortcut) return false;
    if (shortcut.space) { how.space(shortcut.space); return true; }
    const act = how[shortcut.id];
    if (typeof act !== 'function') return false;
    act();
    return true;
}
