/**
 * Lane many-accounts (W-0606): the text a list shows for the account an item was copied from.
 * `map` is the answer of /connections/services/list: account key to { shown, ... }.
 * An unknown key (an account that was removed, or a mailbox filed by a tool) shows as it is.
 */
export function accountText(map, key) {
    if (!key) return '';
    return map?.[key]?.shown || String(key);
}
