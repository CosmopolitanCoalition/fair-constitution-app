/* ============================================================================
   lib/toolkitRequests.js (W-1050): the plain rules of the toolkit request card.
   Data and plain functions only, so a test runs them with no browser. The
   server holds the same lists (App\Services\Sites\SiteToolkits).
   ============================================================================ */
import { say } from './say.js';

export const TOOLKIT_STATES = ['asked', 'approved', 'sent', 'received', 'refused'];

/** What the owner matches the columns of an old list to. */
export const TOOLKIT_COLUMNS = ['name', 'email', 'company', 'address', 'city', 'region', 'postcode', 'place', 'state', 'asked_on', 'tracking', 'note'];

/** The rows one call sends. The server refuses more. */
export const TOOLKIT_CHUNK = 200;

/** The most rows one file brings in from the browser. A longer list comes in as two files. */
export const TOOLKIT_MAX_ROWS = 50000;

/** Words of a heading that point to each column, for the first guess. The owner corrects the guess. */
const HINTS = {
    name: ['name', 'full name', 'recipient'],
    email: ['email', 'e-mail', 'mail'],
    address: ['address', 'street', 'ship to', 'shipping address'],
    company: ['company', 'organization', 'organisation'],
    city: ['city', 'town'],
    region: ['region', 'province', 'state/province'],
    postcode: ['postcode', 'postal code', 'zip', 'zip code'],
    place: ['country', 'place', 'nation', 'state/country'],
    state: ['status', 'state', 'stage'],
    asked_on: ['date', 'requested', 'created', 'submitted', 'asked'],
    tracking: ['tracking', 'tracking code', 'tracking number'],
    note: ['note', 'notes', 'comment', 'comments', 'message'],
};

/**
 * Reads the text of a CSV file: commas, quoted fields, doubled quotes and line breaks in a quoted
 * field. Returns { headings, rows } where each row is { heading: value }. An empty line is left out.
 */
export function parseCsv(text, maxRows = TOOLKIT_MAX_ROWS) {
    const src = String(text ?? '').replace(/^\uFEFF/, '');
    const lines = [];
    let field = '', row = [], quoted = false;
    for (let i = 0; i < src.length; i++) {
        const c = src[i];
        if (quoted) {
            if (c === '"' && src[i + 1] === '"') { field += '"'; i++; } else if (c === '"') quoted = false; else field += c;
        } else if (c === '"' && field === '') quoted = true;
        else if (c === ',') { row.push(field); field = ''; } else if (c === '\n' || c === '\r') {
            if (c === '\r' && src[i + 1] === '\n') i++;
            row.push(field); field = '';
            if (row.some((v) => v.trim() !== '')) lines.push(row);
            row = [];
            if (lines.length > maxRows + 1) break; // the heading line, the rows, and one more row that says the file is longer
        } else field += c;
    }
    row.push(field);
    if (row.some((v) => v.trim() !== '') && lines.length <= maxRows + 1) lines.push(row);
    if (!lines.length) return { headings: [], rows: [], cut: false };
    const seen = new Set();
    const headings = lines[0].map((h, i) => {
        let name = h.trim().slice(0, 120) || say('c_pagewords.csv_column', 'Column {n}', { n: i + 1 });
        while (seen.has(name)) name += ' (2)';
        seen.add(name);
        return name;
    });
    const body = lines.slice(1, maxRows + 1);
    const rows = body.map((cells) => Object.fromEntries(headings.map((h, i) => [h, (cells[i] ?? '').trim()])));
    return { headings, rows, cut: lines.length - 1 > maxRows };
}

/** The first guess of which heading is which column: { name: 'Full Name', place: 'Country', ... }. */
export function guessColumns(headings) {
    const out = Object.fromEntries(TOOLKIT_COLUMNS.map((k) => [k, '']));
    const used = new Set();
    for (const exact of [true, false]) {
        for (const key of TOOLKIT_COLUMNS) {
            if (out[key]) continue;
            const hit = (headings || []).find((h) => !used.has(h) && HINTS[key].some((w) => { const l = h.toLowerCase().trim(); return exact ? l === w : l.includes(w); }));
            if (hit) { out[key] = hit; used.add(hit); }
        }
    }
    return out;
}

/** True when the match is enough for the server: the place, and the name, the email or the address. */
export function columnsReady(columns) {
    return !!(columns && columns.place && (columns.name || columns.email || columns.address));
}

/** The rows in chunks of the size one call sends. */
export function chunks(rows, size = TOOLKIT_CHUNK) {
    const out = [];
    for (let i = 0; i < (rows || []).length; i += size) out.push(rows.slice(i, i + size));
    return out;
}

/** Adds the answer of one chunk to the running sums. */
export function addResult(sum, result) {
    const out = { added: 0, same: 0, empty: 0, no_place: 0, state_unknown: 0, ...(sum || {}) };
    for (const k of Object.keys(out)) out[k] += Number(result?.[k] || 0);
    return out;
}
