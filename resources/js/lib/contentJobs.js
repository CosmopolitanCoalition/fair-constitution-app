/**
 * The look of a media job state on the content pages: a chip with a mark and a word.
 * The word comes from c_personal.mwk_state_<state>. The colour is never the only sign.
 */
const CHIPS = {
    queued: { tone: 'info', icon: 'clock' },
    running: { tone: 'info', icon: 'refresh-cw' },
    paused: { tone: 'muted', icon: 'minus' },
    done: { tone: 'ok', icon: 'check' },
    failed: { tone: 'warn', icon: 'alert-triangle' },
    cancelled: { tone: 'muted', icon: 'x' },
};

/** The chip of a job state: { cls, icon }. An unknown state is a plain chip. */
export function jobChip(state) {
    const c = CHIPS[state] ?? { tone: 'muted', icon: 'info' };
    return { cls: `frame-chip frame-chip--${c.tone}`, icon: c.icon };
}
