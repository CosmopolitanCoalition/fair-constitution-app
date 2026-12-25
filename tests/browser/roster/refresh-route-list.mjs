// @ts-check
// Refresh the authoritative route snapshot the page roster derives from.
// Reads `php artisan a11y:page-list` on stdin (every GET route of the live router with
// its middleware and what it answers) and writes route-list.json beside this file.
//
//   docker exec fc_app php artisan a11y:page-list | node tests/browser/roster/refresh-route-list.mjs
//
// The command reads the same router as `route:list --json`. It adds the kind of answer
// (page, view, data, file, redirect), the components and the parameter patterns, so a
// data endpoint outside /api is never swept as a page. It opens no database.
//
// After a refresh the pins in pins.json no longer match when a page was added, removed or
// guarded in a new way. Read the difference, then write them on purpose:
//   node tests/browser/roster/roster.mjs --write-pins
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = path.dirname(fileURLToPath(import.meta.url));

let raw = '';
process.stdin.setEncoding('utf8');
process.stdin.on('data', (c) => (raw += c));
process.stdin.on('end', () => {
    const table = JSON.parse(raw.slice(raw.indexOf('[')));
    if (!table.length || !table[0].kind) {
        throw new Error('the input is not the output of a11y:page-list');
    }
    const rows = table.map((r) => ({
        uri: '/' + String(r.uri || '').replace(/^\/+/, ''),
        name: r.name ?? null,
        middleware: [...(r.middleware || [])].sort(),
        kind: r.kind,
        components: r.components || [],
        wheres: r.wheres && !Array.isArray(r.wheres) ? r.wheres : {},
        ...(r.samples && r.samples.length ? { samples: r.samples } : {}),
    }));
    rows.sort((a, b) => (a.uri < b.uri ? -1 : a.uri > b.uri ? 1 : (a.name || '') < (b.name || '') ? -1 : 1));
    const head = {
        _provenance: 'php artisan a11y:page-list, every GET route. Refresh: tests/browser/roster/refresh-route-list.mjs',
        _capturedAt: new Date().toISOString().slice(0, 10),
    };
    // One route per line keeps the file short and its differences readable.
    const text = JSON.stringify(head, null, 1).replace(/\n\}$/, ',\n "routes": [\n') + rows.map((r) => '  ' + JSON.stringify(r)).join(',\n') + '\n ]\n}\n';
    JSON.parse(text);
    fs.writeFileSync(path.join(HERE, 'route-list.json'), text);
    process.stderr.write(`route-list.json written: ${rows.length} GET routes\n`);
});
