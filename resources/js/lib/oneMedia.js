/*
 * One thing plays at a time (operator, 2026-12-31): a film, a song, a video of a post, a lesson and a voice message
 * are treated the same. The one that starts pauses the one before.
 *
 * Left alone: the picture and voice of a live call (srcObject), and a video with no sound, such as a moving preview.
 * A film with its sound in a second file is one thing: both stand inside one part with data-media-set.
 * This file imports nothing, so a test reads it directly.
 */
const setOf = el => el.closest?.('[data-media-set]') || el;
const heard = el => !el.srcObject && !el.muted;

/** The elements that must pause because `started` began to play. */
export function othersToPause(started, all) {
    if (!heard(started)) return [];
    const mine = setOf(started);
    const stop = new Set(all.filter(el => el !== started && !el.paused && heard(el) && setOf(el) !== mine).map(setOf));
    return all.filter(el => !el.paused && stop.has(setOf(el)));
}

/** Watches the whole page. Returns a function that ends the watch. */
export function wireOneMedia(doc = document) {
    const onPlay = e => othersToPause(e.target, [...doc.querySelectorAll('video, audio')]).forEach(el => el.pause());
    // A video that gets its sound back while another one plays counts as a start.
    const onVolume = e => { if (!e.target.paused) onPlay(e); };
    doc.addEventListener('play', onPlay, true);
    doc.addEventListener('volumechange', onVolume, true);
    return () => { doc.removeEventListener('play', onPlay, true); doc.removeEventListener('volumechange', onVolume, true); };
}
