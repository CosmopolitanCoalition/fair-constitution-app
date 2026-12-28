/* The device analyzer of the Community space (lane F29-W2).
 *
 * It reads the Vue templates and the style rules of the community pages and of every component
 * they use, and reports, as data, the things that do not work on one of the screen classes
 * (phone, tablet, tv, desktop, car) or with one of the inputs (touch, mouse, keys, TV remote,
 * screen reader, the spoken assistant). It runs no browser: every check is a rule over the
 * template tree and the style text.
 *
 *   analyze()  ->  { files, pages, faults: [{ cls, kind, file, line, what }], counts: { cls: n } }
 *
 * Fault classes:
 *   pointer_only    a control that needs a pointer: hover handlers with no focus pair, double click,
 *                   drag with no button, a click on an element the keys cannot reach, a part shown
 *                   only on :hover, a hint that lives only in `title`
 *   small_target    a control with no rule that gives it the touch minimum (--target-min / --frame-target)
 *   table_narrow    a table with no stacked form and no scroll wrapper
 *   fixed_size      a px font size, or a fixed width wider than a 360 px screen
 *   unlabeled_field an input, select or textarea with no name
 *   remote_reach    a thing the arrows of a TV remote cannot reach or that breaks the focus order:
 *                   a positive tabindex, a control taken out of the focus order or hidden from it,
 *                   a scrolling box with no stop for the focus
 *   modal           a dialog with no Escape/Back, or no focus trap
 *   unnamed         a control or picture a screen reader and the spoken assistant cannot name
 */
import { existsSync, readFileSync, readdirSync, statSync } from 'node:fs';
import { parse } from '@vue/compiler-sfc';

import { pathToFileURL } from 'node:url';

/* CIVIC_DEVICES_ROOT reads another copy of the repository (for a count of an older commit). */
const ROOT = process.env.CIVIC_DEVICES_ROOT ? pathToFileURL(process.env.CIVIC_DEVICES_ROOT.replace(/[\\/]*$/, '/')) : new URL('../../../', import.meta.url);
const read = (rel) => readFileSync(new URL(rel, ROOT), 'utf8');

export const PAGE_DIRS = ['Civic', 'Legislature', 'Judiciary', 'Elections', 'Executive', 'Organizations'];
/* The map and district pages are outside this lane. */
const PAGE_SKIP = /\/(Districts|TypeBDistricts)\.vue$/;
/* Components outside every space: the map viewers, the frame's own layouts, the guided flows, first start and
   Learn (sibling lanes), the demo console. */
const BASE_SKIP = 'Layouts\\/|Components\\/(Map|MapSources|Geodata|Flows|ShellV2|FirstStart|Demo|Learn)\\/';
/* The Community lane also left out the assistant and the paired displays: they belong to Me and Household. */
const COMPONENT_SKIP = new RegExp('resources\\/js\\/(' + BASE_SKIP.replace(')\\/', '|Jarvis|Assistant|Display)\\/') + ')');
const SPACE_SKIP = new RegExp('resources\\/js\\/(' + BASE_SKIP + ')');
export const SHARED_CSS = ['tokens', 'components', 'components-v2', 'surface', 'device-modes', 'frame', 'civic-devices', 'community', 'community-courts'];
/* The sheets of the four other spaces: the shared ones and the sheets of their own pages. */
const SPACE_CSS = ['tokens', 'components', 'components-v2', 'surface', 'device-modes', 'frame', 'civic-devices', 'settings', 'personal-pages', 'personal-controls', 'node-pages', 'household', 'box-space', 'secret-field'];

/* THE SPACES, as data (lane F29-W3). Each space names its page files (Pages/<name>.vue), the component
   files it leaves out, and its sheets. The pages of a space are those the route map
   (resources/js/lib/spaces.js) puts in it. Pages a sibling lane owns (Flows, FirstStart, Learn) and the
   map, district, geodata and simulation pages are out of every list. */
const P = (dir, names) => names.split(/\s+/).filter(Boolean).map((n) => dir + '/' + n);
export const SPACE_DEFS = {
    community: { dirs: PAGE_DIRS, skip: PAGE_SKIP, componentSkip: COMPONENT_SKIP, sheets: SHARED_CSS, ownSheets: /community|civic-devices/ },
    me: {
        pages: [
            ...P('Personal', `Articles AssistantKeys AssistantTools Audience BrainVoices Calendar ChatLinks ConnectionOffer Connections Consent Contacts ContentBoard
                ContentCuts ContentGlossary ContentProject ContentProjects ContentTranslation CredentialHomes Dashboards DavSync DeckEditor DeckPresent
                DeckPrint EconomyAchievements Home Inbox Jarvis Labels LockedArea MapSettings Media MediaDetails Memory Messages Music MyData
                NodeMail Notes Notifications Notifier OpenProfile Outside OutsideMoney OutsidePosts PaidAds Payments Phone Pipelines PostArchive PostCopies PostFigures Posts ProfileCard Project
                Questions Receptionist Relationships RoutineEditor Routines ScreenPictures Security ServiceSetup Services Settings ShareIn
                Signatures SignupCredits SiteEditor Sites TaskLists Tasks Texts Timers Toolkits Voice VoicePrint Watches WorkList WorkListImport WorkoutExercise WorkoutMode Workouts`),
            'Economy/Wallet', 'Social/Achievements', 'System/AppPermissions', 'Frame/AccountsKeys',
        ],
    },
    household: {
        pages: [
            ...P('Personal', 'AssistantModes AwayRooms Devices DisplayBox DisplayGuest DisplayPicker DisplayScreens FolderShares HomeCutover Household Interfaces JoinApproval Sound StreamIn VoiceSounds'),
            'Device/Car', 'Device/Pair', 'Device/Remote', 'Live/Watch', 'Frame/HouseholdHome',
        ],
    },
    organizations: {
        // Pages/Organizations/** is read with the Community space (lane F29-W2). These are the rest.
        pages: [
            ...P('Economy', 'AgreementDetail Agreements Exchange Home JointLedgers Listing Market OrgSettings RequestDetail ResidentAgreements Work'),
            'Frame/OrganizationsHome',
        ],
    },
    box: {
        // Left out: Setup Step2 (map data), Step3 (districts), Step4 (scale up), Steps/CommunityData (map data),
        // Step5 (the simulation), System/Coverage* (geodata), Dev/* (developer kits), Demo/SimConsole.
        pages: [
            ...P('Node', 'AssistantShared AssistantStart Backups Bundles ChangeLab CodeWork CodingAgent Commands CommunityDormant Controls Data Exposed Health Home Kind KitOff Lab LocalNames MediaWorker MyDevices Parity People PrivateNetwork Reach Signing Update Zone'),
            ...P('Operator', 'Dns Home Identity Mesh Moderation NodeProfile Operations Roles Versioning'),
            ...P('Setup', 'Bootstrap JoinHost ModeFork OperatorSetup PersonalFirstRun Rehearsal RehearsalSheet SetupFlow StageCard Step0_CosmicAddress Step1_Constants Step6_Confirm Steps/ConnectStep Steps/FirstCall Steps/JoinSteps Steps/Stage8'),
            ...P('Personal', 'Boxes Copies Domains ImportTools Machines MeshHealth NetworkGraph NodeCare OwnSync RecordTranslationSettings RunsWhere TwoNodeCheck'),
            'Frame/BoxHome', 'Frame/BoxSetup', 'System/Translations', 'System/TranslationReview', 'Build/Progress', 'Jurisdictions/Federation',
        ],
    },
};
/* THE FLOW SPACE (lane F29-W5). The guided-flow page, its screens, the first-start screens, the Learn page of
   the flows and the flow cards. The two folders are read whole, so a new screen file (a sibling lane's `More…`
   screens included) is covered with no change here. The shared components of the frame (Ui, Frame,
   Community) are read with the spaces that own them. */
SPACE_DEFS.flows = {
    dirs: ['Flows', 'FirstStart'], skip: /^$/, pages: ['Learn/Flows'],
    extra: ['Components/Flows/FlowCard', 'Components/Flows/FlowLaunchCards', 'Components/Flows/FlowOffers', 'Components/Flows/FlowOfferBadge'],
    componentSkip: /resources\/js\/(Layouts\/|Components\/(Map|MapSources|Geodata|ShellV2|Demo|Community|Frame|Ui)\/)/,
    sheets: ['tokens', 'components', 'components-v2', 'surface', 'device-modes', 'frame', 'civic-devices', 'first-start'],
    ownSheets: /civic-devices|first-start/,
};
for (const [id, def] of Object.entries(SPACE_DEFS)) {
    if (id === 'community' || id === 'flows') continue;
    def.componentSkip = SPACE_SKIP;
    def.sheets = SPACE_CSS;
    def.ownSheets = /civic-devices/;
}
export const SPACE_NAMES = Object.keys(SPACE_DEFS);

export const FAULT_CLASSES = ['pointer_only', 'small_target', 'table_narrow', 'fixed_size', 'unlabeled_field', 'remote_reach', 'modal', 'unnamed', 'drag_only', 'hover_hint', 'dense_form'];

function walkDir(rel, out = []) {
    for (const name of readdirSync(new URL(rel, ROOT))) {
        const p = rel + '/' + name;
        if (statSync(new URL(p, ROOT)).isDirectory()) walkDir(p, out);
        else if (name.endsWith('.vue')) out.push(p);
    }
    return out;
}

/** The pages of one space, as paths from the repository root. */
export function spacePages(space = 'community') {
    const def = SPACE_DEFS[space];
    const fromDirs = def.dirs ? def.dirs.flatMap((d) => walkDir('resources/js/Pages/' + d)).filter((p) => !def.skip.test(p)) : [];
    if (def.dirs && !def.pages) return fromDirs.sort();
    return [...fromDirs, ...def.pages.map((p) => 'resources/js/Pages/' + p + '.vue'), ...(def.extra || []).map((p) => 'resources/js/' + p + '.vue')].sort();
}
/** The community pages, as paths from the repository root. */
export const communityPages = () => spacePages('community');

function importsOf(rel, src) {
    const out = [];
    for (const m of src.matchAll(/import\s+[^'"]*?from\s+['"]([^'"]+\.vue)['"]/g)) {
        const spec = m[1];
        const target = spec.startsWith('@/') ? 'resources/js/' + spec.slice(2)
            : new URL(spec, new URL(rel, 'file:///')).pathname.slice(1);
        if (existsSync(new URL(target, ROOT))) out.push(target);
    }
    return out;
}

/** Every file in reach of the pages of a space: the pages and the components they import, to any depth. */
export function spaceFiles(space = 'community') {
    const pages = spacePages(space);
    const skip = SPACE_DEFS[space].componentSkip;
    const seen = new Map();
    const queue = [...pages];
    while (queue.length) {
        const rel = queue.shift();
        if (seen.has(rel) || (skip.test(rel) && !pages.includes(rel))) continue;
        const src = read(rel);
        seen.set(rel, src);
        queue.push(...importsOf(rel, src));
    }
    return { pages, files: seen };
}
export const communityFiles = () => spaceFiles('community');

/* ------------------------------------------------------------------ style */

const stripComments = (css) => css.replace(/\/\*[\s\S]*?\*\//g, (m) => m.replace(/[^\n]/g, ' '));

/** Flat rules of a style text: [{ selector, body, media, line }]. One level of @media / @supports / @layer. */
export function cssRules(css) {
    const text = stripComments(css);
    const out = [];
    const stack = [];
    let i = 0, start = 0;
    const lineAt = (at) => text.slice(0, at).split('\n').length;
    while (i < text.length) {
        const ch = text[i];
        if (ch === '{') {
            const head = text.slice(start, i).trim();
            if (head.startsWith('@') && !head.startsWith('@font-face') && !head.startsWith('@page')) {
                stack.push(head);
                start = i + 1;
            } else {
                const end = text.indexOf('}', i);
                out.push({ selector: head, body: text.slice(i + 1, end), media: stack.join(' '), line: lineAt(start + (text.slice(start, i).length - text.slice(start, i).trimStart().length)) });
                i = end;
                start = end + 1;
            }
        } else if (ch === '}') {
            stack.pop();
            start = i + 1;
        }
        i++;
    }
    return out;
}

const REM = 16;
/** A length in px, or null when the value is not one plain length. */
function px(value) {
    const m = /^\s*(-?[\d.]+)(px|rem|em)\s*$/.exec(value);
    if (!m) return null;
    return m[2] === 'px' ? Number(m[1]) : Number(m[1]) * REM;
}
const decls = (body) => body.split(';').map((d) => {
    const at = d.indexOf(':');
    return at < 0 ? null : [d.slice(0, at).trim().toLowerCase(), d.slice(at + 1).trim()];
}).filter(Boolean);

const TOUCH_MIN = 2.75 * REM; // --target-min in tokens.css
const SIZE_PROPS = ['min-block-size', 'min-height', 'block-size', 'height'];
/* --fs-target is the target of the flow page (first-start.css): 3rem, 3.25rem on a TV, 3.5rem on touch. */
const gives = (value) => /--target-min|--frame-target|--fs-target/.test(value) || (px(value) ?? 0) >= TOUCH_MIN;

/* Split at the top level only: commas or spaces inside ( ) and [ ] stay with their part. */
function splitTop(text, isSep) {
    const out = [];
    let depth = 0, cur = '';
    for (const ch of text) {
        if (ch === '(' || ch === '[') depth++;
        if (ch === ')' || ch === ']') depth--;
        if (depth === 0 && isSep(ch)) { if (cur.trim()) out.push(cur.trim()); cur = ''; } else cur += ch;
    }
    if (cur.trim()) out.push(cur.trim());
    return out;
}
/* The body of the first :is( / :where( of a compound, or null. */
function groupOf(compound) {
    const at = compound.search(/:(is|where)\(/);
    if (at < 0) return null;
    let depth = 0, start = compound.indexOf('(', at);
    for (let i = start; i < compound.length; i++) {
        if (compound[i] === '(') depth++;
        if (compound[i] === ')' && --depth === 0) return { head: compound.slice(0, at), body: compound.slice(start + 1, i) };
    }
    return null;
}
/* The last compound of each selector in a list: what the rule lands on. */
function landing(selector) {
    const out = { classes: new Set(), tags: new Set() };
    for (const one of splitTop(selector, (ch) => ch === ',')) {
        const parts = splitTop(one.replace(/\s*[>+~]\s*/g, ' '), (ch) => /\s/.test(ch));
        const last = parts[parts.length - 1] || '';
        const g = groupOf(last);
        // Classes of the compound itself; :not(...) and :has(...) name other things.
        const own = (g ? g.head + ' ' + g.body : last).replace(/:(not|has)\([^()]*(\([^()]*\)[^()]*)*\)/g, '');
        for (const m of own.matchAll(/\.([\w-]+)/g)) out.classes.add(m[1]);
        const heads = g && !/^[a-z]/.test(last) ? splitTop(g.body, (ch) => ch === ',') : [last];
        for (const h of heads) {
            const m = /^([a-z][a-z0-9]*)/.exec(h);
            if (!m) continue;
            if (m[1] === 'label' && /:has\(\s*>?\s*input/.test(h)) out.tags.add('label:check');
            else if (m[1] === 'input' && /:is\(\[type="?(checkbox|radio)/.test(h)) out.tags.add('input:check');
            else out.tags.add(m[1]);
        }
    }
    return out;
}

/** The classes and tags that a rule gives the touch minimum. */
export function targetSafe(rulesList, space = null) {
    const classes = new Set(), tags = new Set();
    for (const r of rulesList) {
        if (!decls(r.body).some(([p, v]) => SIZE_PROPS.includes(p) && gives(v))) continue;
        const l = landing(r.selector);
        l.classes.forEach((c) => classes.add(c));
        // A tag rule counts when it is scoped to the community page or the touch class, and, when it names
        // the spaces it covers (app-shell--sp-<space>), only in those spaces.
        const marks = [...r.selector.matchAll(/app-shell--sp-([\w-]+)/g)].map((m) => m[1]);
        const inSpace = !space || !marks.length || marks.includes(space) || (space === 'community' && /\.civ-page/.test(r.selector));
        if (/\.civ-page|data-screen|data-device/.test(r.selector) && inSpace) l.tags.forEach((t) => tags.add(t));
    }
    return { classes, tags };
}

/* ------------------------------------------------------------------ template */

const NATIVE_INTERACTIVE = new Set(['a', 'button', 'input', 'select', 'textarea', 'summary', 'label', 'option', 'details', 'form', 'dialog', 'video', 'audio']);
/* Components that draw one native control and pass attributes on to it. */
const CONTROL_COMPONENTS = { Btn: 'button', Link: 'a' };
const SCROLL_WRAPS = /\b(table-wrap|data-table-wrap|civ-scroll|civ-table-wrap)\b/;
const HOVER = ['mouseenter', 'mouseover', 'mouseleave', 'mouseout', 'mousemove'];
const FOCUS = ['focus', 'focusin', 'blur', 'focusout'];
const DRAG = ['dragstart', 'drop', 'dragover', 'dragend', 'dragenter'];
const PRESS = ['pointerdown', 'mousedown', 'touchstart'];
/* Components that draw one field each (a dense form counts them). */
const FIELD_COMPONENTS = new Set(['CheckboxField', 'RadioGroup', 'SecretField', 'ToggleField', 'TimeField', 'ChipToggle']);
/* Elements that group the fields of a form into a section or a step. */
const GROUPS = new Set(['fieldset', 'details', 'section', 'Stepper', 'FrameCard', 'Card']);
const DENSE = 8;

const isEl = (n) => n && n.type === 1;
const prop = (n, name) => n.props.find((p) => (p.type === 6 && p.name === name)
    || (p.type === 7 && p.name === 'bind' && p.arg?.content === name));
const has = (n, name) => !!prop(n, name);
const staticVal = (n, name) => {
    const p = prop(n, name);
    return p && p.type === 6 ? (p.value?.content ?? '') : null;
};
const anyVal = (n, name) => {
    const p = prop(n, name);
    if (!p) return null;
    return p.type === 6 ? (p.value?.content ?? '') : (p.exp?.content ?? '');
};
const on = (n, evt) => n.props.find((p) => p.type === 7 && p.name === 'on' && p.arg?.content === evt);
const onAny = (n, list) => list.some((e) => on(n, e));
const directive = (n, name) => n.props.find((p) => p.type === 7 && p.name === name);
const classText = (n) => (staticVal(n, 'class') ?? '') + ' ' + (n.props.find((p) => p.type === 7 && p.name === 'bind' && p.arg?.content === 'class')?.exp?.content ?? '');
const classList = (n) => (classText(n).match(/[\w-]+/g) || []);

/* Does this node draw words a reader can say? A child component counts, but an icon does not. */
function hasWords(n) {
    if (directive(n, 'text') || directive(n, 'html')) return true;
    for (const c of n.children || []) {
        if (c.type === 2 && c.content.trim()) return true;
        if (c.type === 5 || c.type === 8 || c.type === 12) return true;
        if (isEl(c)) {
            if (c.tag === 'Icon' || c.tag === 'svg' || c.tag === 'img' && !anyVal(c, 'alt')) continue;
            if (staticVal(c, 'aria-hidden') === 'true') continue;
            if (c.tag === 'img' || c.tag === 'slot' || c.tagType === 1 || hasWords(c)) return true;
        }
    }
    return false;
}
const named = (n) => has(n, 'aria-label') || has(n, 'aria-labelledby');

function controlTag(n) {
    if (n.tagType === 0) return NATIVE_INTERACTIVE.has(n.tag) ? n.tag : null;
    if (n.tag === 'component') return null;
    return CONTROL_COMPONENTS[n.tag] || null;
}
const focusable = (n) => {
    const t = controlTag(n);
    if (t === 'a') return n.tag === 'Link' || has(n, 'href');
    if (t === 'video' || t === 'audio') return has(n, 'controls');
    if (t && t !== 'label' && t !== 'option' && t !== 'form' && t !== 'details' && t !== 'dialog') return true;
    const ti = anyVal(n, 'tabindex');
    return ti !== null && ti !== '-1';
};

function analyzeTemplate(rel, descriptor, src, ctx, faults) {
    const ast = descriptor.template?.ast;
    if (!ast) return;
    const script = (descriptor.script?.content || '') + (descriptor.scriptSetup?.content || '');
    // The script libraries the file imports (lib/*.js, composables): a key handler often lives there.
    const libs = [...script.matchAll(/from\s+['"]@\/((?:lib|composables)\/[\w./-]+?)(?:\.js)?['"]/g)]
        .map((m) => 'resources/js/' + m[1] + '.js').filter((f) => existsSync(new URL(f, ROOT))).map(read).join('\n');
    const styleText = descriptor.styles.map((s) => s.content).join('\n');
    const local = targetSafe(cssRules(styleText));
    const safeClass = (c) => ctx.safe.classes.has(c) || local.classes.has(c);
    const safeTag = (t) => ctx.safe.tags.has(t) || local.tags.has(t);
    const add = (cls, kind, n, what) => faults.push({ cls, kind, file: rel, line: n?.loc?.start?.line ?? 0, what });
    const describe = (n) => `<${n.tag}${classText(n).trim() ? ' class="' + classText(n).trim().slice(0, 40) + '"' : ''}>`;

    const visit = (n, anc) => {
        if (!isEl(n)) {
            // v-if / v-for branches hold their own children.
            for (const c of n.children || n.branches || []) visit(c, anc);
            return;
        }
        const tag = n.tag;
        const ctl = controlTag(n);
        const inLabel = anc.some((a) => a.tag === 'label');
        const type = (anyVal(n, 'type') || '').replace(/['"]/g, '');
        const check = tag === 'input' && (type === 'checkbox' || type === 'radio');

        /* ---- pointer only */
        if (on(n, 'dblclick')) add('pointer_only', 'double_click', n, describe(n));
        // An option of a list box that the field above it drives with the arrow keys (aria-activedescendant).
        const listOption = ['option', 'listbox'].includes(staticVal(n, 'role')) && /aria-activedescendant/.test(src);
        if (onAny(n, HOVER) && !onAny(n, FOCUS) && !listOption) add('pointer_only', 'hover_handler', n, describe(n));
        /* ---- drag only: a drag with no button or key that does the same */
        if ((has(n, 'draggable') || onAny(n, DRAG)) && !/data-move|moveUp|moveDown|move\(/.test(src)) add('drag_only', 'drag_no_button', n, describe(n));
        // A press-and-move on a plain element (a scrubber, a slider, a resize grip) with no key handler on it.
        // The file's own key handler on the window or the document is the key alternative.
        const pageKeys = /addEventListener\(\s*['"]keydown['"]/.test(script);
        if (onAny(n, PRESS) && /(pointer|mouse|touch)move/.test(src) && !on(n, 'keydown') && !on(n, 'keyup') && !pageKeys && n.tagType === 0 && !['input', 'button'].includes(tag)) add('drag_only', 'pointer_drag', n, describe(n));
        const click = on(n, 'click');
        if (click && n.tagType === 0 && !NATIVE_INTERACTIVE.has(tag)) {
            const onlyStop = !click.exp?.content && click.modifiers?.some((m) => (m.content || m) === 'stop');
            const backdrop = click.modifiers?.some((m) => (m.content || m) === 'self');
            const keyed = has(n, 'role') && anyVal(n, 'tabindex') !== null && anyVal(n, 'tabindex') !== '-1' && (on(n, 'keydown') || on(n, 'keyup'));
            if (!onlyStop && !backdrop && !keyed && !listOption) add('pointer_only', 'click_not_a_control', n, describe(n));
        }
        /* ---- hover hint: words in `title` that a finger and a remote never see */
        if (has(n, 'title') && (n.tagType === 0 || CONTROL_COMPONENTS[tag]) && tag !== 'iframe' && tag !== 'abbr') {
            // Not a fault when the same words show on the page for every reader: the element's own text.
            const exp = anyVal(n, 'title') || '';
            const inner = src.slice(n.loc.start.offset, n.loc.end.offset);
            // The words count as shown when they stand outside the title itself and outside a visually hidden copy.
            const shownText = inner.replace(/<(span|div)[^>]*class="[^"]*\b(visually-hidden|sr-only)\b[^"]*"[^>]*>[\s\S]*?<\/\1>/g, '').replace(/<[^>]*>/g, ' ');
            const sameWords = exp.length > 2 && shownText.includes(exp);
            // A visually hidden copy reaches a screen reader, not an eye on a touch screen or a TV.
            const hiddenCopy = /class="[^"]*\b(visually-hidden|sr-only)\b/.test(inner);
            if (!sameWords && ((!focusable(n) && !named(n)) || hiddenCopy || (focusable(n) && !hasWords(n)))) add('hover_hint', hiddenCopy ? 'hint_hidden_copy' : focusable(n) ? 'icon_title_only' : 'title_only_hint', n, describe(n));
        }

        /* ---- names */
        if (ctl && ['button', 'a', 'summary'].includes(ctl) && (ctl !== 'a' || focusable(n))) {
            if (!hasWords(n) && !named(n)) add('unnamed', has(n, 'title') ? 'named_by_title_only' : 'control_no_name', n, describe(n));
        }
        if (tag === 'img' && !has(n, 'alt')) add('unnamed', 'img_no_alt', n, describe(n));
        if (tag === 'iframe' && !has(n, 'title')) add('unnamed', 'iframe_no_title', n, describe(n));
        const role = staticVal(n, 'role');
        // A part hidden from a screen reader (its words are beside it) and a switch inside a label with words are named.
        if ((['progress', 'meter'].includes(tag) || ['progressbar', 'meter', 'img', 'slider', 'switch', 'tab', 'button'].includes(role)) && !named(n) && !hasWords(n) && !(has(n, 'id') && /for=/.test(src))
            && staticVal(n, 'aria-hidden') !== 'true' && !inLabel) {
            add('unnamed', 'role_no_name', n, describe(n));
        }

        /* ---- fields */
        if (['input', 'select', 'textarea'].includes(tag) && !['hidden', 'submit', 'button', 'reset'].includes(type)) {
            const inField = anc.some((a) => a.tag === 'Field' || (a.tag === 'template' && a.props.some((p) => p.type === 7 && p.name === 'slot' && p.arg?.content === 'control')));
            // A label names the field when its `for` is the field's id (the same text, static or bound).
            const idText = anyVal(n, 'id');
            const forLabel = idText !== null && idText !== '' && [...src.matchAll(/<label[^>]*?\s:?for="([^"]*)"/g)].some((m) => m[1] === idText);
            ctx.fieldRoutes && ctx.fieldRoutes.push(named(n) ? 'aria' : inLabel ? 'in_label' : forLabel ? 'label_for' : inField && has(n, 'id') ? 'field_slot' : 'none');
            if (!named(n) && !inLabel && !forLabel && !(inField && has(n, 'id'))) add('unlabeled_field', has(n, 'placeholder') ? 'placeholder_only' : 'no_label', n, describe(n));
        }

        /* ---- targets */
        if (ctl && focusable(n) || check || role === 'button') {
            const classes = classList(n);
            if (tag === 'Btn') classes.push('btn');
            let ok = classes.some(safeClass);
            // A check box or a radio button is pressed by its label: the label is the target.
            if (!ok && check) ok = anc.length > 0 && anc[anc.length - 1].tag === 'label' && (safeTag('label:check') || classList(anc[anc.length - 1]).some(safeClass));
            if (!ok && !check) ok = safeTag(ctl || 'button');
            // A link in a line of text is exempt (WCAG 2.5.8 inline exception): a link with no class.
            const inline = ctl === 'a' && classes.length === 0;
            if (!ok && !inline) add('small_target', check ? 'check_small' : 'control_small', n, describe(n));
            // A scoped page style is not in a layer, so it wins over the shared target rule: a small limit there is a fault.
            else if (classes.some((c) => localSmall.classes.has(c)) || localSmall.tags.has(ctl)) add('small_target', 'control_small', n, describe(n) + ' (a scoped rule sets a smaller size)');
        }

        /* ---- dense form */
        if (tag === 'form' || classList(n).some((c) => /^(me-form|settings-card|app-setting-card|setup-form)$/.test(c))) {
            if (!anc.some((a) => a.tag === 'form' || classList(a).some((c) => /^(me-form|settings-card|app-setting-card|setup-form)$/.test(c)))) {
                const buckets = denseBuckets(n);
                const [group, worst] = [...buckets].sort((x, y) => y[1] - x[1])[0] || [null, 0];
                if (worst > DENSE) add('dense_form', 'ungrouped_fields', n, `${describe(n)} ${worst} fields in one group (<${group.tag || 'part'}> line ${group.loc?.start?.line})`);
            }
        }

        /* ---- tables */
        if (tag === 'table') {
            const wrapped = anc.some((a) => SCROLL_WRAPS.test(classText(a)));
            const stacked = /\b(table--stack|civ-table)\b/.test(classText(n)) || !!directive(n, 'stack-table');
            if (!wrapped && !stacked) add('table_narrow', 'no_wrapper', n, describe(n));
        }

        /* ---- remote reach */
        const ti = staticVal(n, 'tabindex');
        if (ti !== null && Number(ti) > 0) add('remote_reach', 'positive_tabindex', n, describe(n));
        // Not a fault when the file moves its own cursor over the controls (a roving focus, the remote's cursor of the on-screen keyboard).
        if (ti === '-1' && (click || ctl === 'button') && !/roving|ArrowDown|ArrowRight|pickInDirection/.test(script)) add('remote_reach', 'control_out_of_order', n, describe(n));
        // A bound `inert` (:inert="cond") holds a part only while another layer lies over it: not a fault.
        if ((ctl && focusable(n)) && anc.some((a) => staticVal(a, 'aria-hidden') === 'true' || staticVal(a, 'inert') !== null)) add('remote_reach', 'control_in_hidden_part', n, describe(n));
        if (n.tagType === 0 && !listOption && !focusable(n) && classList(n).some((c) => ctx.scrollClasses.has(c) || localScroll.has(c)) && anyVal(n, 'tabindex') === null && !ctx.selfFocusScroll.has(classList(n).find((c) => ctx.scrollClasses.has(c) || localScroll.has(c)))) {
            // A box that scrolls by itself: the arrows scroll the page, not the box, unless the focus can stop on it or in it.
            if (!holdsControl(n)) add('remote_reach', 'scroll_box_no_stop', n, describe(n));
        }

        /* ---- modal */
        if (role === 'dialog' || role === 'alertdialog' || has(n, 'aria-modal') || tag === 'dialog') {
            const esc = /Escape|\.esc\b|keydown\.esc/.test(src + libs) || tag === 'dialog';
            const trap = /focusTrap|trapFocus|useFocusTrap|showModal\(|['"]Tab['"]/.test(src) || tag === 'dialog' && /showModal/.test(src);
            if (!esc) add('modal', 'no_escape', n, describe(n));
            if (!trap) add('modal', 'no_focus_trap', n, describe(n));
        }

        /* ---- utility classes that fix a size */
        for (const c of (staticVal(n, 'class') || '').split(/\s+/)) {
            if (/^text-\[\d+(\.\d+)?px\]$/.test(c)) add('fixed_size', 'px_font', n, c);
            const w = /^(?:min-)?w-\[([\d.]+)(px|rem)\]$/.exec(c);
            if (w && (w[2] === 'px' ? Number(w[1]) : Number(w[1]) * REM) > 360) add('fixed_size', 'fixed_width', n, c);
            if (/^(?:min-)?w-(96|\d{3,})$/.test(c)) add('fixed_size', 'fixed_width', n, c);
            if (/^grid-cols-([4-9]|1\d)$/.test(c)) add('fixed_size', 'fixed_columns', n, c);
        }

        const next = [...anc, n];
        for (const c of n.children || []) visit(c, next);
    };
    /* The fields of a form, counted per group (a fieldset, a details, a section, a step). Fields with no group share one count. */
    const denseBuckets = (root) => {
        const buckets = new Map();
        const walk = (n, group) => {
            if (!n) return;
            if (!isEl(n)) { for (const c of n.children || n.branches || []) walk(c, group); return; }
            const t = anyVal(n, 'type') || '';
            const isField = (['input', 'select', 'textarea'].includes(n.tag) && !/hidden|submit|button|reset/.test(t)) || FIELD_COMPONENTS.has(n.tag);
            if (isField) { buckets.set(group, (buckets.get(group) || 0) + 1); return; }
            // A part drawn on demand (v-if, v-else, v-show: a step, a "more" part) is a group of its own.
            const step = n !== root && (GROUPS.has(n.tag) || n.tag === 'form' || directive(n, 'show') || directive(n, 'if') || directive(n, 'else-if') || directive(n, 'else')
                || has(n, 'role') && staticVal(n, 'role') === 'group');
            for (const c of n.children || []) walk(c, step ? n : group);
        };
        walk(root, root);
        return buckets;
    };
    const holdsControl = (n) => (n.children || []).some((c) => isEl(c) ? (controlTag(c) && focusable(c)) || c.tagType === 1 || holdsControl(c) : (c.children || c.branches || []).some((b) => holdsControl({ children: [b] })));
    const localScroll = scrollClassesOf(cssRules(styleText));
    const localSmall = { classes: new Set(), tags: new Set() };
    for (const r of cssRules(styleText)) {
        if (!decls(r.body).some(([p, v]) => /^(min|max)-(block-size|height)$/.test(p) && px(v) !== null && px(v) < TOUCH_MIN)) continue;
        // A small size for a mouse screen only is lawful: the touch and TV rules still give the target.
        if (/data-screen="monitor"|data-device="desktop"/.test(r.selector)) continue;
        const l = landing(r.selector);
        l.classes.forEach((c) => localSmall.classes.add(c));
        l.tags.forEach((t) => localSmall.tags.add(t));
    }
    visit(ast, []);
    // Fields of the page that no form, section or step holds: a settings page that saves each field as it changes.
    const loose = denseBuckets(ast).get(ast) || 0;
    if (loose > DENSE) add('dense_form', 'ungrouped_page_fields', ast.children.find(isEl) || ast, `${loose} fields of the page in no part`);

    /* ---- style of this file */
    styleFaults(rel, styleText, descriptor.styles[0]?.loc?.start?.line ?? 1, faults);
    // Inline style attributes.
    for (const m of src.matchAll(/\sstyle="([^"]*)"/g)) {
        const line = src.slice(0, m.index).split('\n').length;
        for (const [p, v] of decls(m[1])) sizeFault(rel, line, p, v, '', faults);
    }
}

function scrollClassesOf(rulesList) {
    const out = new Set();
    for (const r of rulesList) {
        const d = decls(r.body);
        const scrolls = d.some(([p, v]) => /^overflow(-x|-y|-block|-inline)?$/.test(p) && /\b(auto|scroll)\b/.test(v));
        if (scrolls) landing(r.selector).classes.forEach((c) => out.add(c));
    }
    return out;
}

function sizeFault(rel, line, p, v, media, faults) {
    if (p === 'font-size' && /\dpx\b/.test(v) && !/clamp|max\(|min\(/.test(v)) {
        faults.push({ cls: 'fixed_size', kind: 'px_font', file: rel, line, what: `${p}: ${v}` });
    }
    if (/^(min-)?(width|inline-size)$/.test(p) && !/min-width|min-inline-size/.test(media)) {
        const n = px(v);
        const limit = p.startsWith('min-') ? 20 * REM : 22.5 * REM;
        if (n !== null && n > limit) faults.push({ cls: 'fixed_size', kind: 'fixed_width', file: rel, line, what: `${p}: ${v}` });
    }
    if (p === 'grid-template-columns' && !/min-width|min-inline-size/.test(media) && !/minmax\(min\(/.test(v)) {
        const fixed = [...v.matchAll(/(?<![\w(.-])([\d.]+)(px|rem)\b/g)].reduce((s, m) => s + (m[2] === 'px' ? Number(m[1]) : Number(m[1]) * REM), 0);
        // A track that cannot go under its minimum: minmax(16rem, 1fr) overflows a box narrower than 16rem.
        const mm = /minmax\(\s*([\d.]+)(px|rem)\s*,/.exec(v);
        if (mm && (mm[2] === 'px' ? Number(mm[1]) : Number(mm[1]) * REM) > 15 * REM) faults.push({ cls: 'fixed_size', kind: 'fixed_columns', file: rel, line, what: `${p}: ${v}` });
        const rep = /repeat\(\s*(\d+)\s*,\s*([\d.]+)(px|rem)/.exec(v);
        const total = rep ? Number(rep[1]) * (rep[3] === 'px' ? Number(rep[2]) : Number(rep[2]) * REM) : fixed;
        if (total > 320) faults.push({ cls: 'fixed_size', kind: 'fixed_columns', file: rel, line, what: `${p}: ${v}` });
    }
}

function styleFaults(rel, css, firstLine, faults, usedClasses = null) {
    // For a shared sheet: only the rules that land on a class the community templates use.
    const list = cssRules(css).filter((r) => !usedClasses || [...landing(r.selector).classes].some((c) => usedClasses.has(c)));
    const selectors = list.map((r) => r.selector).join('\n');
    for (const r of list) {
        // A minimum width inside a scroll box is the scrolling form of that box, not a fault.
        const inScrollBox = SCROLL_WRAPS.test(r.selector.split(/\s+/).slice(0, -1).join(' '));
        for (const [p, v] of decls(r.body)) if (!(inScrollBox && p.startsWith('min-'))) sizeFault(rel, firstLine + r.line - 1, p, v, r.media, faults);
        // A column as wide as its longest word, with no narrow form of the same rule.
        const cols = decls(r.body).find(([p]) => p === 'grid-template-columns');
        if (cols && /max-content/.test(cols[1]) && !/min-width|max-width/.test(r.media)
            && !list.some((o) => o.selector === r.selector && /max-width/.test(o.media))) {
            faults.push({ cls: 'fixed_size', kind: 'fixed_columns', file: rel, line: firstLine + r.line - 1, what: `${r.selector} { grid-template-columns: ${cols[1]} } has no narrow form` });
        }
        // A part that only :hover shows.
        if (/:hover/.test(r.selector) && decls(r.body).some(([p, v]) => (p === 'display' && v !== 'none') || (p === 'visibility' && v === 'visible') || (p === 'opacity' && Number(v) > 0 && / /.test(r.selector.split(':hover')[1] || '')))) {
            const base = r.selector.split(':hover')[0].trim().split(/\s+/).pop();
            if (!new RegExp(base.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '[^,{]*:focus').test(selectors)) {
                faults.push({ cls: 'pointer_only', kind: 'hover_reveal', file: rel, line: firstLine + r.line - 1, what: r.selector });
            }
        }
    }
}

/* ------------------------------------------------------------------ run */

/** One source text, as if it were a file in reach of the pages. For the detector's own test. */
export function analyzeSource(src, rel = 'fixture.vue') {
    return analyze(new Map([[rel, src]])).faults;
}

export function analyze(only = null, space = 'community') {
    const def = SPACE_DEFS[space];
    const { pages, files } = only ? { pages: [], files: only } : spaceFiles(space);
    const shared = def.sheets.filter((n) => existsSync(new URL(`resources/css/cga/${n}.css`, ROOT))).map((n) => ({ rel: `resources/css/cga/${n}.css`, css: read(`resources/css/cga/${n}.css`) }));
    const sharedRules = shared.flatMap((s) => cssRules(s.css));
    const ctx = {
        safe: targetSafe(sharedRules, only ? null : space),
        scrollClasses: scrollClassesOf(sharedRules),
        // Scroll boxes a shared component already makes reachable (DataTable sets tabindex when it overflows).
        selfFocusScroll: new Set(),
        fieldRoutes: [],
    };
    const faults = [];
    for (const [rel, src] of files) {
        const { descriptor } = parse(src, { filename: rel });
        analyzeTemplate(rel, descriptor, src, ctx, faults);
    }
    // The shared sheets the community pages load.
    if (!only) {
        const used = new Set();
        for (const src of files.values()) for (const m of src.matchAll(/class="([^"]*)"/g)) for (const c of m[1].match(/[\w-]+/g) || []) used.add(c);
        for (const s of shared) styleFaults(s.rel, s.css, 1, faults, def.ownSheets.test(s.rel) ? null : used);
    }
    const counts = Object.fromEntries(FAULT_CLASSES.map((c) => [c, 0]));
    for (const f of faults) counts[f.cls]++;
    const fields = {};
    for (const r of ctx.fieldRoutes) fields[r] = (fields[r] || 0) + 1;
    return { space, pages, files: [...files.keys()].sort(), faults, counts, fields };
}

/** Every space: { space: result }. */
export function analyzeAll() {
    return Object.fromEntries(SPACE_NAMES.map((s) => [s, analyze(null, s)]));
}

/* ------------------------------------------------------------------ the car */

/** The pages of the Me space a driver uses: they must be lawful in the car class. */
export const CAR_PAGES = ['Personal/Home', 'Personal/Tasks', 'Personal/Calendar', 'Personal/Messages'].map((p) => 'resources/js/Pages/' + p + '.vue');
const TYPING = /^(|text|email|url|tel|search|number|password)$/;

/**
 * What a car screen still draws of one page: everything outside a .car-hide part (cga/civic-devices.css
 * hides those in the car class). Returns { sayIt, typing: [lines], video: [lines], controls }:
 *   sayIt     the page offers "Say it" (Ui/CarSayIt.vue, the frame's voice entry)
 *   typing    text fields a driver would have to type in
 *   video     video elements (the car rule hides them too, this lists them)
 *   controls  the controls drawn, a control in a v-for counted once
 */
export function carCheck(rel) {
    const { descriptor } = parse(read(rel), { filename: rel });
    const out = { sayIt: false, typing: [], video: [], controls: 0 };
    const visit = (n, hidden) => {
        if (!n) return;
        if (!isEl(n)) { for (const c of n.children || n.branches || []) visit(c, hidden); return; }
        const off = hidden || /\bcar-hide\b/.test(classText(n));
        if (!off) {
            if (n.tag === 'CarSayIt') out.sayIt = true;
            const type = (anyVal(n, 'type') || '').replace(/['"]/g, '');
            if ((n.tag === 'input' && TYPING.test(type)) || n.tag === 'textarea') out.typing.push(n.loc.start.line);
            if (n.tag === 'video') out.video.push(n.loc.start.line);
            const ctl = controlTag(n);
            if ((ctl && focusable(n)) || n.tag === 'CheckboxField') out.controls++;
        }
        for (const c of n.children || []) visit(c, off);
    };
    visit(descriptor.template.ast, false);
    return out;
}

/** Faults as lines, for a report. */
export function report(result = analyze()) {
    const lines = [`space ${result.space}: files ${result.files.length} (pages ${result.pages.length})`];
    for (const cls of FAULT_CLASSES) {
        const list = result.faults.filter((f) => f.cls === cls);
        lines.push(`${cls}: ${list.length}`);
        for (const f of list) lines.push(`  ${f.kind}  ${f.file.replace('resources/js/', '')}:${f.line}  ${f.what}`);
    }
    return lines.join('\n');
}

if (process.argv[1] && import.meta.url.endsWith(process.argv[1].replace(/\\/g, '/').split('/').pop())) {
    // node tests/js/lib/civicDevices.mjs [space|all] [--counts]
    const arg = process.argv[2] || 'community';
    const list = arg === 'all' || arg === '--counts' ? SPACE_NAMES : [arg];
    if (process.argv.includes('--counts')) {
        console.log(['space', ...FAULT_CLASSES].join('\t'));
        for (const s of list) { const r = analyze(null, s); console.log([s, ...FAULT_CLASSES.map((c) => r.counts[c])].join('\t')); }
    } else for (const s of list) console.log(report(analyze(null, s)));
}
