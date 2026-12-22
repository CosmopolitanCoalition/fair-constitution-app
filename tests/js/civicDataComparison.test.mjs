import test from 'node:test';
import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';

// W-1052: the written comparison stays true to the code it names, and proposes no change of map data by itself.
test('the civic data comparison names code and pages that exist (W-1052)', () => {
    const doc = readFileSync('docs/architecture/CIVIC_DATA_COMPARISON.md', 'utf8');
    const files = [...doc.matchAll(/`(app\/[^`]+\.php)`/g)].map(m => m[1]);
    assert.ok(files.length >= 4);
    for (const f of files) assert.ok(existsSync(f), f);
    const routes = readFileSync('routes/web.php', 'utf8');
    for (const r of ["'/jurisdictions'", "'/jurisdictions/{jurisdiction:slug}'", "'/jurisdictions/{jurisdiction:slug}/map'"]) assert.ok(routes.includes(r), r);
    assert.match(readFileSync('app/Services/Assistant/Community/MyRepresentatives.php', 'utf8'), /\/civic\/record\?tab=representatives/);
    for (const part of ['What is known about the plugin', 'The comparison', 'Missing on the node', 'Choices of the operator']) assert.ok(doc.includes(part), part);
    assert.match(doc, /Any change to map data waits for the word of the operator/);
    assert.ok(readFileSync('docs/README.md', 'utf8').includes('CIVIC_DATA_COMPARISON.md'));
});
