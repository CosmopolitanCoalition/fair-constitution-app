import { ref } from 'vue';
import { accountText } from '@/lib/accountNames.js';

/**
 * Lane many-accounts (W-0606): the names of the signed-in person's accounts of outside services.
 * Mail carries an account key in `account`. Events and contacts carry it in `external_source`.
 * The lists show the name the person gave that account. Each page reads the names when it opens,
 * so a name that was added, changed or removed on the services page shows at once. Calls made
 * while one read is under way share that read.
 */
const names = ref({});
let pending = null;

function read() {
    if (pending) return pending;
    pending = fetch('/connections/services/list', { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        .then(r => (r.ok ? r.json() : null))
        .then(body => { if (body) names.value = body.data && !Array.isArray(body.data) ? body.data : {}; })
        .catch(() => {})
        .finally(() => { pending = null; });
    return pending;
}

export function useAccountNames() {
    read();
    return { names, accountName: key => accountText(names.value, key), reload: read };
}
