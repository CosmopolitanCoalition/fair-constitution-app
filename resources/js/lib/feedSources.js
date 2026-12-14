// Lane feed-sources (W-0752): small helpers for the feed by source. No browser APIs, so node --test reads them.

/** The words key for a chip. A source with a name puts the name inside the words. */
export function sourceLabelKey(source) {
    const type = source?.type || '';
    return `c_personal.fsr_chip_${['place', 'household', 'organization', 'circle', 'following', 'public'].includes(type) ? type : 'public'}`;
}

/** Adds the key when it is not chosen, takes it out when it is. The order of choosing is kept. */
export function toggleSource(chosen, key) {
    const list = Array.isArray(chosen) ? chosen : [];
    return list.includes(key) ? list.filter(k => k !== key) : [...list, key];
}

/** The query part for the feed: empty for every source, else "&source=a,b". */
export function sourceQuery(chosen) {
    const list = (Array.isArray(chosen) ? chosen : []).filter(Boolean);
    return list.length ? `&source=${encodeURIComponent(list.join(','))}` : '';
}

/** The sources of a list that are in `keys`, in the order of the list. */
export function sourcesIn(list, keys) {
    const want = new Set(Array.isArray(keys) ? keys : []);
    return (Array.isArray(list) ? list : []).filter(s => want.has(s.key));
}
