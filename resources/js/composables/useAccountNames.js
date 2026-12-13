import { ref } from 'vue';
import { accountText } from '@/lib/accountNames.js';

/**
 * Lane many-accounts (W-0606): the names of the signed-in person's accounts of outside services.
 * Mail carries an account key in `account`. Events and contacts carry it in `external_source`.
 * The lists show the name the person gave that account. One read serves every list on the page.
 */
const names = ref({});
let asked = null;

function read() {
    asked = fetch('/connections/services/list', { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        .then(r => (r.ok ? r.json() : { data: {} }))
        .then(body => { names.value = body.data && !Array.isArray(body.data) ? body.data : {}; })
        .catch(() => { asked = null; });
    return asked;
}

export function useAccountNames() {
    if (!asked) read();
    return { names, accountName: key => accountText(names.value, key), reload: read };
}
