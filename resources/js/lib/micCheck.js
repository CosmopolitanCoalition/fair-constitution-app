/* The microphone level check (lane P1). One owner of the check for every page that offers it:
 * the guest join page of a call, the sound step of the voice guide, and the Voice page.
 *
 * startMicCheck() asks the browser for the microphone, reads the level for a few seconds, then
 * stops every track. Nothing is recorded or sent. The result is one word:
 *   heard  the microphone works and the box heard a sound
 *   quiet  the microphone is on, but the box heard nothing
 *   none   the browser gives no microphone, or the person did not allow it
 *
 * The browser parts come in as options, so a test runs the check with no browser. */

export const MIC_LISTEN_MS = 4000;
/* A level above this (0 to 100) is a sound, not the hiss of a quiet room. */
export const MIC_HEARD_LEVEL = 4;

/** The peak of one frame of samples (bytes around 128) as a level from 0 to 100. */
export function peakLevel(buf) {
    let peak = 0;
    for (const b of buf) peak = Math.max(peak, Math.abs(b - 128));
    return Math.min(100, Math.round(peak / 1.28));
}

/** The word for the loudest level heard. */
export const micWord = (loudest) => (loudest > MIC_HEARD_LEVEL ? 'heard' : 'quiet');

/**
 * Starts a check. Returns { done, stop }: `done` resolves to heard, quiet or none; `stop` ends the
 * check early (the page closes) and lets go of the microphone at once.
 */
export function startMicCheck({
    ms = MIC_LISTEN_MS,
    onLevel = () => {},
    media = globalThis.navigator?.mediaDevices,
    Ctx = globalThis.AudioContext || globalThis.webkitAudioContext,
    frame = globalThis.requestAnimationFrame?.bind(globalThis) || ((fn) => setTimeout(fn, 16)),
    now = () => Date.now(),
} = {}) {
    let stopped = false;
    let wake = null;
    const stop = () => { stopped = true; if (wake) { const w = wake; wake = null; w(); } };
    const done = (async () => {
        if (!media?.getUserMedia) return 'none';
        let stream = null;
        let ctx = null;
        try {
            stream = await media.getUserMedia({ audio: true });
            if (stopped) return 'quiet';
            if (!Ctx) return 'heard'; // No level reader: the browser gave a microphone, so it works.
            ctx = new Ctx();
            const an = ctx.createAnalyser();
            ctx.createMediaStreamSource(stream).connect(an);
            const buf = new Uint8Array(an.fftSize);
            const until = now() + ms;
            let loudest = 0;
            await new Promise((resolve) => {
                wake = resolve;
                const tick = () => {
                    if (stopped) return;
                    an.getByteTimeDomainData(buf);
                    const level = peakLevel(buf);
                    loudest = Math.max(loudest, level);
                    onLevel(level);
                    if (now() < until) frame(tick);
                    else { wake = null; resolve(); }
                };
                tick();
            });
            return micWord(loudest);
        } catch {
            return 'none';
        } finally {
            try { stream?.getTracks().forEach((t) => t.stop()); } catch { /* the tracks are gone */ }
            try { ctx?.close?.(); } catch { /* closed */ }
            onLevel(0);
        }
    })();
    return { done, stop };
}
