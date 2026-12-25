/** Work row W-1119, lane 3: small parts of the recording pages, with no Vue, so a test reads them alone. */

/** 3725 seconds as 1:02:05, and 65 as 1:05. */
export function clockTime(seconds) {
    const s = Math.max(0, Math.round(Number(seconds) || 0));
    const two = (n) => String(n).padStart(2, '0');
    const h = Math.floor(s / 3600);
    const m = Math.floor((s % 3600) / 60);
    return h ? `${h}:${two(m)}:${two(s % 60)}` : `${m}:${two(s % 60)}`;
}

/**
 * A file that was cut off by a crash holds no length, and a browser then shows no time line. A jump far past the end makes
 * the browser read the file and find the length; then it goes back to the start.
 */
export function findLength(video) {
    if (!video || Number.isFinite(video.duration)) return;
    const back = () => {
        if (!Number.isFinite(video.duration)) return;
        video.removeEventListener('durationchange', back);
        video.currentTime = 0;
    };
    video.addEventListener('durationchange', back);
    video.currentTime = 1e7;
}
