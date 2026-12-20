// Work row W-0919: a phone notice opens its item. The address of a notice names the item in its query
// (for a task: /workspace/tasks?task=<id>). This reads the id of the item from the address of the page.
// Only an id that has the form of a uuid is taken, so the address can carry nothing else into the page.
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

export function itemFromAddress(url, name) {
    if (typeof url !== 'string' || typeof name !== 'string') return null;
    const at = url.indexOf('?');
    if (at < 0) return null;
    const id = new URLSearchParams(url.slice(at + 1).split('#')[0]).get(name);
    return id && UUID.test(id) ? id.toLowerCase() : null;
}
