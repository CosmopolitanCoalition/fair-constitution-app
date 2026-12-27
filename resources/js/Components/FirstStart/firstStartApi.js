/* First start, lane S4: the one caller of the /first-start/* endpoints
   (routes/setup_v2/first_start.php). Every call is a POST with JSON. A refusal
   throws an Error whose message is the server's sentence, so a step shows it
   as it is. */
import { csrfFetch } from '@/lib/csrf';
import { tvFocusOn } from '@/lib/tvFocus.js';

/* The account that this page makes. While the box makes it, the page asks its run every few seconds and the box
   answers "sign in first": the run belongs to the new person already, and this page has no sign-in yet. That is
   not a setup that another device finished, so the page stays (ownAccount). */
let making = 0;
let made = false;
export const ownAccount = () => made || making > 0;

export async function firstStartPost(path, body = {}, t = null) {
    const who = path === 'who';
    if (who) making += 1;
    try {
        const data = await post(path, body, t);
        if (who) made = true;
        return data;
    } finally {
        if (who) making -= 1;
    }
}

async function post(path, body, t) {
    const res = await csrfFetch('/first-start/' + path, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(body),
    }, t);
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
        const firstField = data && data.errors ? Object.values(data.errors)[0] : null;
        const message = data.error || (Array.isArray(firstField) ? firstField[0] : null) || data.message || 'failed';
        const error = new Error(message);
        error.status = res.status;
        error.data = data;
        throw error;
    }
    return data;
}

/** Moves focus among the items of a list with the arrow keys, Home and End. Returns true when it moved. */
export function arrowFocus(event, container, selector = '[data-tile]') {
    const keys = ['ArrowDown', 'ArrowRight', 'ArrowUp', 'ArrowLeft', 'Home', 'End'];
    // On a television the remote engine moves the focus, in the list and out of it (choiceKeys.js, W-1110).
    if (!container || !keys.includes(event.key) || tvFocusOn()) return false;
    const items = [...container.querySelectorAll(selector)].filter((el) => !el.disabled);
    if (!items.length) return false;
    const at = items.indexOf(document.activeElement);
    let next = at;
    if (event.key === 'Home') next = 0;
    else if (event.key === 'End') next = items.length - 1;
    else if (event.key === 'ArrowDown' || event.key === 'ArrowRight') next = at < 0 ? 0 : (at + 1) % items.length;
    else next = at < 0 ? items.length - 1 : (at - 1 + items.length) % items.length;
    event.preventDefault();
    items[next].focus();
    return true;
}
