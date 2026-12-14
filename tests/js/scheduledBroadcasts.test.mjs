// Lane scheduled-stream (W-0645). The room panel carries the scheduled broadcasts, every word has a key,
// and a broadcast a schedule started is sent with the same start function, never a second path.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

const root = new URL('../../resources/js/', import.meta.url);

test('the schedule component has every key and the panel joins it to the one start function', async () => {
    const comp = await readFile(new URL('Components/Civic/Room/ScheduledBroadcasts.vue', root), 'utf8');
    const keys = JSON.parse(await readFile(new URL('i18n/locales/en/c_personal.json', root), 'utf8'));
    const used = [...comp.matchAll(/tx\('([a-z_]+)'[,)]/g)].map((m) => m[1]);
    assert.ok(used.length > 20);
    for (const s of ['scheduled', 'running', 'done', 'cancelled', 'failed']) used.push(`status_${s}`);
    for (const key of used) assert.ok(keys[`sst_${key}`], `c_personal.sst_${key}`);
    for (const key of Object.keys(keys).filter((k) => k.startsWith('sst_'))) assert.doesNotMatch(keys[key], /—/, key);
    assert.doesNotMatch(comp, /type="password"/);

    const panel = await readFile(new URL('Components/Civic/Room/BroadcastPanel.vue', root), 'utf8');
    assert.match(panel, /<ScheduledBroadcasts\b/);
    assert.match(panel, /existingId: sch\.broadcast_id/);
    const engine = await readFile(new URL('lib/roomBroadcast.js', root), 'utf8');
    assert.match(engine, /existingId = null/);
    // A scheduled broadcast that fails in this browser is not ended here; the schedule tries again.
    assert.match(engine, /broadcast\.info\?\.id && !existingId/);
});
