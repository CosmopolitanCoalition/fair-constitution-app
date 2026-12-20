/* ============================================================================
   CGA — lib/dashboards.js
   Work row W-0557: how the dashboards page shows one dashboard of the server
   (App\Services\Home\Dashboards). Plain functions, no Vue, so node tests read them.

   A figure names the page that holds its records by its id in the page registry.
   The address comes from the registry, so this file holds no address.
   ============================================================================ */

/** The mark and the space of each dashboard, in the order the page shows them. */
export const DASHBOARDS = {
    day: { icon: 'clock', space: 'me', page: 'workspace-calendar' },
    tasks: { icon: 'list-checks', space: 'me', page: 'workspace-tasks' },
    routines: { icon: 'clock', space: 'me', page: 'workspace-routines' },
    community: { icon: 'landmark', space: 'community', page: 'home' },
};

/** The figures that ask for attention when they are above zero. */
export const WARN_FIGURES = ['tasks_late', 'runs_waiting'];

/** The run states the page has words for. Any other state reads as "stopped". */
export const RUN_STATES = ['done', 'waiting', 'resuming', 'rejected', 'expired', 'timeout', 'stopped'];

/**
 * One dashboard as the page draws it, or null for a dashboard this page does not know.
 * @param {{id: string, figures?: Array, rows?: Array, place?: string|null}} board
 * @param {(pageId: string) => string} hrefOf   the page registry's address of a page id
 */
export function boardView(board, hrefOf) {
    const look = board && DASHBOARDS[board.id];
    if (!look) return null;
    const count = (n) => (Number.isFinite(Number(n)) && Number(n) > 0 ? Math.floor(Number(n)) : 0);
    return {
        id: board.id,
        icon: look.icon,
        space: look.space,
        href: hrefOf(look.page),
        place: board.place || null,
        figures: (board.figures || []).map((f) => ({
            key: String(f.key), n: count(f.n), href: hrefOf(f.page || look.page), warn: WARN_FIGURES.includes(f.key) && count(f.n) > 0,
        })),
        rows: (board.rows || []).map((row) => ({
            ...row,
            noteKey: board.id === 'routines' ? (RUN_STATES.includes(row.note) ? row.note : 'stopped') : undefined,
            // Only a community row leaves the page for its own record. Its address is a path of this site.
            href: board.id === 'community' && typeof row.href === 'string' && /^\/(?!\/)/.test(row.href) ? row.href : '',
        })),
    };
}
