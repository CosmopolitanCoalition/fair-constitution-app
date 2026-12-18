/*
 * lib/tradeStates.js — the state chips of the Work and trade pages (lane R3).
 * A stored state code (open, filled, withdrawn …) shows as a plain word with an icon and a tone,
 * never as the raw code and never by colour alone. The word comes from c_orgspace_trade.state_*;
 * a code no row names shows as its own words with the underscores removed.
 */
const TONES = {
    open: ['ok', 'check'], active: ['ok', 'check'], signed: ['ok', 'check'], accepted: ['ok', 'check'],
    hired: ['ok', 'check'], settled: ['ok', 'check'], completed: ['ok', 'check'], resolved: ['ok', 'check'],
    matched: ['ok', 'check'], executed: ['ok', 'check'], approved: ['ok', 'check'], paid: ['ok', 'check'],
    pending: ['warn', 'clock'], proposed: ['warn', 'clock'], draft: ['warn', 'clock'], offered: ['warn', 'clock'],
    applied: ['warn', 'clock'], awaiting: ['warn', 'clock'], negotiating: ['warn', 'clock'], ordered: ['warn', 'clock'],
    reserved: ['warn', 'clock'], submitted: ['warn', 'clock'], held: ['warn', 'clock'], placed: ['warn', 'clock'],
    listed: ['ok', 'check'], sold: ['muted', 'check'], filled: ['muted', 'check'], refused: ['warn', 'alert-triangle'], failed: ['warn', 'alert-triangle'],
    voided: ['muted', 'x'], cancelled: ['muted', 'x'], declined: ['muted', 'x'], withdrawn: ['muted', 'x'],
};

/** {tone, icon, word} for a state code. */
export function tradeState(code, t) {
    const c = String(code ?? '').toLowerCase();
    const [tone, icon] = TONES[c] ?? ['muted', 'minus'];
    const plain = c ? c.replaceAll('_', ' ').replace(/^./, (x) => x.toUpperCase()) : '';
    return { tone, icon, word: c ? t('c_orgspace_trade.state_' + c, plain) : '' };
}
