/**
 * The box's own screen. The start program of the screen (scripts/install-kiosk-display.sh) opens the page
 * with ?screen=tv (a TV or a monitor on the box) or ?screen=own (a panel that is built in). The browser keeps it,
 * so every later page knows it too. The browser cannot find it out: a TV remote with an air mouse looks
 * like a computer with a mouse, and the arrows and the on-screen keyboard then stayed off (a real box, 2026-12-30).
 */
export const BOX_SCREEN_KEY = 'cga.boxScreen';
const KINDS = ['tv', 'own'];

/** 'tv', 'own', or null on every other device. */
export function boxScreen(win = globalThis.window) {
    let said = null;
    try { said = new URLSearchParams(win?.location?.search || '').get('screen'); } catch { said = null; }
    try {
        if (KINDS.includes(said)) win.localStorage.setItem(BOX_SCREEN_KEY, said);
        else said = win?.localStorage?.getItem(BOX_SCREEN_KEY);
    } catch { /* storage is closed: only this page knows */ }
    return KINDS.includes(said) ? said : null;
}
