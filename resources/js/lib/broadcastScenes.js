/**
 * Scenes for a room broadcast: the layout math and the rules for one scene. This module has no
 * browser or framework parts, so it runs in a plain test. lib/roomBroadcast.js draws with it and
 * Components/Civic/Room/BroadcastScenes.vue edits the scenes. The server keeps the same limits in
 * App\Services\Broadcast\BroadcastScenes.
 */

export const LAYOUTS = ['speaker', 'grid', 'screen'];
export const CORNERS = ['top_left', 'top_right', 'bottom_left', 'bottom_right'];
export const SIZES = ['small', 'medium', 'large'];
export const MAX_SCENES = 8;
export const LIMITS = { name: 40, title: 80, lower_name: 60, lower_note: 80 };

/** The share of the picture's width that the overlay picture takes, by size. */
const PICTURE_SHARE = { small: 0.12, medium: 0.2, large: 0.3 };

const text = (v, max) => String(v ?? '').replace(/\s+/g, ' ').trim().slice(0, max);

/** One scene with every field present and inside its limit. Unknown fields are dropped. */
export function normalizeScene(raw, fallbackId = 'scene-1') {
    const s = raw && typeof raw === 'object' ? raw : {};
    const id = /^[a-z0-9-]{1,40}$/.test(String(s.id ?? '')) ? String(s.id) : fallbackId;
    return {
        id,
        name: text(s.name, LIMITS.name) || id,
        layout: LAYOUTS.includes(s.layout) ? s.layout : 'grid',
        title: text(s.title, LIMITS.title),
        lower_name: text(s.lower_name, LIMITS.lower_name),
        lower_note: text(s.lower_note, LIMITS.lower_note),
        picture: s.picture === true,
        picture_corner: CORNERS.includes(s.picture_corner) ? s.picture_corner : 'top_right',
        picture_size: SIZES.includes(s.picture_size) ? s.picture_size : 'small',
    };
}

/** A clean list of scenes: at most MAX_SCENES, each normalized, no two with the same id. */
export function normalizeScenes(list) {
    const seen = new Set();
    const out = [];
    for (const raw of Array.isArray(list) ? list : []) {
        if (out.length >= MAX_SCENES) break;
        const s = normalizeScene(raw, newSceneId([...seen]));
        if (seen.has(s.id)) s.id = newSceneId([...seen]);
        seen.add(s.id);
        out.push(s);
    }
    return out;
}

/** The first free id of the form scene-N. */
export function newSceneId(taken) {
    const used = new Set(taken);
    for (let i = 1; ; i++) if (!used.has(`scene-${i}`)) return `scene-${i}`;
}

/** The three scenes a person starts with. The caller gives the names in the person's language. */
export function defaultScenes(names = {}) {
    return [
        normalizeScene({ id: 'scene-1', name: names.speaker ?? 'Speaker', layout: 'speaker' }),
        normalizeScene({ id: 'scene-2', name: names.grid ?? 'Everyone', layout: 'grid' }),
        normalizeScene({ id: 'scene-3', name: names.screen ?? 'Screen share', layout: 'screen' }),
    ];
}

/**
 * How the people are arranged for a layout. 'inset' is the shared screen over the whole picture
 * with one person in a corner. It needs a shared screen; without one the scene shows the speaker large.
 */
export function arrangement(layout, hasScreen) {
    if (layout === 'screen') return hasScreen ? 'inset' : 'speaker';
    return layout === 'speaker' ? 'speaker' : 'grid';
}

/**
 * The boxes for the 'inset' arrangement in a W by H area: [whole area, corner box]. The corner box
 * is 16:9 in a wide picture and 3:4 in a tall one, at the bottom right.
 */
export function insetBoxes(W, H) {
    const wide = W >= H;
    const m = Math.round(Math.min(W, H) * 0.03);
    const w = Math.round(W * (wide ? 0.22 : 0.34));
    const h = Math.round(wide ? w * 9 / 16 : w * 4 / 3);
    return [{ x: 0, y: 0, w: W, h: H }, { x: W - w - m, y: H - h - m, w, h }];
}

/**
 * The title strip and the name strip of a scene in a W by H picture. Each is null when the scene
 * has no text for it. The title strip is a band across the top. The name strip sits at the lower
 * left and is taller when the scene has a second line.
 */
export function stripBoxes(scene, W, H) {
    const u = Math.min(W, H);
    let title = null;
    let lower = null;
    if (scene?.title) {
        const h = Math.round(u * 0.075);
        title = { x: 0, y: 0, w: W, h, font: Math.round(h * 0.5) };
    }
    if (scene?.lower_name) {
        const note = Boolean(scene.lower_note);
        const h = Math.round(u * (note ? 0.13 : 0.085));
        lower = { x: Math.round(W * 0.03), y: H - h - Math.round(H * 0.06), w: Math.round(W * 0.58), h, nameFont: Math.round(u * 0.045), noteFont: Math.round(u * 0.03), note };
    }
    return { title, lower };
}

/**
 * Where the overlay picture goes. iw and ih are the picture's own size; its shape is kept. The
 * picture stays clear of the title strip, the name strip and the corner box of the 'inset'
 * arrangement. Returns null when the scene shows no picture or the picture has no size.
 */
export function pictureBox(scene, W, H, iw, ih, inset = false) {
    if (!scene?.picture || !(iw > 0) || !(ih > 0)) return null;
    const m = Math.round(Math.min(W, H) * 0.03);
    let w = W * (PICTURE_SHARE[scene.picture_size] ?? PICTURE_SHARE.small) * (W >= H ? 1 : 1.6);
    let h = w * ih / iw;
    const maxH = H * 0.3;
    if (h > maxH) { w *= maxH / h; h = maxH; }
    w = Math.round(w);
    h = Math.round(h);
    const { title, lower } = stripBoxes(scene, W, H);
    const corner = CORNERS.includes(scene.picture_corner) ? scene.picture_corner : 'top_right';
    const x = corner.endsWith('left') ? m : W - w - m;
    let y;
    if (corner.startsWith('top')) {
        y = (title ? title.h : 0) + m;
    } else {
        y = H - h - m;
        if (corner === 'bottom_left' && lower) y = lower.y - h - m;
        if (corner === 'bottom_right' && inset) y = insetBoxes(W, H - (title ? title.h : 0))[1].y + (title ? title.h : 0) - h - m;
    }
    return { x, y: Math.max(0, y), w, h };
}

/**
 * The text cut to fit a width, with three dots when it was cut. measure(text) gives the drawn
 * width; on a canvas that is (s) => ctx.measureText(s).width.
 */
export function fitText(value, maxWidth, measure) {
    const s = String(value ?? '');
    if (measure(s) <= maxWidth) return s;
    let lo = 0;
    let hi = s.length;
    while (lo < hi) {
        const mid = Math.ceil((lo + hi) / 2);
        if (measure(s.slice(0, mid).trimEnd() + '…') <= maxWidth) lo = mid; else hi = mid - 1;
    }
    return lo > 0 ? s.slice(0, lo).trimEnd() + '…' : '';
}
