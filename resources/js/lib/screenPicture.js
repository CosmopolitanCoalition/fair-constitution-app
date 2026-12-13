/* A picture of the screen for the assistant (W-0566).

   The picture is taken only after the person presses a button, each time. There are two ways:
   the browser's own share picker (the person picks the tab, window or screen), or a drawing of
   the main part of this page made inside the page. Nothing here runs on its own, and nothing is
   stored in the browser. The picture is scaled to a bounded size before it is sent. */

/* The limits the browser holds itself to. The node has its own, larger limits. */
export const PICTURE = {
    maxEdge: 1600, // the longest side, in pixels
    minEdge: 480, // below this the picture is not readable, so the search stops
    maxBytes: 900 * 1024, // the largest picture that is sent
    type: 'image/jpeg',
    qualities: [0.82, 0.68, 0.5], // tried in this order at each size
    shrink: 0.75, // each step makes the longest side this much shorter
};

/* What a person says or types when they want the assistant to look. */
const ASKS = [
    /\blook at (my|the|this) (screen|page|display|window)\b/,
    /\b(see|read|describe|check) (my|the|this) (screen|display)\b/,
    /\bwhat(?: is|s) on (my|the|this) (screen|page|display)\b/,
    /\bwhat (do|can) you see\b/,
    /\b(take|grab) a (screenshot|picture of (my|the|this) (screen|page))\b/,
];

/* True when the words ask the assistant to look at the screen. */
export function wantsPicture(text) {
    const norm = String(text || '').toLowerCase().replace(/[^\p{L}\p{N}\s]/gu, '').replace(/\s+/g, ' ').trim();
    return norm !== '' && ASKS.some(re => re.test(norm));
}

/* The size a picture is drawn at: the same shape, the longest side at most maxEdge, never larger than it was. */
export function fitSize(width, height, maxEdge = PICTURE.maxEdge) {
    const w = Math.max(1, Math.floor(Number(width) || 0));
    const h = Math.max(1, Math.floor(Number(height) || 0));
    const scale = Math.min(1, maxEdge / Math.max(w, h));
    return { width: Math.max(1, Math.round(w * scale)), height: Math.max(1, Math.round(h * scale)) };
}

/* How many bytes the base64 part of a data URL holds. */
export function dataUrlBytes(dataUrl) {
    const s = String(dataUrl || '');
    const b64 = s.slice(s.indexOf(',') + 1);
    if (!b64) return 0;
    const pad = b64.endsWith('==') ? 2 : b64.endsWith('=') ? 1 : 0;
    return Math.max(0, Math.floor(b64.length * 3 / 4) - pad);
}

/* Find a picture that fits the byte limit. render(width, height, quality) returns a data URL.
   The largest size is tried first with each quality, then the size steps down. Returns null when
   even the smallest size is over the limit. */
export function encodeWithin(render, width, height, limits = PICTURE) {
    let edge = Math.min(limits.maxEdge, Math.max(Math.floor(width) || 1, Math.floor(height) || 1));
    for (;;) {
        const size = fitSize(width, height, edge);
        for (const quality of limits.qualities) {
            const data = render(size.width, size.height, quality);
            if (typeof data === 'string' && data.startsWith('data:' + limits.type) && dataUrlBytes(data) <= limits.maxBytes) {
                return { data, type: limits.type, width: size.width, height: size.height, quality };
            }
        }
        const next = Math.floor(edge * limits.shrink);
        if (next < limits.minEdge || next >= edge) return null;
        edge = next;
    }
}

/* Can this browser show its share picker? A phone browser usually cannot. */
export function displayCaptureSupported() {
    return typeof navigator !== 'undefined' && typeof navigator.mediaDevices?.getDisplayMedia === 'function';
}

/* Draw a source (a video frame or an image) onto a canvas and find a picture within the limits. */
function scaled(source, width, height) {
    const canvas = document.createElement('canvas');
    return encodeWithin((w, h, q) => {
        canvas.width = w;
        canvas.height = h;
        const ctx = canvas.getContext('2d');
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, w, h);
        ctx.drawImage(source, 0, 0, w, h);
        return canvas.toDataURL(PICTURE.type, q);
    }, width, height);
}

/* One frame from the browser's share picker. Call this from a button press only: the browser
   asks the person what to share, every time. The sharing stops as soon as the frame is taken.
   Returns { ok: true, picture } or { ok: false, reason: 'unsupported' | 'refused' | 'failed' }. */
export async function captureDisplay() {
    if (!displayCaptureSupported()) return { ok: false, reason: 'unsupported' };
    let stream = null;
    try {
        stream = await navigator.mediaDevices.getDisplayMedia({ video: true, audio: false });
    } catch (e) {
        return { ok: false, reason: e?.name === 'NotAllowedError' || e?.name === 'AbortError' ? 'refused' : 'failed' };
    }
    try {
        const video = document.createElement('video');
        video.muted = true;
        video.playsInline = true;
        video.srcObject = stream;
        await new Promise((resolve, reject) => {
            video.onloadeddata = resolve;
            video.onerror = () => reject(new Error('video'));
            setTimeout(() => reject(new Error('timeout')), 8000);
            video.play().catch(reject);
        });
        if (!video.videoWidth || !video.videoHeight) return { ok: false, reason: 'failed' };
        const picture = scaled(video, video.videoWidth, video.videoHeight);
        return picture ? { ok: true, picture: { ...picture, source: 'display' } } : { ok: false, reason: 'failed' };
    } catch {
        return { ok: false, reason: 'failed' };
    } finally {
        stream.getTracks().forEach(track => track.stop());
    }
}

/* The style values copied onto the drawing, so it looks like the page. */
const STYLES = ['color', 'background-color', 'font-family', 'font-size', 'font-weight', 'font-style', 'line-height', 'letter-spacing', 'text-align',
    'text-decoration-line', 'text-transform', 'white-space', 'display', 'flex-direction', 'flex-wrap', 'flex-grow', 'flex-shrink', 'flex-basis',
    'justify-content', 'align-items', 'gap', 'grid-template-columns', 'grid-column', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
    'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'border-top', 'border-right', 'border-bottom', 'border-left', 'border-radius',
    'box-sizing', 'max-width', 'min-width', 'list-style-type', 'vertical-align', 'opacity', 'visibility', 'overflow-wrap'];

/* The most elements the page drawing styles. A longer page is cut there. */
const MAX_ELEMENTS = 1500;

/* Copy the look of each element of the page onto its copy. Parts that cannot be drawn safely are taken out:
   scripts, frames, media, pictures from other places, the assistant's own panel, and anything typed into a field the page shows as dots (a key, a PIN or a password). */
function styledCopy(main) {
    const copy = main.cloneNode(true);
    const from = [main, ...main.querySelectorAll('*')];
    const to = [copy, ...copy.querySelectorAll('*')];
    const drop = [];
    for (let i = 0; i < to.length; i++) {
        const src = from[i], dst = to[i];
        if (i > MAX_ELEMENTS || src.matches('script, style, link, iframe, object, embed, video, audio, canvas, img, picture, svg, [data-assistant-drawer], [data-jarvis-card]')) {
            drop.push(dst);
            continue;
        }
        const cs = window.getComputedStyle(src);
        dst.setAttribute('style', STYLES.map(p => `${p}:${cs.getPropertyValue(p)}`).join(';'));
        for (const name of ['class', 'id', 'src', 'srcset', 'href', 'background']) dst.removeAttribute(name);
        for (const attr of Array.from(dst.attributes)) if (attr.name.startsWith('on') || attr.name.startsWith('data-')) dst.removeAttribute(attr.name);
        if (src.tagName === 'INPUT' || src.tagName === 'TEXTAREA') {
            // A field the page shows as dots is a key, a PIN or a password. Its text never goes into the drawing.
            const dots = cs.getPropertyValue('-webkit-text-security');
            const secret = src.type === 'password' || src.type === 'hidden' || (dots !== '' && dots !== 'none')
                || ['one-time-code', 'current-password', 'new-password'].includes(src.autocomplete);
            if (src.tagName === 'TEXTAREA') dst.textContent = secret ? '' : src.value;
            else dst.setAttribute('value', secret ? '' : src.value);
        }
    }
    drop.forEach(node => node.remove());
    return copy;
}

/* A drawing of the main part of this page, made inside the page with no share picker. It shows the
   text and layout, not pictures or video. Call this from a button press only.
   Returns { ok: true, picture } or { ok: false, reason: 'failed' }. */
export async function capturePage() {
    try {
        const main = document.querySelector('main');
        if (!main) return { ok: false, reason: 'failed' };
        const box = main.getBoundingClientRect();
        const width = Math.max(320, Math.min(1600, Math.round(box.width)));
        const height = Math.max(240, Math.min(Math.round(main.scrollHeight), window.innerHeight * 2));
        const body = window.getComputedStyle(document.body);
        const frame = document.createElement('div');
        // The serializer writes the XHTML namespace itself, which the drawing needs.
        frame.setAttribute('style', `width:${width}px;height:${height}px;overflow:hidden;background:${body.backgroundColor};color:${body.color};font-family:${body.fontFamily};font-size:${body.fontSize}`);
        frame.appendChild(styledCopy(main));
        const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}"><foreignObject width="100%" height="100%">${new XMLSerializer().serializeToString(frame)}</foreignObject></svg>`;
        const image = new Image();
        await new Promise((resolve, reject) => {
            image.onload = resolve;
            image.onerror = () => reject(new Error('image'));
            image.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg);
        });
        // Some browsers do not let a page read back a drawing made this way. That ends here as a failure.
        const picture = scaled(image, width, height);
        return picture ? { ok: true, picture: { ...picture, source: 'page' } } : { ok: false, reason: 'failed' };
    } catch {
        return { ok: false, reason: 'failed' };
    }
}
