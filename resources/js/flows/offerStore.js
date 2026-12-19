/**
 * Lane GF8: the guides offered to the signed-in person, shared by the Today strip
 * (Components/Flows/FlowOffers.vue), the badge of the Learn menu (Components/Flows/FlowOfferBadge.vue)
 * and the Learn by doing page. One request serves all three; a mark or a dismissal updates all three.
 *
 *   loadOffers()            GET /api/flows/offers once (again with force)
 *   markSeen(ids)           POST /api/flows/offers/seen: the strip showed them
 *   dismissOffer(id, ever)  POST /api/flows/offers/<id>/dismiss: "Not now" or "Do not show again"
 *
 * The server decides every offer (App\Services\Flows\Offers\FlowOffers). This file only keeps the
 * answer. No answer, or an error, leaves the list empty: the page stands as before.
 */
import { reactive } from 'vue';
import { csrfFetch } from '@/lib/csrf.js';

export const offerState = reactive({ offers: [], fresh: 0, loaded: false });

let pending = null;

function recount() {
    offerState.fresh = offerState.offers.filter((o) => o && o.new).length;
}

export function loadOffers(force = false) {
    if (pending && !force) return pending;
    if (typeof fetch !== 'function') {
        offerState.loaded = true;
        return Promise.resolve(offerState);
    }
    pending = fetch('/api/flows/offers', { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        .then((r) => (r && r.ok ? r.json() : null))
        .then((body) => {
            if (body && Array.isArray(body.offers)) {
                offerState.offers = body.offers;
                recount();
            }
            offerState.loaded = true;
            return offerState;
        })
        .catch(() => {
            offerState.loaded = true;
            return offerState;
        });
    return pending;
}

export async function markSeen(ids) {
    const list = (Array.isArray(ids) ? ids : []).filter((id) => offerState.offers.some((o) => o.flow === id && o.new));
    if (!list.length) return;
    for (const o of offerState.offers) if (list.includes(o.flow)) o.new = false;
    recount();
    try {
        await csrfFetch('/api/flows/offers/seen', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ flows: list }) });
    } catch {
        /* The mark is kept on the page; the next load asks again. */
    }
}

export async function dismissOffer(id, forever = false) {
    offerState.offers = offerState.offers.filter((o) => o.flow !== id);
    recount();
    try {
        await csrfFetch('/api/flows/offers/' + encodeURIComponent(id) + '/dismiss', {
            method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ forever: Boolean(forever) }),
        });
    } catch {
        /* Hidden on this page; the next load asks again. */
    }
}
