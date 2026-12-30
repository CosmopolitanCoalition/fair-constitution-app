// node --experimental-vm-modules --test tests/js/spokenWordLists.test.mjs
//
// Wave R, lane voice-commands. The words a person SAYS for a command are word lists of a
// catalogue (keys spoken_words_* of c_spoken.json and c_flow.json), read in the language of
// the person by App\Services\Assistant\Voice\CommandWords and App\Services\Flows\Spoken\
// SpokenLexicon. This pin fails when a command word goes back into the code:
//
//   1. every key of c_spoken.json is a word list, and every word list of every English
//      catalogue reads in the list form
//   2. the tool catalog holds no start phrase; every list of start phrases names a tool
//   3. the lists of the guide names and keywords are the ones the guide files give
//   4. every list the code names is in the catalogue, and every list of the catalogue is named
//   5. the files that read the lists hold no command word in a pattern (a ceiling per file
//      for the patterns that are left; lower it when one is moved, never raise it)
//
// DB-free. Reads files only. No translation is made.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';
import { CATALOGUE, withGuideLists } from '../../scripts/i18n/spoken_lists.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (p) => readFileSync(path.join(root, p), 'utf8');
const enDir = path.join(root, 'resources/js/i18n/locales/en');
const PREFIX = 'spoken_words_';
const spoken = JSON.parse(readFileSync(path.join(enDir, path.basename(CATALOGUE)), 'utf8'));
// The lists of the guided flows (SpokenLexicon). Some files read a list of both catalogues.
const flow = JSON.parse(readFileSync(path.join(enDir, 'c_flow.json'), 'utf8'));

/** The reason a list does not read, or null. The same reading as SpokenLexicon::compile and translate_catalog.py word_list_error. */
function listError(text) {
    const entries = String(text).split(';').map((e) => e.trim()).filter(Boolean);
    if (!entries.length) return 'no entry';
    for (const entry of entries) {
        let left = entry;
        if (entry.includes('=')) {
            const at = entry.indexOf('=');
            left = entry.slice(0, at);
            const value = entry.slice(at + 1);
            if (value.includes('=') || !value.trim() || !left.trim() || /[;|=()[\]{}]/.test(value)) return `table row: ${entry}`;
        }
        let closer = null;
        let fill = 0;
        for (let i = 0; i < left.length; i++) {
            const ch = left[i];
            if (ch === '{') {
                const m = /^\{[A-Za-z_]+\}/.exec(left.slice(i));
                if (!m || closer !== null) return `place: ${entry}`;
                i += m[0].length - 1;
                fill++;
            } else if (ch === '(' || ch === '[') {
                if (closer !== null) return `group inside a group: ${entry}`;
                closer = ch === '(' ? ')' : ']';
                fill = 0;
            } else if (ch === ')' || ch === ']') {
                if (closer !== ch || fill === 0) return `group does not close: ${entry}`;
                closer = null;
            } else if (ch === '|') {
                if (closer === null || fill === 0) return `choice: ${entry}`;
                fill = 0;
            } else if (ch === '}') {
                return `place: ${entry}`;
            } else if (ch.trim() !== '') {
                fill++;
            }
        }
        if (closer !== null) return `group does not close: ${entry}`;
        if (!left.replace(/[()[\]|\s]/g, '')) return `no word: ${entry}`;
    }
    return null;
}

test('the list check catches a list that does not read', () => {
    assert.equal(listError('(turn|switch) on [the] {name}; {name} on'), null);
    assert.equal(listError('(a|b)=x; c=y'), null);
    for (const bad of ['', '(a|b', 'a|b', '(a|)', '(a [b])', 'a=', '=x', 'a=b=c', '{na me}', 'a}', '()', 'x; [ ]']) {
        assert.notEqual(listError(bad), null, bad);
    }
});

test('every key of the catalogue of spoken words is a word list, and every English word list reads', () => {
    assert.ok(Object.keys(spoken).length > 300);
    for (const key of Object.keys(spoken)) {
        assert.ok(key.startsWith(PREFIX) && /^[a-z0-9_]+$/.test(key), `c_spoken.json: ${key} is not a word list key`);
    }
    let lists = 0;
    for (const file of readdirSync(enDir).filter((f) => f.endsWith('.json'))) {
        for (const [key, text] of Object.entries(JSON.parse(readFileSync(path.join(enDir, file), 'utf8')))) {
            if (!key.startsWith(PREFIX)) continue;
            lists++;
            assert.equal(typeof text, 'string', `${file}: ${key}`);
            assert.equal(listError(text), null, `${file}: ${key}`);
        }
    }
    assert.ok(lists >= Object.keys(spoken).length + 39);
});

test('the tool catalog holds no start phrase, and every list of start phrases names a tool', () => {
    const src = read('app/Services/Assistant/ToolCatalog.php');
    assert.equal((src.match(/'phrases'\s*=>\s*\[/g) || []).length, 0, 'a start phrase is written in ToolCatalog.php: put it in the list spoken_words_tool_<id> of c_spoken.json');
    assert.match(src, /CommandWords::current\(\)->said\('tool_'\.\$toolId\)/);
    const ids = new Set([...src.matchAll(/\['id' => '([a-z0-9_]+)'/g)].map((m) => m[1]));
    assert.ok(ids.size >= 66);
    const lists = Object.keys(spoken).filter((k) => k.startsWith(`${PREFIX}tool_`));
    assert.ok(lists.length >= 51);
    let phrases = 0;
    for (const key of lists) {
        assert.ok(ids.has(key.slice(`${PREFIX}tool_`.length)), `${key} names no tool`);
        phrases += spoken[key].split(';').filter((e) => e.trim()).length;
    }
    assert.ok(phrases >= 186, `the lists hold ${phrases} start phrases; 186 were moved`);
});

test('the lists of the guide names and keywords are current', () => {
    assert.deepEqual(spoken, withGuideLists(spoken), 'run: node scripts/i18n/spoken_lists.mjs');
    const guides = readdirSync(path.join(root, 'resources/flows')).filter((f) => f.endsWith('.json'));
    for (const file of guides) {
        const def = JSON.parse(read(`resources/flows/${file}`));
        const id = String(def.id ?? file.replace(/\.json$/, '')).replaceAll('-', '_');
        if ((def.spoken_names ?? []).length) assert.ok(`${PREFIX}names_${id}` in spoken, `${file}: no list of names`);
        if ((def.keywords ?? []).length) assert.ok(`${PREFIX}keywords_${id}` in spoken, `${file}: no list of keywords`);
    }
});

// The files that read the lists: [file, the most lines that may still hold a command word in a pattern].
const READERS = [
    ['app/Services/Assistant/ToolCatalog.php', 0],
    ['app/Services/Assistant/SetupGuide.php', 0],
    ['app/Services/Assistant/Voice/CommandWords.php', 2], // the places {name} and {value}
    ['app/Services/Integrations/SpokenConnections.php', 0], // work row W-1108: the answers for a connection that is offered
    ['app/Services/Assistant/VoiceCommands.php', 1], // the mark "re:" at the start of a mail subject
    ['app/Services/Assistant/Voice/RoomVoice.php', 0],
    ['app/Services/Assistant/Voice/CallWindowVoice.php', 0],
    ['app/Services/Assistant/Voice/PersonalRoomVoice.php', 0],
    ['app/Services/Display/SpokenUndo.php', 1], // the answer "Volume N." of a command: an answer text, not a word a person says
    ['app/Services/Flows/Spoken/SpokenAnswers.php', 0],
    ['app/Services/Flows/Find/FlowMatch.php', 1], // the English ending -ing of a guide name: a rule of English grammar, not a word
    // Class 5: the other files that read what a person says.
    ['app/Services/Assistant/Approvals.php', 0],
    ['app/Services/Assistant/TurnRedactor.php', 14], // the English rules of what is never kept: they run in every language, and the lists add to them
    ['app/Services/Assistant/AssistantService.php', 0],
    ['app/Services/Assistant/Brain/BrainRoster.php', 0],
    ['app/Services/Assistant/Brain/BrainSwitch.php', 0],
    ['app/Services/Assistant/CommsTools.php', 0],
    ['app/Services/Assistant/Community/BillStatus.php', 0],
    ['app/Services/Assistant/Community/MeetingAgenda.php', 0],
    ['app/Services/Assistant/Forms/FormTools.php', 1], // the parts of a form id (F-IND-010): a code
    ['app/Services/Assistant/Memories.php', 0],
    ['app/Services/Assistant/Modes/ModeBook.php', 0],
    ['app/Services/Assistant/Modes/ModeVoice.php', 0],
    ['app/Services/Assistant/Network/NetworkTools.php', 0],
    ['app/Services/Assistant/PersonalActs.php', 1], // the range in the label of a device level: written by the box
    ['app/Services/Assistant/ScreenContext.php', 0],
    ['app/Services/Assistant/SpokenRoutines.php', 0],
    ['app/Services/Assistant/SpokenTasks.php', 0],
    ['app/Services/Tasks/SpokenWorkList.php', 0],
    ['app/Services/Assistant/SpokenTexts.php', 0],
    ['app/Services/Assistant/SpokenDrafts.php', 0],
    ['app/Services/Assistant/ThisItem.php', 0],
    ['app/Services/Assistant/Voice/PageVoice.php', 0],
    ['app/Services/Assistant/Voice/PhraseOrder.php', 0],
    ['app/Services/Assistant/Voice/ApprovalWindow.php', 0],
    ['app/Services/Integrations/ConnectGuides.php', 0],
    ['app/Services/Integrations/ConnectGuideDesk.php', 0],
    ['app/Services/Followers/SpokenFollowers.php', 0],
    ['app/Services/Sites/Toolkit/ToolkitTools.php', 0],
    ['app/Services/Assistant/Publish/SocialTools.php', 0], // W-1114
    ['app/Services/Assistant/Voice/SpokenConfirmation.php', 1], // the title of an approval card: written by the box
    ['app/Services/Broadcast/SpokenRepeater.php', 0],
    ['app/Services/Backup/SpokenBackups.php', 0],
    ['app/Services/Atlas/SpokenMapChoice.php', 0],
    ['app/Services/Integrations/SpokenSignups.php', 0], // W-1120: the sign-up credits
    ['app/Services/Organizations/Books/SpokenBooks.php', 0], // W-1120: the open accounts of an organization
    ['app/Services/Devices/ScreenActs.php', 0],
    ['app/Services/Devices/ScreenPages.php', 1], // a line of the page registry file
    ['app/Services/Devices/NamedItems.php', 0],
    ['app/Services/Display/DisplayActs.php', 0],
    ['app/Services/Display/BoxTools.php', 0], // lane display: USB drives and Bluetooth of the display box
    ['app/Services/Display/Launcher.php', 0],
    ['app/Services/Display/ScreenLayouts.php', 2], // web addresses
    ['app/Services/Display/SpokenLayouts.php', 0],
    ['app/Services/Media/ConnectorSpeakerOutput.php', 0],
    ['app/Services/Media/SoundTools.php', 0],
    ['app/Services/Music/MusicRooms.php', 0],
    ['app/Services/Music/MusicTools.php', 0],
    ['app/Services/Music/Playlists.php', 0],
    ['app/Services/Outside/PhoneLine.php', 0],
    ['app/Services/Outside/PhoneAttendant.php', 0], // W-0622: the goodbye of a caller
    ['app/Services/Outside/SpokenPhoneAssistant.php', 0], // W-0622: on and off of the phone assistant
    ['app/Services/Routines/Routines.php', 0],
    ['app/Services/Timers/SpokenTimers.php', 0],
    ['app/Services/Timers/TimerWords.php', 0],
    ['app/Services/Watches/SpokenWatches.php', 0],
    ['app/Services/Admin/Code/SpokenCodeWork.php', 0], // work row W-1111
    ['app/Services/Assistant/Sessions/SpokenAssistants.php', 0], // work row W-1113
    ['app/Services/Watches/WatchSources.php', 0],
    ['app/Services/Watches/WatchWords.php', 0],
    ['app/Services/Workouts/SpokenWorkout.php', 0],
    // Review: the words of a clip, a post, a vote on a question, a goodbye, and the small words that name nothing.
    ['app/Services/Assistant/Content/ContentTools.php', 4], // a page address, and the units and the words "from", "to", "first" that the table clip_time_words gives
    ['app/Services/Assistant/Publish/PublishTools.php', 3], // a page address, and the day names that the table publish_when_words gives
    ['app/Services/Assistant/BallotTools.php', 1], // a part of an engine message
    ['app/Services/Assistant/Memory/KeywordRecall.php', 0],
    ['app/Services/Flows/Find/FlowFind.php', 1], // the English ending -ing, as in FlowMatch
    ['app/Services/Integrations/DeviceActions.php', 0],
    ['app/Services/Assistant/MeetingTools.php', 0],
    ['app/Services/Outside/TwilioVoice.php', 3], // codes of the telephone service
];

// The folders where a person's words are read. A file with a word in a pattern stands above, or here with the reason.
const SPOKEN_DIRS = ['Assistant', 'Display', 'Devices', 'Timers', 'Watches', 'Music', 'Workouts', 'Followers', 'Outside', 'Broadcast', 'Flows/Spoken', 'Flows/Find'];
const OTHER_PATTERNS = {
    'Assistant/Brain/LocalKeepLoaded.php': 1, // endings of a host name
    'Assistant/Forms/FormFields.php': 1, // names of columns
    'Assistant/HostHealth.php': 1, // a line of /proc/meminfo
    'Assistant/Publish/PostDraftShape.php': 1, // the marks around the answer of a model
    'Assistant/ReadContent.php': 2, // the mark of a tool result
    'Assistant/Voice/VoiceLicences.php': 1, // the file name of a voice
    'Assistant/Voice/VoiceConfirm.php': 2, // answer texts of the box, not words a person says
    'Devices/DeviceDisplay.php': 3, // web addresses
    'Devices/Discovery/DeviceDiscovery.php': 1, // web addresses
    'Devices/Discovery/NetworkProbe.php': 2, // a network protocol
    'Display/BoxAccess.php': 1, // names of drives
    'Followers/FollowerCounts.php': 4, // web addresses and codes of a service
    'Outside/EmailChannel.php': 1, // the mark "re:" of a mail subject
    'Outside/TwilioChannel.php': 2, // a telephone address and a code
    'Outside/TwilioSetup.php': 1, // a code
    'Broadcast/StreamTargets.php': 1, // web addresses
};
const CALLS = 'is|name|pair|begins|starts|ends|holds|words|said|part|value|number|table|wordsFor|withoutLead|withoutTail|entries|sentence|owns|isEither|match|matches|after|swap|heldValue|afterSmall|valueEither|canonicalEither|canonical|holdsRaw|rawPart|whole|measures|anyOf';
// Lists whose name the code builds from an id: 'tool_'.$id, the names and keywords of a guide, 'undo_'.$list.
const BUILT = ['tool_', 'names_', 'keywords_', 'undo_', 'box_drive_', 'box_bt_']; // box_drive_ and box_bt_: BoxTools adds the act

/** The lines of a PHP file whose pattern holds a word of two letters or more. A pattern kept in a constant counts too; the address of a page does not. */
function wordPatterns(src) {
    return src.split('\n').filter((line) => {
        if (!/preg_[a-z_]+\(/.test(line) && !/const [A-Z_]+ = '(?![/#^]*\/[a-z])[/~#][^']*[|^(]/.test(line)) return false;
        return [...line.matchAll(/'((?:[^'\\]|\\.)*)'/g)].some(([, lit]) => {
            if (!/^[/~#]/.test(lit)) return false;
            const bare = lit
                .replace(/[/~#][a-zA-Z]*$/, '')
                .replace(/\\[pP]\{[^}]*\}/g, '')
                .replace(/\(\?<[a-z_]+>/g, '(')
                .replace(/\\./g, '')
                .replace(/\[(?:[^\]\\]|\\.)*\]/g, '');
            return /[A-Za-z]{2,}/.test(bare);
        });
    });
}

test('the word pattern scan catches a command word', () => {
    assert.equal(wordPatterns("if (preg_match('/^(open|show) (?<name>.+)$/', $t)) {").length, 1);
    assert.equal(wordPatterns("    private const YES = '/^(yes|yes please|yeah)$/';").length, 1, 'a pattern in a constant');
    assert.equal(wordPatterns("    public const PAGE = '/workspace/posts';").length, 0);
    assert.equal(wordPatterns("    public const PATH = '#^/rooms/committee/[0-9a-f]{8}/?$#i';").length, 0);
    assert.equal(wordPatterns("$t = preg_replace('/[^\\p{L}\\p{M}\\p{N} ]+/u', ' ', $t);").length, 0);
    assert.equal(wordPatterns("private const YES = '/^(yes|sure|ok)$/';").length, 1);
    assert.equal(wordPatterns("if (preg_match('/^[0-9 ]+$/', $t)) {").length, 0);
    assert.equal(wordPatterns("if (preg_match('/^'.$lex->part('undo_action_words').'\\b/u', $t)) {").length, 0);
});

test('every list the code names is in the catalogue, every list of the catalogue is named, and no command word is in a pattern', () => {
    const named = new Set();
    let all = '';
    for (const [file, ceiling] of READERS) {
        const src = read(file);
        all += src;
        for (const m of src.matchAll(new RegExp(`(?:\\$lex|\\$lists|\\$w|lex\\(\\)|lists\\(\\)|CommandWords::current\\(\\))->(?:${CALLS})\\(\\s*'([a-z0-9_]+)'`, 'g'))) named.add(m[1]);
        for (const m of src.matchAll(/->heard\([^,]+,\s*'([a-z0-9_]+)',\s*'([a-z0-9_]+)'\)/g)) { named.add(m[1]); named.add(m[2]); }
        // The lists that fill a place: ->match('task_move', $t, ['day' => 'task_days']).
        for (const line of src.split('\n').filter((l) => /->(match|matches|after)\(|_ = \['this' =>/.test(l))) {
            for (const m of line.matchAll(/\['?[a-z]+' => '([a-z0-9_]+)'|, '[a-z]+' => '([a-z0-9_]+)'/g)) if ((m[1] ?? m[2]).includes('_')) named.add(m[1] ?? m[2]);
        }
        const left = wordPatterns(src);
        assert.ok(left.length <= ceiling, `${file}: ${left.length} lines hold a command word in a pattern (${ceiling} allowed). Put the words in a list of c_spoken.json:\n${left.join('\n')}`);
    }
    assert.ok(named.size >= 300, `the scan read ${named.size} list names`);
    // A name that ends with "_" is the first part of a name the code builds ('thing_'.$way).
    const built = [...BUILT, ...[...named].filter((n) => n.endsWith('_'))];
    for (const list of named) {
        if (list.endsWith('_')) {
            assert.ok(Object.keys(spoken).some((k) => k.startsWith(`${PREFIX}${list}`)), `the code builds list names from ${list}; c_spoken.json holds none`);
            continue;
        }
        assert.ok(`${PREFIX}${list}` in spoken || `${PREFIX}${list}` in flow, `the code names the list ${list}; c_spoken.json and c_flow.json do not hold ${PREFIX}${list}`);
    }
    for (const key of Object.keys(spoken)) {
        const list = key.slice(PREFIX.length);
        if (built.some((b) => list.startsWith(b))) continue;
        assert.ok(all.includes(`'${list}'`), `no code names the list ${list}`);
    }
    // The sentence that takes an act back names a command list of the same name.
    for (const key of Object.keys(spoken).filter((k) => k.startsWith(`${PREFIX}undo_`))) {
        const list = key.slice(`${PREFIX}undo_`.length);
        if (['message_words', 'action_words', 'page_step'].includes(list)) continue;
        assert.ok(`${PREFIX}${list}` in spoken, `${key} has no command list ${list}`);
        assert.equal(spoken[key].split(';').length, 1, `${key} is one sentence`);
    }
});

/** Every PHP file under app/Services/<dir>, as a path from app/Services. */
function phpUnder(dir) {
    return readdirSync(path.join(root, 'app/Services', dir), { withFileTypes: true }).flatMap((e) => (e.isDirectory() ? phpUnder(`${dir}/${e.name}`) : e.name.endsWith('.php') ? [`${dir}/${e.name}`] : []));
}

test('no other file of the folders that read what a person says holds a word in a pattern', () => {
    const known = new Set(READERS.map(([f]) => f.replace('app/Services/', '')));
    for (const file of SPOKEN_DIRS.flatMap(phpUnder)) {
        if (known.has(file)) continue;
        const left = wordPatterns(read(`app/Services/${file}`));
        assert.ok(left.length <= (OTHER_PATTERNS[file] ?? 0), `${file}: a word stands in a pattern. A word a person says goes in a list of c_spoken.json; for anything else name the file in OTHER_PATTERNS with the reason:\n${left.join('\n')}`);
    }
});

test('no reader of spoken words drops the letters or the vowel signs of another script', () => {
    const files = [...new Set([...SPOKEN_DIRS.flatMap(phpUnder).map((f) => `app/Services/${f}`), ...READERS.map(([f]) => f), 'app/Services/Media/ConnectorSpeakerOutput.php'])];
    // Not a sentence of a person: a tool id, the test phrases of the English speech check, and the stored search column of the music library.
    const other = ['Assistant/ReadContent.php', 'Assistant/Voice/SpeechAccuracy.php', 'Music/MusicLibrary.php'].map((f) => `app/Services/${f}`);
    for (const file of files) {
        if (other.includes(file)) continue;
        for (const line of read(file).split('\n')) {
            assert.ok(!(/preg_replace/.test(line) && /strtolower/.test(line) && /\[\^a-z/.test(line)), `${file}: only the letters a to z are kept: ${line.trim()}`);
            assert.ok(!/\[\^\\p\{L\}\\p\{N\}/.test(line), `${file}: \\p{M} is missing, so a vowel sign of Hindi or Thai is dropped: ${line.trim()}`);
            assert.ok(!/str_word_count\(/.test(line), `${file}: str_word_count counts the letters a to z only: ${line.trim()}`);
        }
    }
});

test('the table of the services a person can connect gives each service words of its own', () => {
    const rows = spoken[`${PREFIX}connect_services`].split(';').map((e) => e.trim().split('='));
    const ids = rows.map(([, id]) => id);
    assert.ok(new Set(ids).size > 50);
    assert.equal(new Set(ids).size, ids.length, 'one entry for each service');
    const words = rows.flatMap(([w]) => w.replace(/^\(|\)$/g, '').split('|'));
    assert.equal(new Set(words).size, words.length, 'a word names one service only');
    // One list for each meaning: a service has no second list of names.
    assert.deepEqual(Object.keys(spoken).filter((k) => k.startsWith(`${PREFIX}connect_name_`)), []);
});
