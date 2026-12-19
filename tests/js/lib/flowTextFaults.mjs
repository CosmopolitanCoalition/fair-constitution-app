/**
 * Lane Q1: the text faults of every flow file and every English flow catalogue (flowText.js).
 * The catalogue c_flow_roles and the screens Role* belong to a sibling lane and are read by its own tests.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { textFaults, catalogueFaults, keysOf } from '../../../resources/js/flows/flowText.js';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..');
const FLOWS = path.join(ROOT, 'resources/flows');
const EN = path.join(ROOT, 'resources/js/i18n/locales/en');
const SIBLING = new Set(['c_flow_roles']);

export const read = (name) => JSON.parse(fs.readFileSync(path.join(EN, name + '.json'), 'utf8'));

/** Every flow definition of resources/flows. */
export function flows() {
    return fs.readdirSync(FLOWS).filter((f) => f.endsWith('.json')).sort()
        .map((f) => JSON.parse(fs.readFileSync(path.join(FLOWS, f), 'utf8')))
        .filter((d) => !SIBLING.has(d.catalogue));
}

/** The flow catalogues this linter reads whole. */
export function catalogues() {
    return fs.readdirSync(EN).filter((f) => /^c_flow[a-z0-9_]*\.json$/.test(f)).map((f) => f.slice(0, -5)).filter((c) => !SIBLING.has(c)).sort();
}

/** Every text fault: { rule, flow?, catalogue?, key, where, why }. */
export function allTextFaults() {
    const out = [];
    const base = read('c_flow');
    const named = new Set();
    for (const def of flows()) {
        const cat = { ...base, ...read(def.catalogue) };
        for (const k of keysOf(def)) named.add(k.key);
        for (const f of textFaults(def, cat)) out.push({ ...f, flow: def.id });
    }
    for (const c of catalogues()) for (const f of catalogueFaults(read(c), named)) out.push({ ...f, catalogue: c });
    return out;
}
