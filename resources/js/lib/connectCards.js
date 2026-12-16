/* Setup flow wave V2, lane connect (W-0781, W-0778): which recipe cards a page of the Connect step
 * shows, and in what order. The server holds the same rule (App\Services\Integrations\SetupRecipes::arrange),
 * so the step page and the rehearsal agree.
 *
 * A recipe in setupRecipes.json carries:
 *   page           the part of the Connect step it belongs to (no_account, token, provider_app, devices, monitoring, reach, server_tools)
 *   tiles          the help tiles of S1.5 it serves (calendar_mail, home_devices, films_music, posts_streams, phone_texts, work_money, community)
 *   operator_only  shown to the box owner only
 *   setup_hidden   never shown in the setup flow (Bluesky)
 *   later_more     folds under 'More' for a person who is not the owner (Cloudflare)
 *
 * The rule:
 *   1. Drop operator_only cards for a person who is not the owner, and setup_hidden cards.
 *   2. No tiles chosen: keep the order of the file. Nothing folds, except later_more for a later person.
 *   3. Tiles chosen: cards that serve a chosen tile come first, ordered by the first chosen tile they
 *      serve (the order the person chose them in), then by the order of the file. The rest fold under 'More'.
 * This file has no imports, so node --test loads it. */

export const TILES = ['calendar_mail', 'home_devices', 'films_music', 'posts_streams', 'phone_texts', 'work_money', 'community'];

/** True when this person may see the card. */
export function visibleTo(recipe, { owner = false, setup = true } = {}) {
    if (!recipe) return false;
    if (recipe.operator_only && !owner) return false;
    if (setup && recipe.setup_hidden) return false;
    return true;
}

/**
 * The cards of one page. `recipes` is the services (or node) map of setupRecipes.json.
 * Gives { shown: [id...], more: [id...] }.
 */
export function arrange(recipes, { page = null, tiles = [], owner = false, setup = true } = {}) {
    const chosen = (tiles || []).filter(tile => TILES.includes(tile));
    const ids = Object.keys(recipes || {}).filter(id => (page === null || recipes[id].page === page) && visibleTo(recipes[id], { owner, setup }));
    const shown = [], more = [];
    const rank = id => {
        let best = Infinity;
        for (const tile of recipes[id].tiles || []) {
            const at = chosen.indexOf(tile);
            if (at !== -1 && at < best) best = at;
        }
        return best;
    };
    ids.forEach((id, order) => {
        const recipe = recipes[id];
        if (recipe.later_more && !owner) { more.push(id); return; }
        if (!chosen.length) { shown.push({ id, rank: 0, order }); return; }
        const r = rank(id);
        if (r === Infinity) more.push(id);
        else shown.push({ id, rank: r, order });
    });
    shown.sort((a, b) => a.rank - b.rank || a.order - b.order);
    return { shown: shown.map(x => x.id), more };
}

/** The 'Owner:' line of a saved card: the name of the person who owns the connection. */
export function ownerLine(card, meId) {
    if (!card?.saved) return null;
    const owner = card.saved.owner || null;
    if (!owner) return null;
    return { you: owner.id === meId, name: owner.name || '' };
}
