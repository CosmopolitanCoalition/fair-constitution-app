/**
 * Lane GF1: a flow definition. One JSON file per flow in resources/flows/<id>.json. The server
 * reads the same files (App\Services\Flows\FlowRegistry) and checks them with the same rules
 * (App\Services\Flows\FlowValidator); the linter tests run both.
 *
 * ============================================================================================
 * CONTRACT FOR FLOW AUTHORS (one contract for every flow, the first start included)
 * ============================================================================================
 * The file:
 *   id          kebab-case, the file name without .json
 *   version     a whole number from 1. Raise it when a step id changes meaning; a run keeps the
 *               version it started on.
 *   title       a key of the flow's catalogue: the page title
 *   catalogue   the English catalogue of the flow's words: resources/js/i18n/locales/en/<catalogue>.json.
 *               Every key in the file is a key of this catalogue. The file holds keys, never English.
 *   screens     where `own` screens live: "flows" (resources/js/Pages/Flows/screens) or
 *               "first-start" (resources/js/Pages/FirstStart/steps)
 *   runs        "flow_runs" (the default and the only table: lane GF7 moved the first start into it)
 *   holders     who holds a run: "person" (a signed-in person), "box" (the box before any account;
 *               such a flow names a host, and its run belongs to the one device that started it:
 *               App\Services\Flows\BoxClaim)
 *   host        optional (lane GF7): the server side of a flow that needs more than the engine gives
 *               (App\Services\Flows\FlowHost, a key of FlowHosts::MAP): who holds the run of a
 *               request, the variant of a new run, the `server` steps, the page a finished run opens.
 *   presentation  optional (lane GF7): the look of the flow page. "welcome": the first-start look
 *               (a hero step, two sound buttons kept in the run under extra answer "sound", the
 *               opening tap of an `overlay` step, the orb with its light). Absent: the plain look.
 *   listed      optional (lane GF7): false for a flow the box opens itself (the first start). It has
 *               no card on the Learn by doing page: no learn, minutes or group, no launch cards and no offer.
 *   audience    who the flow is for: "anyone", "person", or role ids (R-01 ...). Launch points read it.
 *   space       the space it belongs to: personal | household | organization | community | all
 *   variants    optional: the variants of the flow (the first start: box | owner | person)
 *   facts       the facts a condition may read (facts.<name>)
 *   extra_answers  answers kept outside the steps (the first start: "sound")
 *   modes       the run modes it supports: "real", and "practice" (lane GF2): the same acts through
 *               the same gates in a rehearsal that saves nothing (App\Services\Flows\Practice\Rehearsal).
 *               The linter refuses practice for a flow whose form has an effect a rehearsal cannot
 *               hold (Practice\RehearsalScan).
 *   practice    the practice scenario id: resources/flows/scenarios/<id>.json (Practice\Scenarios:
 *               cast, world, scripted moves of the others; sample names only), or null. A move may
 *               carry `label`: a key of the flow's catalogue that says what the sample person did
 *               ("{by} voted yes."); the act screen shows it (lane GF4).
 *   launch      the places that open it (lane GF4, App\Services\Flows\FlowLaunch): a list of
 *               { surface, label, subject?, mode?, show? }. surface: the dotted name of a place on a
 *               page (me.tasks.empty); label: a key; subject: the kind of the page's subject the
 *               card passes (vote, case); mode: "practice" shows the practice button only;
 *               show: "may-act" shows the card only while the person may do the act now.
 *               show: "first" shows the card until the person finished the flow once.
 *   learn       (lane GF4) a key: one line on what the person learns. Required on a listed flow.
 *   minutes     (lane GF4) the minutes it takes, 1 to 120. Required on a listed flow.
 *   group       (lane GF4) its group on the Learn by doing page: voter | legislator | judge |
 *               board | everyone (a key group_<group> of c_flow_launch). Required on a listed flow.
 *   spoken_names  optional (lane F29-W1): names a person may say for the flow ("vote", "chamber vote"),
 *               beside its title and the words of its id. Lower case words.
 *   keywords    optional (lane GF13): at most 8 short lower-case words the finder also reads
 *               (App\Services\Flows\Find\FlowFind). The spoken path does not read them.
 *   starter     optional (lane GF13): true for a guide most people start with. The Learn by doing
 *               page leads with these for a person with no role and no open work.
 *   done        optional: the page the finished flow opens (a path on this box; default /)
 *   offer       optional (lane GF8): when the box offers the guide to a person, a list of
 *               { role | work | empty, reason } (flows/offers.js). reason: a key of the catalogue.
 *   steps       in flow order
 *
 * A step:
 *   id          kebab-case, unique in the flow; the key of its answer
 *   kind        choice | info | input | own | act | check
 *   screen      own: the component file name in the `screens` folder. Other kinds use the built-in
 *               screen of the kind and need no screen.
 *   chapter     the progress label: key ch_<chapter>
 *   say         the caption key: the assistant says it, the caption shows it
 *   title, lede the heading keys of a built-in screen
 *   variants    the variants that show the step (absent: every variant)
 *   when        the branch condition (resources/js/flows/condition.js). False: the step is skipped.
 *   valid       the condition for Next (absent: always)
 *   optional    true: "Skip for now" shows. A skip goes on without the step's `valid` rule.
 *   source      the source note of the step: { article, line, clause? }. article: an article (II) or section
 *               (II.2) of the founding text. line: the key of one plain line of the flow's catalogue.
 *               clause: one clause heading of that section, or a list of them (resources/flows/founding/text.txt).
 *               With the setting on, the words of the section (or of the named clauses) show under the line.
 *               Shown as a small "Why" disclosure, and said on the word "why", only when the setting
 *               flows.founding_citations is on. Written only where the code's rule matches the text.
 *   cite        the citations it shows (App\Services\Flows\FlowCitations): "law:<law id>" (one law,
 *               while in force), "law:<kind>" (the laws in force of that kind in the run's place,
 *               subject jurisdiction:<id>), "setting:<key>" (the value in force of one amendable setting in
 *               the run's place, with its default; the keys are FlowCitations::SETTINGS), "founding:<II | II.2>" (the article number and name only,
 *               shown only when the setting flows.founding_citations is on; off by default)
 *   closes      the setup steps it closes (SetupClosure vocabulary), a list
 *   handsFree   true: the step may run with no screen (speech only). Never on a step that files a form.
 *   private     true (work row W-0971), on a choice or an act step: the answer is given in confidence
 *               (a juror's vote). By voice it is heard as a sealed turn and said back in a private turn;
 *               the card of the act names the act and not the answer.
 *   choice:     options [{ value, label, desc? }], many: true for more than one
 *   input:      fields [{ name, type: text|textarea|number|date|time, label, required?, max? }]
 *               time: a time of day, kept as HH:MM (24 hours); the page shows a native time picker
 *   info:       read: { service } a read-only service whose words the step shows and says
 *   act:        act: { form: "F-XXX-000" } or { service: "<allow-listed id>" }, label: the key of the
 *               act button's words ("Cast my vote"; required, lane GF4),
 *               payload: { key: ref | [ref, ref, ...] } (refs into answers/facts; a list takes the
 *               first ref that holds a value), fixed: { key: value },
 *               values: { key: { "option-value": "form_value" } } (a kebab-case option value filed in
 *               the spelling the form takes),
 *               sealed: [key, ...] (lane GF3-B) payload keys the step's own `screen` sends with the
 *               act request (flow.act({ key: value })); the run never keeps them (a ballot's rankings)
 *   own:        may also read: { service } like an info step (lane GF3-B)
 *   own:        server: true: the host of the flow makes the answer real and says what the run keeps
 *               (FlowHost::stepAnswer), and gives the lists the step shows (flow.data()).
 *               ownButtons: true: the screen has its own go-on button, marked data-fs-next. That
 *               button hides in the stage and the Next of the page presses it; the screen calls
 *               flow.next() when it is done.
 *               hero: true: the wide opening look (presentation "welcome").
 *               next: a key: the words of Next on this step.
 *               overlay: true: the screen lies over the page until the person begins (flow.begin());
 *               it is never a position. planned: true: not built yet; never shown.
 *   own:        spoken (lane F29-W1, required): how the step runs with no screen.
 *               "screen": it needs a screen; the spoken runner says so and opens the flow on the paired
 *               screen. Or a spoken contract id (App\Services\Flows\Spoken\SpokenScreens::MAP): the
 *               server side of the screen says the step and reads the spoken answer (Spoken\SpokenScreen).
 *   check:      questions [{ id, q, options [{ value, label }], answer }], pass (share right, default 1).
 *               Graded on the server; the page never gets `answer`. A finished practice run records
 *               the completion (flow_completions). It grants nothing (no training, no role).
 * ============================================================================================
 */
import { check, refs } from './condition.js';
import { offerFaults } from './offers.js';

export const KINDS = Object.freeze(['choice', 'info', 'input', 'own', 'act', 'check']);
export const MAX_QUESTIONS = 10;
export const CITE = /^(law:([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|[a-z_]+)|setting:([a-z_]+)|founding:([IVX]+(\.\d{1,2})?))$/;
export const HOLDERS = Object.freeze(['person', 'box']);
export const MODES = Object.freeze(['real', 'practice']);
export const SCREEN_DIRS = Object.freeze({
    flows: 'resources/js/Pages/Flows/screens',
    'first-start': 'resources/js/Pages/FirstStart/steps',
});
export const RUN_TABLES = Object.freeze(['flow_runs']);
/** The hosts of the flows: the keys of App\Services\Flows\FlowHosts::MAP. */
export const HOSTS = Object.freeze(['first-start']);
export const PRESENTATIONS = Object.freeze(['welcome']);
export const FIELD_TYPES = Object.freeze(['text', 'textarea', 'number', 'date', 'time']);
export const ID = /^[a-z][a-z0-9-]{0,39}$/;
const KEY = /^[a-z0-9_]+$/;
const ROLE = /^R-\d{2}$/;
/** Work row W-0856: the role ids App\Services\RoleService::derive can give (RoleService::derivableRoles).
 *  tests/js/flowEngine.test.mjs reads RoleService.php and holds the two lists equal. */
export const ROLES = Object.freeze(Array.from({ length: 31 }, (_, i) => 'R-' + String(i + 1).padStart(2, '0')));
const AUDIENCE = ['anyone', 'person', 'box'];
const FORM = /^F-[A-Z]{3}-\d{3}$/;

/**
 * The faults of a definition, as sentences. Empty: the definition is sound.
 * env: { catalogue: {key: text} | null, screens: Set of component names | null,
 *        forms: Set of form ids with a handler | null, services: { id: { writes } } | null,
 *        file: the file name | null, spoken: Set of spoken contract ids | null }
 * A null part of env is not checked (the page checks shape only; the linter passes them all).
 */
export function validate(def, env = {}) {
    const out = [];
    const fault = (m) => out.push((def?.id || env.file || 'flow') + ': ' + m);
    if (!def || typeof def !== 'object' || Array.isArray(def)) return ['flow: a definition is an object.'];
    const cat = env.catalogue || null;
    const key = (k, where) => {
        if (k === undefined || k === null) return;
        if (typeof k !== 'string' || !KEY.test(k)) { fault(where + ': "' + k + '" is not a key.'); return; }
        if (cat && cat[k] === undefined) fault(where + ': key ' + def.catalogue + '.' + k + ' is not in the English catalogue.');
    };

    if (typeof def.id !== 'string' || !ID.test(def.id)) fault('id must be kebab-case.');
    if (env.file && env.file !== def.id + '.json') fault('the file name must be ' + def.id + '.json.');
    if (!Number.isInteger(def.version) || def.version < 1) fault('version must be a whole number from 1.');
    if (typeof def.catalogue !== 'string' || !/^c_[a-z0-9_]+$/.test(def.catalogue)) fault('catalogue must name a c_ catalogue.');
    key(def.title, 'title');
    if (!def.title) fault('title is required.');
    if (!(def.screens in SCREEN_DIRS)) fault('screens must be one of ' + Object.keys(SCREEN_DIRS).join(', ') + '.');
    if (def.runs !== undefined && !RUN_TABLES.includes(def.runs)) fault('runs must be one of ' + RUN_TABLES.join(', ') + '.');
    const list = (v) => Array.isArray(v) && v.every((x) => typeof x === 'string' && x !== '');
    if (!list(def.holders) || !def.holders.length || def.holders.some((h) => !HOLDERS.includes(h))) fault('holders must list person and/or box.');
    if (def.host !== undefined && !HOSTS.includes(def.host)) fault('host must be one of ' + HOSTS.join(', ') + '.');
    if (list(def.holders) && def.holders.includes('box') && def.host === undefined) fault('a flow the box may hold needs a host (the host says when a guest may run it).');
    if (def.presentation !== undefined && !PRESENTATIONS.includes(def.presentation)) fault('presentation must be one of ' + PRESENTATIONS.join(', ') + '.');
    if (def.listed !== undefined && typeof def.listed !== 'boolean') fault('listed is true or false.');
    if (!list(def.audience) || !def.audience.length || def.audience.some((a) => !AUDIENCE.includes(a) && !ROLE.test(a))) fault('audience must list anyone, person, box or role ids.');
    if (list(def.audience)) for (const a of def.audience) if (ROLE.test(a) && !ROLES.includes(a)) fault('audience: ' + a + ' is not a role RoleService derives.');
    if (typeof def.space !== 'string' || def.space === '') fault('space is required.');
    if (def.variants !== undefined && !list(def.variants)) fault('variants must be a list of names.');
    if (!list(def.facts ?? [])) fault('facts must be a list of names.');
    if (!list(def.extra_answers ?? [])) fault('extra_answers must be a list of names.');
    if (!list(def.modes) || !def.modes.includes('real') || def.modes.some((m) => !MODES.includes(m))) fault('modes must list real (and practice for a flow that may be practised).');
    if (def.practice !== null && def.practice !== undefined && typeof def.practice !== 'string') fault('practice is a scenario id or null.');
    if (!Array.isArray(def.launch ?? [])) fault('launch is a list.');
    else launchFaults(def, fault, key);
    if (def.listed === false && Array.isArray(def.launch) && def.launch.length) fault('a flow that is not listed has no launch cards.');
    if (def.listed === false && def.offer !== undefined) fault('a flow that is not listed has no offer.');
    if (def.listed !== false) {
        if (!def.learn) fault('learn is required: the key of one line on what the person learns.');
        key(def.learn, 'learn');
        if (!Number.isInteger(def.minutes) || def.minutes < 1 || def.minutes > 120) fault('minutes is a whole number from 1 to 120.');
        if (typeof def.group !== 'string' || !ID.test(def.group)) fault('group is required: a kebab-case group name (voter, legislator, judge, board, everyone).');
    }
    if (def.spoken_names !== undefined && (!list(def.spoken_names) || def.spoken_names.some((n) => !/^[a-z0-9]+( [a-z0-9]+){0,5}$/.test(n)))) fault('spoken_names is a list of short names in lower case words.');
    // Lane GF13: the finder's own words for the flow, and the guides most people start with.
    if (def.keywords !== undefined && (!list(def.keywords) || def.keywords.length > 8 || def.keywords.some((n) => !/^[a-z0-9]+( [a-z0-9]+){0,3}$/.test(n)))) fault('keywords is a list of at most 8 short words in lower case.');
    if (def.starter !== undefined && typeof def.starter !== 'boolean') fault('starter is true or false.');
    else if (def.starter === true && (def.listed === false || !(Array.isArray(def.modes) && def.modes.includes('practice')))) fault('a starter guide is listed and may be practised.');
    if (def.offer !== undefined) {
        if (!Array.isArray(def.offer)) fault('offer is a list of rules.');
        else def.offer.forEach((r, i) => {
            for (const m of offerFaults(r)) fault('offer ' + (i + 1) + ': ' + m);
            if (r && typeof r.role === 'string' && ROLE.test(r.role) && !ROLES.includes(r.role)) fault('offer ' + (i + 1) + ': ' + r.role + ' is not a role RoleService derives.');
            if (r && typeof r === 'object') key(r.reason, 'offer ' + (i + 1) + ' reason');
        });
        if ((def.runs ?? 'flow_runs') !== 'flow_runs') fault('offer is for a flow of the flow page.');
    }
    if (def.id === 'offers') fault('id offers is the address of the offer list.');
    if (def.done !== undefined && (typeof def.done !== 'string' || !def.done.startsWith('/') || def.done.startsWith('//'))) fault('done is a path on this box.');
    if (!Array.isArray(def.steps) || def.steps.length === 0) { fault('steps must be a non-empty list.'); return out; }

    const ids = new Set();
    const before = new Set(def.extra_answers || []);
    const facts = new Set(def.facts || []);
    const allIds = new Set(def.steps.map((s) => s?.id));
    const byId = new Map(def.steps.map((s) => [s?.id, s]));
    const flowVariants = def.variants || null;
    // A ref to a step of the flow that is not before this one names the real fault.
    const later = (m) => {
        const hit = /answers\.([a-z0-9-]+)/.exec(m);
        return hit && allIds.has(hit[1]) ? m.replace('names no known answer', 'reads the answer of a step that is not before it') : m;
    };

    for (const s of def.steps) {
        const w = 'step ' + (s?.id ?? '?');
        if (!s || typeof s !== 'object') { fault(w + ': a step is an object.'); continue; }
        if (typeof s.id !== 'string' || !ID.test(s.id)) fault(w + ': id must be kebab-case.');
        if (ids.has(s.id)) fault(w + ': the id is used twice.');
        ids.add(s.id);
        if (!KINDS.includes(s.kind)) fault(w + ': kind must be one of ' + KINDS.join(', ') + '.');
        if (s.kind === 'own') {
            if (typeof s.screen !== 'string' || s.screen === '') fault(w + ': an own step names its screen.');
            else if (env.screens && !env.screens.has(s.screen)) fault(w + ': screen ' + s.screen + ' is not in ' + SCREEN_DIRS[def.screens] + '.');
        } else if (s.screen !== undefined && env.screens && !env.screens.has(s.screen)) {
            fault(w + ': screen ' + s.screen + ' is not in ' + SCREEN_DIRS[def.screens] + '.');
        }
        // Lane F29-W1: an own step of a flow on the flow page says how it runs with no screen.
        if (s.kind === 'own' && !s.overlay) {
            if (s.spoken === undefined) fault(w + ': an own step names its spoken form (spoken): a spoken contract, or "screen" when it needs a screen.');
            else if (typeof s.spoken !== 'string' || (s.spoken !== 'screen' && env.spoken && !env.spoken.has(s.spoken))) fault(w + ': spoken ' + s.spoken + ' is not a spoken contract, and is not "screen".');
        } else if (s.spoken !== undefined && s.kind !== 'own') fault(w + ': spoken is for an own step.');
        if (s.server && def.host === undefined) fault(w + ': a server step needs a host that serves it (the first start: a class in FirstStart::HANDLERS).');
        if (s.chapter !== undefined) key('ch_' + s.chapter, w + ' chapter');
        if (!s.overlay && !s.planned && !s.say) fault(w + ': a shown step needs its caption key (say).');
        key(s.say, w + ' say');
        key(s.title, w + ' title');
        key(s.lede, w + ' lede');
        key(s.next, w + ' next');
        if (['choice', 'info', 'input', 'act', 'check'].includes(s.kind) && !s.title) fault(w + ': a built-in screen needs its title key.');
        if (s.variants !== undefined) {
            if (!flowVariants) fault(w + ': variants need the variants of the flow (unreachable).');
            else if (!list(s.variants)) fault(w + ': variants must be a list.');
            else if (flowVariants && !s.variants.some((v) => flowVariants.includes(v))) fault(w + ': no variant of the flow shows it (unreachable).');
            else if (flowVariants) s.variants.filter((v) => !flowVariants.includes(v)).forEach((v) => fault(w + ': variant ' + v + ' is not a variant of the flow.'));
        }
        // when reads the answers of earlier steps only (and the facts). valid may read its own answer too.
        const knownWhen = { answers: new Set(before), facts };
        const knownValid = { answers: new Set([...before, s.id]), facts };
        if (s.when !== undefined) {
            check(s.when, knownWhen, w + ' when').forEach((m) => fault(later(m)));
            if (s.when === false) fault(w + ': when is false (unreachable).');
            for (const r of refs(s.when)) {
                const [, head, field] = r.split('.');
                const target = byId.get(head);
                if (target?.kind === 'choice' && field === 'value' && Array.isArray(target.options)) {
                    const values = new Set(target.options.map((o) => o.value));
                    const lits = literalsFor(s.when, r);
                    lits.filter((v) => !values.has(v)).forEach((v) => fault(w + ': when compares ' + r + ' with "' + v + '", which is no option of step ' + head + '.'));
                }
            }
        }
        if (s.valid !== undefined) check(s.valid, knownValid, w + ' valid').forEach(fault);
        if (s.cite !== undefined && !Array.isArray(s.cite)) fault(w + ': cite is a list of citation ids.');
        else (s.cite || []).forEach((c) => { if (typeof c !== 'string' || !CITE.test(c)) fault(w + ': cite ' + c + ' is not law:<id>, law:<kind>, setting:<key> or founding:<article>.'); });
        if (s.source !== undefined) {
            const src = s.source;
            if (!src || typeof src !== 'object' || Array.isArray(src) || Object.keys(src).some((k) => !['article', 'line', 'clause'].includes(k))
                || typeof src.article !== 'string' || typeof src.line !== 'string') fault(w + ': source is { article, line }.');
            else {
                if (!SOURCE_ARTICLE.test(src.article)) fault(w + ': source ' + src.article + ' names no article or section of the founding text.');
                const clauses = src.clause === undefined ? [] : (Array.isArray(src.clause) ? src.clause : [src.clause]);
                if (src.clause !== undefined && (!clauses.length || clauses.some((c) => typeof c !== 'string' || !c))) fault(w + ': source clause is one clause heading or a list of them.');
                key(src.line, w + ' source line');
            }
        }
        if (s.closes !== undefined && !list(s.closes)) fault(w + ': closes is a list of setup step ids.');

        if (s.kind === 'choice') {
            if (!Array.isArray(s.options) || s.options.length < 2) fault(w + ': a choice has two or more options.');
            else {
                const vals = new Set();
                for (const o of s.options) {
                    if (!o || typeof o.value !== 'string' || !ID.test(o.value)) fault(w + ': an option value is kebab-case text.');
                    else if (vals.has(o.value)) fault(w + ': option ' + o.value + ' is used twice.');
                    vals.add(o?.value);
                    key(o?.label, w + ' option label');
                    if (!o?.label) fault(w + ': an option needs its label key.');
                    key(o?.desc, w + ' option desc');
                }
            }
        }
        if (s.kind === 'input') {
            if (!Array.isArray(s.fields) || s.fields.length === 0) fault(w + ': an input step has fields.');
            else {
                const names = new Set();
                for (const f of s.fields) {
                    if (!f || typeof f.name !== 'string' || !/^[a-z][a-z0-9_]{0,39}$/.test(f.name)) fault(w + ': a field name is snake_case.');
                    else if (names.has(f.name)) fault(w + ': field ' + f.name + ' is used twice.');
                    names.add(f?.name);
                    if (!FIELD_TYPES.includes(f?.type)) fault(w + ': field type must be one of ' + FIELD_TYPES.join(', ') + '.');
                    if (!f?.label) fault(w + ': a field needs its label key.');
                    key(f?.label, w + ' field label');
                    if (f?.max !== undefined && (!Number.isInteger(f.max) || f.max < 1)) fault(w + ': max is a whole number.');
                }
            }
        }
        if ((s.kind === 'info' || s.kind === 'own') && s.read !== undefined) {
            const svc = s.read?.service;
            if (typeof svc !== 'string') fault(w + ': read names a service.');
            else if (env.services && !env.services[svc]) fault(w + ': service ' + svc + ' is not on the allow-list.');
            else if (env.services && env.services[svc].writes) fault(w + ': an info step reads; service ' + svc + ' writes.');
        }
        if (s.kind === 'act') {
            const a = s.act;
            if (!a || typeof a !== 'object') fault(w + ': an act step names its act.');
            else {
                const hasForm = typeof a.form === 'string';
                const hasService = typeof a.service === 'string';
                if (hasForm === hasService) fault(w + ': an act names one form or one service.');
                if (!a.label) fault(w + ': an act names its button words (act.label, a key).');
                else key(a.label, w + ' act label');
                if (hasForm && !FORM.test(a.form)) fault(w + ': form ' + a.form + ' is not a form id.');
                if (hasForm && env.forms && !env.forms.has(a.form)) fault(w + ': form ' + a.form + ' has no handler in the engine.');
                if (hasService && env.services && !env.services[a.service]) fault(w + ': service ' + a.service + ' is not on the allow-list.');
                if (hasService && env.services?.[a.service] && !env.services[a.service].writes) fault(w + ': an act writes; service ' + a.service + ' only reads (use an info step).');
                if (a.payload !== undefined) {
                    if (!a.payload || typeof a.payload !== 'object' || Array.isArray(a.payload)) fault(w + ': payload is a map of refs.');
                    else for (const [k, r] of Object.entries(a.payload)) {
                        // One ref, or a list of two or more refs where the first that holds a value counts.
                        if (r && typeof r === 'object' && (!Array.isArray(r) || r.length < 2)) { fault(w + ' payload ' + k + ': a list of refs holds two or more refs.'); continue }
                        for (const one of Array.isArray(r) ? r : [r]) check({ set: one }, knownWhen, w + ' payload ' + k).forEach((m) => fault(later(m)));
                    }
                }
                if (a.fixed !== undefined && (!a.fixed || typeof a.fixed !== 'object' || Array.isArray(a.fixed))) fault(w + ': fixed is a map of values.');
                // values: { payload key: { option value: the value the form takes } }.
                if (a.values !== undefined) {
                    if (!a.values || typeof a.values !== 'object' || Array.isArray(a.values)) fault(w + ': values is a map of payload keys.');
                    else for (const [k, m] of Object.entries(a.values)) {
                        if (!Object.prototype.hasOwnProperty.call(a.payload || {}, k)) fault(w + ' values ' + k + ': names a payload key.');
                        if (!m || typeof m !== 'object' || Array.isArray(m) || Object.keys(m).length === 0
                            || Object.entries(m).some(([o, v]) => typeof v !== 'string' || v === '' || !ID.test(o))) fault(w + ' values ' + k + ': maps a kebab-case option value to a text value.');
                    }
                }
                if (a.sealed !== undefined) {
                    const taken = new Set([...Object.keys(a.payload || {}), ...Object.keys(a.fixed || {})]);
                    if (!Array.isArray(a.sealed) || a.sealed.length === 0 || a.sealed.some((k) => typeof k !== 'string' || !/^[a-z][a-z0-9_]{0,39}$/.test(k))) fault(w + ': sealed is a list of payload key names.');
                    else if (a.sealed.some((k) => taken.has(k))) fault(w + ': a sealed key is not also a payload or fixed key.');
                    if (!s.screen) fault(w + ': a sealed act names the screen that sends its values.');
                    if (s.handsFree) fault(w + ': a sealed act ends on a screen; it is never hands-free.');
                }
                if (s.handsFree && hasForm) fault(w + ': a step that files a form is never hands-free; it ends on a screen.');
            }
        }
        if (s.kind === 'check') {
            const qs = s.questions;
            if (!Array.isArray(qs) || qs.length === 0 || qs.length > MAX_QUESTIONS) fault(w + ': a check step has 1 to ' + MAX_QUESTIONS + ' questions.');
            else {
                const qids = new Set();
                for (const q of qs) {
                    const qw = w + ' question ' + (q?.id ?? '?');
                    if (!q || typeof q.id !== 'string' || !ID.test(q.id)) fault(qw + ': id must be kebab-case.');
                    else if (qids.has(q.id)) fault(qw + ': the id is used twice.');
                    qids.add(q?.id);
                    if (!q?.q) fault(qw + ': a question needs its text key (q).');
                    key(q?.q, qw + ' q');
                    if (!Array.isArray(q?.options) || q.options.length < 2) { fault(qw + ': a question has two or more options.'); continue; }
                    const vals = [];
                    for (const o of q.options) {
                        if (!o || typeof o.value !== 'string' || !ID.test(o.value) || vals.includes(o.value)) fault(qw + ': an option value is kebab-case text, used once.');
                        vals.push(o?.value);
                        if (!o?.label) fault(qw + ': an option needs its label key.');
                        key(o?.label, qw + ' option label');
                    }
                    // The page gets the definition without `answer` (FlowRegistry::forPage): check it only when present.
                    if (q.answer !== undefined && !vals.includes(q.answer)) fault(qw + ': answer must be one of its option values.');
                }
            }
            if (s.pass !== undefined && !(typeof s.pass === 'number' && s.pass > 0 && s.pass <= 1)) fault(w + ': pass is the share of right answers needed, above 0 and at most 1.');
            if (s.handsFree) fault(w + ': a check step ends on a screen; it is never hands-free.');
        }
        if (s.handsFree !== undefined && typeof s.handsFree !== 'boolean') fault(w + ': handsFree is true or false.');
        if (s.private !== undefined && !(typeof s.private === 'boolean' && ['choice', 'act'].includes(s.kind))) fault(w + ': private is true or false, on a choice or an act step.');
        before.add(s.id);
    }
    return out;
}

/** Lane D1: the article (II) or section (II.2) a source note names. The server checks that it exists. */
const SOURCE_ARTICLE = /^[IVX]+(\.\d{1,2})?$/;

/** Lane GF4: the launch entries { surface, label, subject?, mode?, show? }. */
export const SURFACE = /^[a-z][a-z0-9-]*(\.[a-z0-9-]+)*$/;
function launchFaults(def, fault, key) {
    const seen = new Set();
    def.launch.forEach((l, i) => {
        const w = 'launch ' + (i + 1);
        if (!l || typeof l !== 'object' || Array.isArray(l)) { fault(w + ': a launch entry is an object.'); return; }
        if (typeof l.surface !== 'string' || !SURFACE.test(l.surface)) fault(w + ': surface is a dotted name (me.tasks.empty).');
        else if (seen.has(l.surface)) fault(w + ': surface ' + l.surface + ' is used twice.');
        seen.add(l.surface);
        if (!l.label) fault(w + ': a launch entry needs its label key.');
        key(l.label, w + ' label');
        if (l.subject !== undefined && (typeof l.subject !== 'string' || !/^[a-z][a-z0-9_-]{0,39}$/.test(l.subject))) fault(w + ': subject is the kind of the subject (vote, case).');
        if (l.mode !== undefined && !(MODES.includes(l.mode) && (def.modes || []).includes(l.mode))) fault(w + ': mode is a mode of the flow.');
        if (l.show !== undefined && !['always', 'may-act', 'first'].includes(l.show)) fault(w + ': show is always, may-act or first.');
    });
}

/** The literal values a condition compares a ref with (eq, ne, in). */
function literalsFor(cond, ref) {
    const out = [];
    const walk = (c) => {
        if (!c || typeof c !== 'object') return;
        const [op] = Object.keys(c);
        const arg = c[op];
        if ((op === 'eq' || op === 'ne') && arg?.[0] === ref) out.push(arg[1]);
        else if (op === 'in' && arg?.[0] === ref && Array.isArray(arg[1])) out.push(...arg[1]);
        else if (op === 'all' || op === 'any') (arg || []).forEach(walk);
        else if (op === 'not') walk(arg);
    };
    walk(cond);
    return out;
}

/** The steps of a definition as the path functions read them. */
export function stepsOf(def) {
    return Array.isArray(def?.steps) ? def.steps : [];
}
