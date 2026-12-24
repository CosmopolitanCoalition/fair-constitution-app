/** The host name of an address, for a line a person reads. An empty text when it is no address. */
export function hostOf(url) {
    try { return new URL(url).host; } catch { return ''; }
}
