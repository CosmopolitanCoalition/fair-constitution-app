/* ============================================================================
   CGA — lib/toolDrafts.js
   Work row W-0525: how the tools page shows the dry run of a tool and the state
   of a drafted tool. Plain functions, no Vue, so node tests read them.
   ============================================================================ */

/** The outcomes of a dry run (App\Services\Assistant\ToolDryRun::OUTCOMES), each with its chip. */
export const DRY_OUTCOMES = {
    ran: { tone: 'ok', icon: 'check' },
    would_change: { tone: 'info', icon: 'shield' },
    refused: { tone: 'muted', icon: 'x' },
    incomplete: { tone: 'warn', icon: 'alert-triangle' },
    not_built: { tone: 'warn', icon: 'alert-triangle' },
    failed: { tone: 'warn', icon: 'alert-triangle' },
};

/** The states of a drafted tool (App\Services\Assistant\ToolDrafts::list), each with its chip. */
export const DRAFT_STATES = {
    inactive: { tone: 'muted', icon: 'x' },
    waiting: { tone: 'info', icon: 'shield' },
    active: { tone: 'ok', icon: 'check' },
    withdrawn: { tone: 'muted', icon: 'x' },
};

/** The answer of a dry run as the page draws it. An outcome this page does not know reads as failed. */
export function dryView(dry) {
    const outcome = dry && DRY_OUTCOMES[dry.outcome] ? dry.outcome : 'failed';
    const values = dry && dry.values && typeof dry.values === 'object' ? dry.values : {};
    return {
        tool: String(dry?.tool || ''),
        outcome,
        ...DRY_OUTCOMES[outcome],
        said: String(dry?.said || ''),
        asksFirst: !!dry?.asks_first,
        values: Object.entries(values).map(([name, value]) => `${name}: ${value === true ? '✓' : value}`),
    };
}

/** The chip of a drafted tool. A state this page does not know reads as inactive: a draft is never shown active by mistake. */
export function draftChip(state) {
    const known = DRAFT_STATES[state] ? state : 'inactive';
    return { state: known, ...DRAFT_STATES[known] };
}

/** The phrases typed in one field, split at commas and line ends. Empty parts and repeats are left out. */
export function draftPhrases(text, max = 5) {
    const seen = new Set();
    for (const part of String(text || '').split(/[,;\n]+/)) {
        const phrase = part.trim().replace(/\s+/g, ' ');
        if (phrase) seen.add(phrase);
    }
    return [...seen].slice(0, Math.max(1, max));
}
