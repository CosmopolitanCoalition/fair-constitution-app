// The guides walk (row W-1110): the real app (resources/js/app.js) in a real browser with no node behind it.
//
// startFakeNode() starts Vite with the app's own plugins and answers the few requests the guides, the first
// start and the frame make: the page of a flow, its API over the server's own path rules (flows/engine.js),
// and the pages of the main menu. Nothing is saved, no database, no PHP, no network.
//
//   GET /flows/<id>?at=<step>   the flow page, opened at one step with the answers of a practice walk that shows it
//   GET /first-start?variant=   the first start as the box, the owner or a later person sees it
//   GET <a page of the menu>    the real page component with the props menuPages.mjs gives it
//
// `node tests/browser/harness/fakeNode.mjs` serves it on GUIDES_PORT (default 5199) for a look by hand.
import { readFileSync, readdirSync } from 'node:fs';
import { fileURLToPath, pathToFileURL } from 'node:url';
import os from 'node:os';
import path from 'node:path';
import { createServer } from 'vite';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import * as engine from '../../../resources/js/flows/engine.js';
import { menuPage } from './menuPages.mjs';

const ROOT = fileURLToPath(new URL('../../../', import.meta.url));
const json = (rel) => JSON.parse(readFileSync(path.join(ROOT, rel), 'utf8'));

export const FLOW_IDS = readdirSync(path.join(ROOT, 'resources/flows')).filter((f) => f.endsWith('.json')).map((f) => f.slice(0, -5)).sort();
export const defOf = (id) => json('resources/flows/' + id + '.json');

/** English as scripts/i18n/bundle_locales.mjs bundles it: the root words with every catalogue on top. */
export function englishBundle() {
    const dir = path.join(ROOT, 'resources/js/i18n');
    const out = json('resources/js/i18n/en.json');
    for (const f of readdirSync(path.join(dir, 'locales/en'))) {
        if (f.endsWith('.json')) out[f.slice(0, -5)] = json('resources/js/i18n/locales/en/' + f);
    }
    return out;
}

/* A value of a walk that names a read ("read.pick.items.0.id") becomes a plain sample text. */
const plain = (v) => (Array.isArray(v) ? v.map(plain) : v && typeof v === 'object' ? Object.fromEntries(Object.entries(v).map(([k, x]) => [k, plain(x)]))
    : typeof v === 'string' && v.startsWith('read.') ? 'Sample name' : v);

/* The first start has its own answers (tests/js/firstStartPageWalk.test.mjs holds the same shapes). */
const FIRST_START = {
    language: { locale: 'en' }, look: { theme: 'dark', contrast: 'normal' }, size: { text: 'normal' }, assistant: { mode: 'voice' }, voice: { voice: null, tempo: 1 },
    start: { choice: 'new' }, who: { user_id: 'u1', name: 'Sample person', box_name: 'Sample box', sign_in: 'pair' }, home: { member: 'live', household: 'Sample home', just_you: true },
    uses: { uses: ['household', 'business', 'community'], steps: ['people', 'reach', 'organization', 'community'], kits: [], from_main: [], skipped: false },
    where: { label: 'Sample place', mode: 'place' }, places: { places: [], residency: 'none', skipped: false },
};

/** The runs that together show every step of a flow: [{ step, variant, answers }]. */
export function stopsOf(def) {
    const out = [];
    const walks = def.host === 'first-start'
        ? def.variants.flatMap((variant) => ['new', 'join', 'restore'].map((choice) => ({ variant, answers: { ...FIRST_START, start: { choice } } })))
        : (json('resources/flows/scenarios/' + def.practice + '.json').prove || [{}]).map((w) => ({ variant: w.variant ?? null, answers: plain(w.answers || {}) }));
    for (const s of def.steps) {
        if (s.overlay || s.planned) continue;
        const walk = walks.find((w) => engine.isShown(s, w.answers, { mode: 'practice', variant: w.variant, signed_in: true, subject: { named: true } }));
        // A step no practice walk shows (it is for a real run only) is opened as it is.
        out.push({ step: s.id, kind: s.kind, screen: s.screen || null, variant: walk?.variant ?? null, answers: (walk || walks[0]).answers, onPath: Boolean(walk) });
    }
    return out;
}

/* What a step reads. One generous answer holds the parts every read screen looks for. */
function readOf(def, id) {
    const s = def.steps.find((x) => x.id === id) || {};
    if (def.host === 'first-start') return FIRST_START_DATA[id] || {};
    const say = { key: s.say || s.title }, title = { key: s.title };
    const names = ['Sample name of the first one', 'Sample name of the second one, with more words'];
    const people = names.map((name, i) => ({ id: 'c' + (i + 1), candidate_id: 'c' + (i + 1), name, text: name, first: 1, share: 50, line: title, lines: [say], keep: {} }));
    return {
        status: 'read', words: 'Sample words of this step.', lines: [say, title], items: people, open: true, may_act: true, service: 'google', name: 'Sample',
        race_id: 'r1', race: { id: 'r1', name: 'Sample race', seats: 2, open: true }, races: people, candidates: people, seats: 2, quota: 10, people,
        records: [{ about: 'proof', type: 'TXT', host: '_box.example.com', value: 'proof-text-that-is-long-enough-to-wrap-on-a-narrow-screen-0123456789', short: '_box' }],
        links: [], services: [{ id: 'google', name: 'Google', made: false, page: '/connections/services/google/setup', console: 'https://example.com/', help: '/help/setup/google', video: null }],
        console: 'https://example.com/', help: '/help/setup/google', video: null, digits: '123456', voices: [], rooms: [], boxes: people, link: 'https://box.example.com/i/abcdefgh', url: 'https://box.example.com/i/abcdefgh',
    };
}
const FIRST_START_DATA = {
    language: { locales: [['en', 'English'], ['fr', 'Français'], ['de', 'Deutsch'], ['es', 'Español'], ['ar', 'العربية'], ['zh-CN', '简体中文']].map(([code, name]) => ({ code, name })), current: 'en' },
    voice: { voices: [], speeds: [{ key: 'slower', tempo: 0.85 }, { key: 'normal', tempo: 1 }], box_voice: '', mine: null },
    accounts: { signed_in: true, list: { owner: { type: 'user', id: 'u1', label: 'Sample person' }, groups: [{ id: 'accounts', items: [{ id: 'google', name: 'Google account', does: 'Calendar and mail.', state: 'open', remind_at: null, href: '/connections/services/google/setup?from=first-start', first: true }] }], counts: { connected: 0, later: 0, no: 0, open: 1 } }, owners: [], whens: ['tonight', 'tomorrow', 'weekend', 'week', 'date'], offer: null, payments: null, model_keys: null, all_services: null, keys_page: null },
    people: { signed_in: true, household: { id: 'h1', name: 'Sample home', members: [], link_invites: [], my_role: 'owner' }, organizations: [], uses: ['household'] },
    community: { places: [], community_on: false, may_switch: true, open: [] },
};

const factsOf = (run) => ({ mode: run.mode, variant: run.variant, signed_in: true, subject: { named: true } });

function newRun(def, q) {
    const stops = stopsOf(def);
    const stop = stops.find((s) => s.step === q.get('at')) || stops[0];
    const facts = { mode: 'practice', variant: q.get('variant') || stop.variant, signed_in: true, subject: { named: true } };
    // Opened at a step: the answers before it stand. Opened new (fresh=1): none do. A step can be named "start".
    const fresh = Boolean(q.get('fresh'));
    const answers = fresh ? {} : structuredClone(stop.answers);
    // open=1: the step on screen has no answer yet, as a person first sees it.
    if (q.get('open')) delete answers[stop.step];
    return { id: 'run-1', flow: def.id, version: 1, mode: q.get('mode') || 'practice', subject: '', variant: facts.variant, signed_in: true, pass: 1, finished: false, acts: {},
        at: fresh ? engine.firstStep(def.steps, {}, facts) : stop.step, answers };
}

/** One request of the flow API, over the server's rules (App\Services\Flows\FlowRuns). */
function flowApi(run, def, method, rest, body) {
    const step = (id) => def.steps.find((s) => s.id === id);
    const read = rest.match(/^\/steps\/([a-z0-9-]+)$/)?.[1];
    if (read) return readOf(def, read);
    if (rest === '/answer') run.answers = { ...run.answers, [body.step]: step(body.step)?.kind === 'check' ? { values: body.answer.values, right: 1, of: 1, passed: true, again: [] } : body.answer };
    if (rest === '/next') {
        const next = engine.nextStep(def.steps, body.from, run.answers, factsOf(run));
        if (next) run.at = next; else run.finished = true;
    }
    if (rest === '/back') run.at = engine.prevStep(def.steps, body.from, run.answers, factsOf(run)) || run.at;
    if (rest === '/restart') { run.at = engine.firstStep(def.steps, run.answers, factsOf(run)); run.pass++; run.finished = false; }
    if (rest === '/finish') { run.finished = true; return { next: '/workspace', completion: null, training: [], ...run }; }
    const act = rest.match(/^\/acts\/([a-z0-9-]+)$/)?.[1];
    if (act) {
        run.acts = { ...run.acts, [act]: { status: 'accepted', practice: true, words: 'Done.' } };
        run.answers = { ...run.answers, [act]: { status: 'accepted' } };
        return { act: run.acts[act], again: false, ...run };
    }
    return { ...run };
}

const escape = (s) => s.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');

export async function startFakeNode({ port = Number(process.env.GUIDES_PORT) || 5199 } = {}) {
    const english = JSON.stringify(englishBundle());
    const runs = new Map();
    const pageOf = (url) => {
        const u = new URL(url, 'http://box.test');
        const flow = u.pathname === '/first-start' ? 'first-start' : u.pathname.match(/^\/flows\/([a-z0-9-]+)$/)?.[1];
        const base = { url, version: 'fake', clearHistory: false, encryptHistory: false };
        if (flow && FLOW_IDS.includes(flow)) {
            const def = defOf(flow);
            const run = newRun(def, u.searchParams);
            runs.set(flow, run);
            return { ...base, component: 'Flows/Run', props: { errors: {}, locale: 'en', definition: def, run, signed_in: true, practice_built: true, citations: {}, sources: {}, completion: null, box_name: 'Sample box' } };
        }
        const page = menuPage(url);
        return page ? { ...base, ...page } : null;
    };
    const server = await createServer({
        root: ROOT, configFile: false, logLevel: 'error', appType: 'custom', cacheDir: path.join(os.tmpdir(), 'statecraft-guides-vite'),
        resolve: { alias: { '@': path.join(ROOT, 'resources/js') } },
        server: { port, strictPort: true, host: '127.0.0.1', hmr: false, watch: null, fs: { allow: [ROOT, path.resolve(ROOT, '../../..')] } },
        optimizeDeps: { entries: ['resources/js/app.js', 'resources/js/Pages/Flows/Run.vue'], include: ['@inertiajs/vue3', 'vue', 'axios', 'vue-i18n'] },
        plugins: [tailwindcss(), vue({ template: { transformAssetUrls: false } }), {
            name: 'fake-node',
            configureServer(vite) {
                vite.middlewares.use(async (req, res, next) => {
                    const u = new URL(req.url, 'http://box.test');
                    const send = (body, type = 'application/json', status = 200, head = {}) => { res.writeHead(status, { 'Content-Type': type, ...head }); res.end(typeof body === 'string' ? body : JSON.stringify(body)); };
                    if (u.pathname === '/__stops') return send(FLOW_IDS.flatMap((id) => stopsOf(defOf(id)).map(({ step, kind, screen, variant, onPath }) => ({ flow: id, step, kind, screen, variant, onPath }))));
                    if (/^\/i18n\/[a-zA-Z-]+\.json$/.test(u.pathname)) return send(english);
                    let text = '';
                    if (req.method !== 'GET') for await (const c of req) text += c;
                    const api = u.pathname.match(/^\/api\/flows\/([a-z0-9-]+)(\/.*)?$/);
                    if (api && runs.has(api[1])) {
                        if (api[2] === '/speak') return send({}, 'application/json', 404);
                        return send(flowApi(runs.get(api[1]), defOf(api[1]), req.method, api[2] || '', text ? JSON.parse(text) : {}));
                    }
                    const page = req.method === 'GET' && (req.headers['x-inertia'] || String(req.headers.accept || '').includes('text/html')) ? pageOf(req.url) : null;
                    if (page && req.headers['x-inertia']) return send(page, 'application/json', 200, { 'X-Inertia': 'true', Vary: 'X-Inertia' });
                    if (page) {
                        const shell = `<!DOCTYPE html><html lang="en" dir="ltr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><meta name="csrf-token" content="sample"><title>Statecraft</title>
<script>(function(){var d=document.documentElement,m=localStorage.getItem('cga.deviceMode'),s={phone:'touch',tablet:'touch',car:'touch',desktop:'monitor',tv:'tv'}[m];if(s){d.setAttribute('data-device',m);d.setAttribute('data-screen',s)}})()</script>
<link rel="stylesheet" href="/resources/css/app.css"><script type="module" src="/resources/js/app.js"></script><script type="module" src="/tests/browser/harness/go.mjs"></script></head>
<body><div id="initial-page-loading" role="status">Loading</div><div id="app" data-page="${escape(JSON.stringify(page))}"></div></body></html>`;
                        return send(shell, 'text/html');
                    }
                    if (/^\/(resources|tests\/browser\/harness|node_modules|@|public|app-icons|favicon)/.test(u.pathname) || u.pathname.startsWith('/@fs/')) return next();
                    // Any other request of a page: this box has nothing to say.
                    return send({}, 'application/json', req.method === 'GET' ? 404 : 200);
                });
            },
        }],
    });
    await server.listen();
    return { url: 'http://127.0.0.1:' + port, close: () => server.close() };
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    const s = await startFakeNode();
    console.log('The fake node answers on ' + s.url);
}
