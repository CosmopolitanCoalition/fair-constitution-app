/* The display shell state of this page visit (W-0555): the person's tab groups on this display and
   the launcher. The bar on every page and the display home page read the same copy. */
import { ref } from 'vue';
import { csrfFetch } from '@/lib/csrf';
import { moveId, withTab, withoutTab } from '@/lib/displayShell';

const groups = ref([]);
const launcher = ref({ pages: [], tools: [] });
const guest = ref(false);
const loaded = ref(false);
const error = ref('');
let reading = null;

async function send(path, method, data = null) {
    const r = await csrfFetch(path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data === null ? undefined : JSON.stringify(data) });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || '');
    return j;
}

/* One change to the groups. The node answers with the new list. A refusal is kept as a sentence. */
async function change(path, method, data, fallback) {
    error.value = '';
    try { groups.value = (await send(path, method, data)).groups || []; return true; } catch (e) { error.value = e.message || fallback; return false; }
}

export function useDisplayShell(failed = '') {
    /* Read the state once for each full page load. Pass a state the page already has to skip the call. */
    function load(state = null) {
        if (state) {
            groups.value = state.groups || []; launcher.value = state.launcher || { pages: [], tools: [] }; guest.value = !!state.guest; loaded.value = true;
            return Promise.resolve();
        }
        reading ??= fetch('/display/shell', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(r => (r.ok ? r.json() : null))
            .then(j => { if (j) load(j); })
            .catch(() => { reading = null; });
        return reading;
    }
    const create = (name, tabs = []) => change('/display/shell/groups', 'POST', { name, tabs }, failed);
    const rename = (id, name) => change(`/display/shell/groups/${id}`, 'PUT', { name }, failed);
    const setTabs = (id, tabs) => change(`/display/shell/groups/${id}`, 'PUT', { tabs }, failed);
    const close = id => change(`/display/shell/groups/${id}`, 'DELETE', null, failed);
    const move = (id, delta) => change('/display/shell/groups/order', 'PUT', { ids: moveId(groups.value.map(g => g.id), id, delta) }, failed);
    const addTab = (group, tab) => setTabs(group.id, withTab(group.tabs, tab));
    const removeTab = (group, href) => setTabs(group.id, withoutTab(group.tabs, href));

    return { groups, launcher, guest, loaded, error, load, create, rename, setTabs, close, move, addTab, removeTab };
}
