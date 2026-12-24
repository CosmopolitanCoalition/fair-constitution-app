// node --experimental-vm-modules --test tests/js/i18nUnusedKeys.test.mjs
//
// An English text of the pages exists only when code can read it: each one is translated into every
// language. scripts/i18n/unused_keys.mjs finds the texts that no code reads. DB-free.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { englishKeys } from '../../scripts/i18n/page_keys.mjs';
import { KEPT, WHOLE, aliveTest, unusedKeys } from '../../scripts/i18n/unused_keys.mjs';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const KEYS = englishKeys();
// Keys that nobody asks for. The names are built here, so that no file holds them.
const madeUp = (ns, ...parts) => `${ns}.${parts.join('_')}`;
const ID = ['zz', 'server', 'id'].join('');
const why = aliveTest(new Set([...KEYS, `c_map_health.nature.${ID}`, `c_map_health.${ID}`]));

test('every English text of the pages can be read by code', () => {
    assert.ok(KEYS.size > 30000);
    assert.deepEqual(unusedKeys(KEYS), [], 'No code reads these texts. Remove them with node scripts/i18n/unused_keys.mjs --delete, then node scripts/i18n/drop_orphans.mjs and node scripts/i18n/awaiting.mjs. '
        + 'When code does read one in a way the scan does not see, name the way in unused_keys.mjs (WHOLE).');
});

test('a dead text is told from each way to read a text', () => {
    for (const [key, way] of [
        ['c_civic.private_room.no_messages_yet', 'a literal key of a page'],
        ['c_host.not_in_play', 'a short key through a helper'],
        ['c_setupflow.S1_2_c1', 'PHP puts the key together: c_setupflow. + slug + _c + number'],
        ['c_setuphelp.google_step1', 'a JSON file gives only the number of steps'],
        ['c_flow_keys.tp_check_say', 'the JSON file of a guide names the short key'],
        ['c_orgspace.kind_member', 'the prefix and the word are both open'],
        ['c_journeys.become-a-resident.step.3.you', 'the number of the step is open'],
        ['c_states.case.filed', 'a state strip names the machine'],
        ['c_installedapp.offline_retry', 'the script of the installed app looks the sentence up'],
    ]) {
        assert.ok(KEYS.has(key), key);
        assert.notEqual(why(key), null, `${key}: ${way}`);
    }
    for (const key of [madeUp('c_civic.my_record', 'zz', 'nobody', 'asks'), madeUp('c_host', 'zz', 'nobody', 'asks'), madeUp('elections.elections_index', 'zz', 'nobody')]) {
        assert.equal(why(key), null, key);
    }
});

test('every text of a group counts when the code adds the id, also an id that no file names', () => {
    // Components/Geodata/GeodataFlagQueue.vue: t(`c_map_health.nature.${id}`), and the id comes from the server.
    assert.notEqual(why(`c_map_health.nature.${ID}`), null);
    assert.equal(why(`c_map_health.${ID}`), null, 'only the group is open, not the whole namespace');
});

test('the exceptions are few, exist and say why', () => {
    assert.ok(KEPT.size <= 3, 'the list of kept dead texts only gets shorter');
    for (const [key, file] of KEPT) {
        assert.ok(KEYS.has(key), `${key} is gone: remove its row`);
        assert.ok(read(file).includes(key.slice(key.indexOf('.') + 1)), `${file} does not name ${key}: remove the text and its row`);
    }
    const spaces = readdirSync(new URL('../../resources/js/i18n/locales/en/', import.meta.url)).map((f) => f.replace('.json', ''));
    for (const [ns, reason] of WHOLE) {
        assert.ok(spaces.includes(ns), ns);
        assert.ok(reason.length > 20, ns);
    }
});
