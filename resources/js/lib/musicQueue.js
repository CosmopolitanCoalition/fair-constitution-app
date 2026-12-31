/** The queue of the Music page as items of the one player (lib/player.js), and what a new version of it asks for. */

/** The songs a person may hear. `place` is the place in the queue, `here` keeps the song on this screen. */
export const queueItems = tracks => (tracks || []).map((tr, place) => ({ tr, place })).filter(({ tr }) => tr && !tr.hidden && tr.src).map(({ tr, place }) => ({
    path: `music:${place}:${tr.id}`, src: tr.src, kind: 'audio', dir: false, here: true, place,
    name: tr.title || '', title: tr.title || '', artist: tr.artist || '', album: tr.album || '',
}));

/**
 * What to do with a version of the queue: { act: 'start' | 'pause' | 'resume' | null, volume }.
 * `before` is the last version this page saw, or null when the page just opened: nobody gave a command then, so what
 * plays goes on and nothing starts by itself.
 */
export function queueCommand(before, next, mine, items) {
    if (!before) return { act: null, volume: null };
    const volume = next.volume !== null && next.volume !== before.volume ? next.volume : null;
    if (!items.length) return { act: null, volume };
    if (next.state !== 'playing') return { act: mine ? 'pause' : null, volume };
    if (volume !== null && mine) return { act: null, volume };
    return { act: mine && mine.place === next.position ? 'resume' : 'start', volume };
}
