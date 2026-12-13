import { ref } from 'vue';

/**
 * The names of the organizations the signed-in person belongs to, by id. The calendar, task and
 * note pages use it to say which organization owns a row. One read for each page that asks.
 */
export function useOrgOwners() {
    const names = ref({});
    fetch('/organizations/assets/mine', { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        .then(r => (r.ok ? r.json() : { organizations: [] }))
        .then(j => { names.value = Object.fromEntries((j.organizations || []).map(o => [o.id, o.name])); })
        .catch(() => {});
    /** The name of one organization, or '' when it is not known. */
    const name = id => names.value[id] || '';
    return { names, name };
}
