/**
 * Work row W-1119: the small window that stays above every other program.
 *
 * Three ways, the best one the browser has:
 *   'window'  a real small window with the whole call in it (Document Picture-in-Picture);
 *   'video'   the browser's small video window: one picture, no buttons of this app;
 *   'none'    neither. The floating window inside the app stays the only small window.
 * A browser opens such a window only after a press, never by itself.
 *
 * One window at a time. It holds the call or a stream (kind). Components/Shell/TopWindow.vue draws
 * what is in it. Closing it changes nothing in the call: the floating window has it again.
 */
import { shallowReactive } from 'vue';

export const top = shallowReactive({
    kind: null, // null | 'call' | 'stream': what is on top now
    means: null, // 'window' | 'video': how
    body: null, // the page of the small window, for 'window'
    wanted: null, // 'call' | 'stream': asked for with no press (by voice); a button shows
    fault: false, // the browser did not open it
});

let win = null; // the small window
let small = null; // the video in the browser's small video window
let watcher = null;

export function topMeans(w = globalThis.window, d = globalThis.document) {
    if (w?.documentPictureInPicture?.requestWindow) return 'window';
    if (d?.pictureInPictureEnabled || typeof w?.HTMLVideoElement?.prototype?.webkitSetPresentationMode === 'function') return 'video';
    return 'none';
}

function clear() {
    watcher?.disconnect();
    watcher = null;
    win = null;
    small = null;
    Object.assign(top, { kind: null, means: null, body: null });
}

/** The small window gets the styles, the theme, the language and the direction of the app, and keeps them current. */
export function dress(w, d = document) {
    const root = w.document.documentElement;
    const copy = () => {
        for (const { name } of [...root.attributes]) if (!d.documentElement.hasAttribute(name)) root.removeAttribute(name);
        for (const { name, value } of [...d.documentElement.attributes]) root.setAttribute(name, value);
    };
    copy();
    for (const sheet of [...d.styleSheets]) {
        const node = w.document.createElement(sheet.href ? 'link' : 'style');
        if (sheet.href) { node.rel = 'stylesheet'; node.href = sheet.href; if (sheet.media?.mediaText) node.media = sheet.media.mediaText; }
        else { try { node.textContent = [...sheet.cssRules].map((r) => r.cssText).join('\n'); } catch { continue; } }
        w.document.head.appendChild(node);
    }
    w.document.title = d.title;
    w.document.body.className = 'top-win-body';
    if (typeof MutationObserver === 'function') {
        watcher = new MutationObserver(copy);
        watcher.observe(d.documentElement, { attributes: true });
    }
}

/**
 * Puts the call or a stream on top. `video` is the element for the browser's small video window.
 * Returns true when it is on top.
 */
export async function openTop(kind, { width = 400, height = 320, video = null } = {}) {
    top.fault = false;
    const means = topMeans();
    try {
        if (means === 'window') {
            if (!win) {
                const w = await window.documentPictureInPicture.requestWindow({ width, height });
                win = w;
                w.addEventListener('pagehide', () => { if (win === w) clear(); });
                dress(w);
            }
            Object.assign(top, { kind, means, body: win.document.body, wanted: null });
            return true;
        }
        if (means === 'video' && video) {
            if (small && small !== video) closeTop();
            const over = () => {
                if (video.webkitPresentationMode === 'picture-in-picture') return; // the event that opened it
                video.removeEventListener('leavepictureinpicture', over);
                video.removeEventListener('webkitpresentationmodechanged', over);
                if (small === video) clear();
            };
            if (video.requestPictureInPicture) { await video.requestPictureInPicture(); video.addEventListener('leavepictureinpicture', over); }
            else { video.webkitSetPresentationMode('picture-in-picture'); video.addEventListener('webkitpresentationmodechanged', over); }
            small = video;
            Object.assign(top, { kind, means, wanted: null });
            return true;
        }
    } catch { /* the browser refused: no press came first, or the person's settings forbid it */ }
    top.fault = true;
    return false;
}

/** Closes the small window. The call or the stream goes on inside the app. */
export function closeTop() {
    const w = win;
    const v = small;
    clear();
    try { w?.close(); } catch { /* already closed */ }
    try {
        if (v && document.pictureInPictureElement === v) void document.exitPictureInPicture().catch(() => {});
        else if (v?.webkitPresentationMode === 'picture-in-picture') v.webkitSetPresentationMode('inline');
    } catch { /* already closed */ }
}

/** Asked for by voice. A browser wants a press, so a button for it shows when the window does not open by itself. */
export async function wantTop(kind, how = {}) {
    if (top.kind === kind) return;
    if (await openTop(kind, how)) return;
    top.fault = false;
    if (topMeans() !== 'none') top.wanted = kind;
}
