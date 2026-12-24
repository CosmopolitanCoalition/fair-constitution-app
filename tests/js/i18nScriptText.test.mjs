// Wave R, lane page-raw. The script half of the raw text scan: English written in script code or in
// a template expression, shown to a person, without a catalogue key. tests/js/i18nRawScan.test.mjs
// holds the plain template text and the static attributes.
//
// A failure names the file, the line and the text. Give the text a key in the catalogue of its page
// and read it with t('ns.key'). In a module without useI18n use say() of lib/say.js.
// An ALLOW entry needs a reason, and an entry that no longer matches fails too.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { jsRoot, scanAll, scanSource, sourceFiles } from './support/scriptText.mjs';

const KEYBOARD = /^(Escape|Home|End|Enter|Backspace|Space)$/;

const ALLOW = [
    // -- not a sentence of a language ------------------------------------------------------------
    { file: /./, text: KEYBOARD, why: 'the name of a key in a keyboard event' },
    { file: /./, text: /^HTTP \{\}$/, why: 'an HTTP status code, the same in every language' },
    { file: /./, text: /^\{\} UTC$/, why: 'the time zone code' },
    { file: /./, text: /^docker (compose|info)\b|^python -m |^powershell -/, why: 'a command to copy' },
    { file: /./, text: /geoboundaries\.org|leafletjs\.com/, why: 'the credit line of the map data or of the map library' },
    { file: /./, text: /^name@example\.org$/, why: 'an example address' },
    { file: /^Components\/Organizations\/CoDetScale\.vue$/, text: /max\(1, round\(/, why: 'a formula' },
    { file: /^Components\/Setup\/ImportBackupPanel\.vue$/, text: /^Accept$/, why: 'the name of a request header' },
    { file: /^lib\/roomBroadcast\.js$/, text: /^setInterval/, why: 'the source of a worker' },
    { file: /^lib\/screenLayouts\.js$/, text: /^1 \/ span 2$/, why: 'a grid position' },
    { file: /^Pages\/Personal\/Security\.vue$/, text: /^openid email profile$/, why: 'the scopes of a sign-in request' },
    { file: /^Pages\/(Personal\/Security|Flows\/screens\/SetupConnect|Pay\/Button)\.vue$/, text: /^(Microsoft|Google|Twitch|Slack|Yahoo|Cloudflare|Stripe)$/, why: 'the name of a company' },
    { file: /^Pages\/Setup\/Step1_Constants\.vue$/, text: /^Civic Value Unit$/, why: 'the starting value of a stored field, which the person changes' },
    { file: /^registry\/media\.js$/, why: 'generated language list; the menus show languageName() (pinned below)' },
    { file: /^Pages\/(FirstStart\/steps\/Welcome|Personal\/Sound|Civic\/MyRecord)\.vue$/, text: /^(Bienvenidos|Bienvenue|Karibu|Willkommen|Witamy|Welcome|English|Deutsch|Italiano|Nederlands|Polski|Svenska|Dansk|Suomi|.*zh-Hans.*)$/, why: 'a language in its own words' },

    // -- compared, sent or caught, never shown ---------------------------------------------------
    { file: /^flows\/(condition|definition|flowText|offers)\.js$/, why: 'the checker of the flow files; its report goes to a developer' },
    { file: /^flows\/flowView\.js$/, text: /^(Choice|Info|Input)$/, why: 'the names of step components' },
    { file: /^Components\/Jarvis\/CallCard\.vue$/, text: /^(in a call|on hold)$/, why: 'state codes; the words come from the state keys' },
    { file: /^lib\/toolkitRequests\.js$/, why: 'column headings recognised in a file of the person' },
    { file: /^Pages\/System\/Translations\.vue$/, text: /^(placeholder mismatch|laravel token mismatch|key not in the English namespace)$/, why: 'reason codes of the server, compared' },
    { file: /^composables\/(useNearestBox|useRoomParticipants)\.js$/, why: 'errors that the caller catches; the page shows its own words' },
    { file: /^(firstStart\/sound\.js|Pages\/Device\/Pair\.vue|Pages\/Flows\/screens\/(BoxSoundCheck|BoxVoicePick)\.vue)$/, text: /^no (sound|voice|code)$/, why: 'an error that is caught; the page shows its own words' },
    { file: /^Pages\/Elections\/ElectionDetail\.vue$/, text: /^Boundary unavailable$/, why: 'an error that is caught; the page shows its own words' },
    { file: /^lib\/(deviceIdentity|districtShapes|qrCode)\.js$/, why: 'errors for a developer who calls the module wrongly' },
    { file: /^lib\/supportReport\.js$/, why: 'the body of a report for the English issue list' },
    { file: /^Pages\/Support\/Report\.vue$/, text: /^Report$/, why: 'the title of a report for the English issue list' },
    { file: /^registry\/journeys\.js$/, text: /^(Legislative session|Court hearing|Board meeting|Group meeting|Referendum town hall|Committee hearing)$/, why: 'the room list of a journey is counted, never shown' },
    { file: /^registry\/surfaces\.js$/, text: /^The page registry has no page named/, why: 'an error for a developer who writes a wrong id' },
    { file: /^registry\/coverage\.js$/, text: /^Lane 5 /, why: 'a note for developers' },

    // -- the English beside a key that is built at run time --------------------------------------
    { file: /^registry\/referenceLabels\.generated\.js$/, why: 'generated; the defaults of c_references.*, whose completeness has its own test' },
    { file: /^registry\/roleExplorer\.js$/, text: /^(Enter the live chamber|Browse committee rooms|Browse live courtrooms|Browse session records)$/, why: 'the defaults of c_explore.link.*' },
    { file: /^Components\/Arrival\/ArrivalHub\.vue$/, text: /^(\{\}(Hint|Action)|(return|account)(Title|Hint))$/, why: 'the end of a key' },
    { file: /^Pages\/Economy\/Home\.vue$/, text: /^Hint$/, why: 'the end of a key' },
    { file: /^Pages\/Civic\/RoleExplorer\.vue$/, text: /^\.description$/, why: 'the end of a key' },
    { file: /^Components\/Civic\/Room\/roomPresentation\.js$/, why: 'the defaults of c_rooms.zone.*' },
    { file: /^Components\/Civic\/Room\/LiveRoom\.vue$/, text: /^(Voice isn’t available from this node right now\.|This needs an account\.)$/, why: 'the defaults of c_rooms errors, by code' },
    { file: /^Components\/Geodata\/GeodataPullPanel\.vue$/, text: /^(Enumerate|Boundaries|Rasters|Resolve|Attribution|Finalize|Scan)$/, why: 'the defaults of the phase keys' },
    { file: /^Components\/Operator\/hostNavigation\.js$/, why: 'the defaults of c_host.nav.*' },
    { file: /^Components\/SetupStepper\.vue$/, why: 'the defaults of c_shell_components.setup_stepper.step_*' },
    { file: /^Components\/ShellV2\/DevAssume\.vue$/, why: 'the defaults of c_shell_components.dev_assume.role_*' },
    { file: /^Pages\/Executive\/Departments\.vue$/, text: /^(Chief Executive|Treasury|Defense|State|Justice)$/, why: 'the defaults of c_references.department.kind_*' },
    { file: /^Pages\/Legislature\/Index\.vue$/, text: /^(Planet|Country|State \/ Province|County|Municipality|Township|Neighborhood)$/, why: 'the defaults of c_legislature_workspace.index.adm_*' },
    { file: /^Pages\/Operator\/NodeProfile\.vue$/, why: 'the defaults of the kit keys' },
    { file: /^Pages\/System\/Clocks\.vue$/, why: 'the defaults of c_system.clocks.family_*' },
    { file: /^lib\/broadcastScenes\.js$/, text: /^(Speaker|Everyone|Screen share)$/, why: 'the defaults of c_personal.bsc_default_*' },
    { file: /^lib\/emptyValue\.js$/, text: /^None$/, why: 'the default of c_plainwords.none' },

    // -- shown by a developer build only ---------------------------------------------------------
    { file: /^Pages\/Dev\//, why: 'routes of a developer build (routes/web.php registers them for local use only)' },
];

/* The English catalogue by text, to accept { label: 'Text' } whose key ends in the same property. */
const byText = new Map();
const keys = new Set();
(function load() {
    const add = (obj, prefix) => {
        for (const [k, v] of Object.entries(obj)) {
            const key = prefix ? `${prefix}.${k}` : k;
            if (v && typeof v === 'object') { add(v, key); continue; }
            keys.add(key);
            const text = String(v).replace(/\s+/g, ' ');
            if (!byText.has(text)) byText.set(text, []);
            byText.get(text).push(key);
        }
    };
    const dir = path.join(jsRoot, 'i18n/locales/en');
    for (const f of readdirSync(dir)) if (f.endsWith('.json')) add(JSON.parse(readFileSync(path.join(dir, f), 'utf8')), f.replace('.json', ''));
    add(JSON.parse(readFileSync(path.join(jsRoot, 'i18n/en.json'), 'utf8')), '');
}());

/* The registry files hold the English of a key that is built from the id of the entry, so any key with
   that text will do there. */
const isDefaultOfAKey = (x) => (x.rel.startsWith('registry/') ? byText.has(x.text) : Boolean(x.prop) && (byText.get(x.text) ?? [])
    .some((k) => k.endsWith('.' + x.prop) || k.endsWith('_' + x.prop) || k.includes('.' + x.prop + '.')));

const found = scanAll();

test('every English text in script code goes through the catalogue', () => {
    const bad = found.filter((x) => !isDefaultOfAKey(x) && !ALLOW.some((a) => a.file.test(x.rel) && (!a.text || a.text.test(x.text.trim()))));
    assert.deepEqual(bad.map((x) => `${x.rel}:${x.line} ${x.text.slice(0, 120)}`), []);
});

test('no allowance outlives its text, and each one gives its reason', () => {
    const idle = ALLOW.filter((a) => !a.why || !found.some((x) => a.file.test(x.rel) && (!a.text || a.text.test(x.text.trim()))));
    assert.deepEqual(idle.map((a) => `${a.file} ${a.text ?? ''}`), []);
});

test('the scan finds raw text and leaves keyed text alone', () => {
    const texts = (rel, src) => scanSource(rel, src).map((x) => x.text);
    assert.deepEqual(texts('a.js', "export const f = () => { error.value = 'Could not save the page.'; };"), ['Could not save the page.']);
    assert.deepEqual(texts('a.js', "const e = new Error(`Save failed (${r.status})`);"), ['Save failed ({})']);
    assert.deepEqual(texts('a.vue', "<script setup>\nconst a = 1;\n</script>\n<template><p>{{ ok ? 'Saved now' : t('c_x.y', 'Not saved') }}</p></template>"), ['Saved now']);
    assert.deepEqual(texts('a.vue', "<template><i :title=\"`Seat ${n}`\"></i></template>"), ['Seat {}']);
    assert.deepEqual(texts('a.js', "t('c_x.y', 'Not saved'); say('c_x.z', 'Try again now'); console.warn('Not for a person');"), []);
    assert.deepEqual(texts('a.js', "const x = { k: 'c_x.y', en: 'Not saved' }; if (s === 'Not saved') go();"), []);
});

test('a function that only shares a short name with the translation call is read as code', () => {
    const texts = (src) => scanSource('a.js', src).map((x) => x.text);
    // copy() puts text on the clipboard, msg() and T() are not translation calls of this app.
    assert.deepEqual(texts("copy('server_id', 'Not saved yet');"), ['Not saved yet']);
    assert.deepEqual(texts("msg('warn', 'Not saved yet'); T('warn', 'Try again now');"), ['Not saved yet', 'Try again now']);
    assert.deepEqual(texts("text('not_saved', 'Not saved yet'); tx('again', 'Try again now');"), []);
});

/* A plural made by adding an English letter, or a word chosen by `n === 1` without a key. */
const HAND_PLURAL = /(?:[=!]==?|>)\s*1\s*\?\s*(?:''|'e?s'|'ies'|'y')\s*:/;

test('no page builds a plural by adding a letter', () => {
    const bad = [];
    for (const rel of sourceFiles()) {
        readFileSync(path.join(jsRoot, rel), 'utf8').split('\n').forEach((line, i) => {
            if (HAND_PLURAL.test(line)) bad.push(`${rel}:${i + 1} ${line.trim().slice(0, 120)}`);
        });
    }
    assert.deepEqual(bad, [], "use a plural key: t('ns.key', { n }, n) with 'one | many'");
    assert.match("n === 1 ? '' : 's'", HAND_PLURAL);
    assert.match("n > 1 ? 's' : ''", HAND_PLURAL);
});

/* A text chosen by `n === 1` between two keys. A language with more than two plural forms gets the
   wrong form for some numbers. The 12 places that put a chosen WORD beside a number are plural keys
   now (review of wave R). The list below is what is left: whole sentences, right for a language
   with two forms. A new place fails here: write one plural key, t('ns.key_n', { n }, n). A place
   that becomes a plural key leaves the list. */
const PICK = /([\w.?()[\]]+)\s*(?:[=!]==?|>|<=)\s*1\s*\?\s*(?:t|text|tx|say)\(\s*'([^']+)'(?:[^?:]|:(?!\s*(?:t|text|tx|say)\())*?:\s*(?:t|text|tx|say)\(\s*'([^']+)'/g;
/* The first folder is written with a colon. tests/Feature/NavRoleGateParityTest.php counts a page as
   mounted by a tests/js file when the file holds its path, and this list mounts nothing. */
const PICK_LEFT = {
    'Components:BackgroundJobsWidget.vue': ['c_shell_components.background_jobs_widget.count_one'],
    'Components:Demo/DemoDisplayBands.vue': ['c_demo.demo_label_chamber_one'],
    'Components:Geodata/GeodataPullPanel.vue': ['c_shell_components.geodata_pull_panel.hold_retries_after_one', 'c_shell_components.geodata_pull_panel.idle_between_other'],
    'Components:Geodata/ScanDetectorBars.vue': ['c_shell_components.scan_detector_bars.flag_one'],
    'Components:Messages/RoomsList.vue': ['places.messages.just_you'],
    'Components:SchemaUpdateBanner.vue': ['c_shell_components.schema_update_banner.pending_one'],
    'Components:Shell/DevPersonaSwitcher.vue': ['c_shell_components.dev_persona_switcher.count_one'],
    'Components:ShellV2/LearnFlyout.vue': ['c_learn.ui.also_part_one'],
    'Pages:Civic/PrivateRoom.vue': ['c_civic.private_room.just_you'],
    'Pages:Elections/Results.vue': ['c_elections.results.write_in_note_one'],
    'Pages:Invite/Landing.vue': ['c_front.landing.member_one'],
    'Pages:Jurisdictions/Show.vue': ['c_jurisdictions.show.orphans_one', 'c_jurisdictions.show.flags_one', 'c_jurisdictions.show.ack_one'],
    'Pages:Operator/Home.vue': ['active_operator_one', 'coaffected_peer_one'],
    'lib:carGlance.js': ['c_personal.cgl_unread_one'],
};
/* The same shape where 1 is a code or a different sentence, not a count of things. */
const PICK_NOT_A_COUNT = {
    'Components:FirstStart/WhereStep.vue': ['c_firststart.where_geo_denied'],          // error code of the browser
    'Pages:Civic/Residency.vue': ['c_app.location_denied', 'c_app.location_denied'],     // error code of the browser
    'Pages:System/AppPermissions.vue': ['c_app.location_denied'],                       // error code of the browser
    'Pages:Jurisdictions/Show.vue': ['c_jurisdictions.show.hover_parent'],              // a depth in the tree
    'Components:Frame/AccountNotice.vue': ['c_frame.notice_needs_more'],                // the count in the text is n - 1
    'Pages:Elections/ElectionDetail.vue': ['c_institutions.election_detail.seats_across', 'c_institutions.election_detail.finalist_across'], // one race or several: two labels
};

test('no new text is chosen by n === 1 between two keys', () => {
    const seen = {};
    for (const rel of sourceFiles()) {
        if (rel.startsWith('Pages/Dev/')) continue;
        for (const m of readFileSync(path.join(jsRoot, rel), 'utf8').matchAll(PICK)) (seen[rel.replace('/', ':')] ??= []).push(m[2]);
    }
    const expected = {};
    for (const list of [PICK_LEFT, PICK_NOT_A_COUNT]) for (const [rel, ks] of Object.entries(list)) (expected[rel] ??= []).push(...ks);
    const sorted = (o) => Object.fromEntries(Object.keys(o).sort().map((k) => [k, [...o[k]].sort()]));
    assert.deepEqual(sorted(seen), sorted(expected), "use one plural key: t('ns.key_n', { n }, n) with 'one | many'");
    assert.equal(Object.values(PICK_LEFT).flat().length, 18);
    const hit = [..."n === 1 ? t('a.one', { n }) : t('a.many', { n })".matchAll(PICK)];
    assert.equal(hit[0]?.[2], 'a.one');
});

test('the plural keys of the review hold one whole sentence for each form', () => {
    for (const key of ['c_operator_pages.sim_console.over_bound_n', 'c_operator_pages.sim_console.seat_gap_n',
        'c_legislature_workspace.session_console.due_banner_n', 'c_legislature_workspace.show.district_maps_n',
        'c_institutions.org_detail.job_applications_n', 'c_civic.home.page_title_count_n',
        'c_setup_components.review_issues_section.rows_n']) {
        assert.ok(keys.has(key), key);
        const forms = byText.size && [...byText.entries()].find(([, ks]) => ks.includes(key))[0].split(' | ');
        assert.equal(forms.length, 2, key);
    }
    const typeB = readFileSync(path.join(jsRoot, 'Pages', 'Legislature', 'TypeBDistricts.vue'), 'utf8');
    assert.doesNotMatch(typeB, /type_b_districts\.(seat|seats|cut|cuts|jurisdiction|jurisdictions)'/);
    assert.equal(typeB.match(/c_legislature_pages\.districts\.seats_n'/g)?.length, 3);
});

test('the video menus name each language in the language of the reader', () => {
    const player = readFileSync(path.join(jsRoot, 'Components/Media/MultiTrackVideoPlayer.vue'), 'utf8');
    assert.doesNotMatch(player, /\{\{\s*\w+\.name\s*\}\}/);
    assert.equal(player.match(/\{\{ nameOf\(t\) \}\}/g)?.length, 2);
    assert.match(readFileSync(path.join(jsRoot, 'Pages/Learn/VideoManager.vue'), 'utf8'), /languageName\(l\.code, locale, l\.name\)/);
});

test('languageName reads the language of the reader and falls back to the given name', async () => {
    const { languageName } = await import('../../resources/js/lib/messageLanguage.js');
    assert.equal(languageName('de', 'fr'), 'allemand');
    assert.equal(languageName('qqq', 'en', 'Own name'), 'Own name');
    assert.equal(languageName('qqq', 'en'), 'qqq');
});

test('say() gives English before the app starts, then the words of the reader', async () => {
    const { say, setTranslator } = await import('../../resources/js/lib/say.js');
    assert.equal(say('c_x.y', 'Saved {n} files', { n: 3 }), 'Saved 3 files');
    const calls = [];
    setTranslator((...a) => { calls.push(a); return 'words'; });
    assert.equal(say('c_x.y', 'Saved'), 'words');
    assert.equal(calls[0][0], 'c_x.y');
    setTranslator(null);
});

test('every key that say() and the new page words read is in the English catalogue', () => {
    const missing = [];
    for (const rel of sourceFiles()) {
        const src = readFileSync(path.join(jsRoot, rel), 'utf8');
        for (const m of src.matchAll(/\bsay\(\s*'([a-z_]+\.[\w.-]+)'|'(c_pagewords\.[\w.-]+)'/g)) {
            const key = m[1] ?? m[2];
            if (!/[._]$/.test(key) && !keys.has(key)) missing.push(`${rel} ${key}`);
        }
    }
    assert.deepEqual(missing, []);
});
