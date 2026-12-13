/**
 * A page that stays open for days (a room display, a car screen, an installed phone app) must
 * pick up a new build of the interface by itself. This module looks at the build list on the
 * node every few minutes. When the list changed, the page reloads at a quiet moment: nobody is
 * typing, nothing is playing, no call is open.
 */
const CHECK_MS = 4 * 60 * 1000;
const RETRY_MS = 30 * 1000;

/** True when a reload would interrupt the person. Pure: takes the document it reads. */
export function isBusy(doc) {
    const active = doc.activeElement;
    const typing = !!active && (['INPUT', 'TEXTAREA', 'SELECT'].includes(active.tagName) || active.isContentEditable === true);
    if (typing) return true;
    const media = [...doc.querySelectorAll('video, audio')];
    if (media.some((item) => !item.paused && !item.ended)) return true;
    return !!doc.querySelector('[data-keep-page], dialog[open]');
}

/** The mark of a build: the validator headers of the build list. */
export async function readBuildMark(fetcher) {
    const answer = await fetcher('/build/manifest.json', { method: 'HEAD', cache: 'no-store' });
    if (!answer.ok) return null;
    return answer.headers.get('etag') || answer.headers.get('last-modified') || null;
}

export function startBuildWatch({ win = window, checkMs = CHECK_MS, retryMs = RETRY_MS } = {}) {
    if (!win?.fetch || win.__cgaBuildWatch) return;
    win.__cgaBuildWatch = true;
    let first = null;
    const check = async () => {
        let delay = checkMs;
        try {
            if (win.document.visibilityState !== 'hidden' || first === null) {
                const mark = await readBuildMark(win.fetch.bind(win));
                if (mark && first === null) first = mark;
                else if (mark && mark !== first) {
                    if (!isBusy(win.document)) { win.location.reload(); return; }
                    delay = retryMs;
                }
            }
        } catch (e) { /* the node did not answer: try again at the next check */ }
        win.setTimeout(check, delay);
    };
    win.setTimeout(check, 5000);
}
