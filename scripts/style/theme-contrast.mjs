// Measures the text and surface pairs of the dark and the light theme.
//
// It reads the dark token set from resources/css/cga/tokens.css (the bare root
// block) and the light set from resources/css/cga/theme-light.css, works out
// each colour (var(), #hex, oklch() and color-mix(in oklch, ...)), and lists
// every pair whose WCAG contrast is below its limit:
//   body text        7 : 1
//   secondary text   4.5 : 1
//   an input edge    1.5 : 1 against the surface it sits on (3 : 1 in light)
//   a hairline edge  1.15 : 1
// It also checks the shape of the theme file: the light set is written twice
// (once for "follow the device", once for a chosen light theme), the two
// copies hold the same values, and every colour token that depends on the
// theme has a light value.
//
// Run:  node scripts/style/theme-contrast.mjs          (prints the list)
//       node scripts/style/theme-contrast.mjs --all    (prints every pair)
// The test tests/js/themeContrast.test.mjs imports the functions below.

import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { contrast, hexToRgb, mixOklab, oklchToRgb } from '../../tests/js/lib/wcagContrast.mjs';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const TOKENS = 'resources/css/cga/tokens.css';
const LIGHT = 'resources/css/cga/theme-light.css';

export const LIMITS = { body: 7, secondary: 4.5, edgeStrong: 1.5, edgeStrongLight: 3, edge: 1.15 };

// Every colour token whose value must change with the theme. A token that is
// built from these with var() follows by itself and is not listed.
export const THEMED = [
    '--gov-bg', '--gov-surface', '--gov-surface-2', '--gov-border', '--gov-border-strong',
    '--gov-fg', '--gov-fg-strong', '--gov-fg-muted', '--gov-fg-subtle',
    '--gov-primary-hover', '--gov-focus', '--gov-link',
    '--gov-gold-fg', '--gov-gold', '--gov-gold-line',
    '--gov-selection-bg', '--gov-selection-fg', '--gov-demo-fg', '--gov-veil',
    '--status-success', '--status-success-fg', '--status-warning', '--status-warning-fg',
    '--status-danger', '--status-danger-fg', '--status-info', '--status-info-fg',
    '--adm-0-fg', '--adm-1-fg', '--adm-2-fg', '--adm-3-fg', '--adm-4-fg', '--adm-5-fg',
    '--xp-gold', '--xp-gold-lo', '--rank-bronze', '--rank-silver', '--rank-gold',
    '--shadow-sm', '--shadow-md', '--shadow-lg', '--ring-focus-strength',
];

const SURFACES = ['--gov-bg', '--gov-surface', '--gov-surface-2', '--gov-surface-subtle'];
const tint = (token, pct) => `color-mix(in oklch, var(${token}) ${pct}%, var(--gov-bg))`;

// [text, surface, limit name, what it is]. A surface may be a mix a rule builds.
export function pairs() {
    const list = [];
    for (const bg of SURFACES) {
        for (const fg of ['--gov-fg', '--gov-fg-strong', '--gov-fg-muted']) list.push([`var(${fg})`, `var(${bg})`, 'body', `${fg} on ${bg}`]);
        for (const fg of ['--gov-fg-subtle', '--gov-link', '--gov-accent', '--gov-gold-fg', '--gov-gold',
            '--status-success', '--status-warning', '--status-danger', '--status-info',
            '--status-success-fg', '--status-warning-fg', '--status-danger-fg', '--status-info-fg']) {
            list.push([`var(${fg})`, `var(${bg})`, 'secondary', `${fg} on ${bg}`]);
        }
        list.push(['var(--gov-border-strong)', `var(${bg})`, 'edgeStrong', `--gov-border-strong against ${bg}`]);
        list.push(['var(--gov-border)', `var(${bg})`, 'edge', `--gov-border against ${bg}`]);
        list.push(['var(--gov-focus)', `var(${bg})`, 'edgeStrongLight', `--gov-focus ring against ${bg}`]);
    }
    list.push(['var(--gov-primary-fg)', 'var(--gov-primary)', 'body', '--gov-primary-fg on --gov-primary']);
    list.push(['var(--gov-primary-fg)', 'var(--gov-primary-hover)', 'secondary', '--gov-primary-fg on --gov-primary-hover']);
    // The tinted grounds that pills, banners and chips build from a status or level colour.
    for (const s of ['success', 'warning', 'danger', 'info']) {
        list.push([`var(--status-${s}-fg)`, tint(`--status-${s}`, 16), 'secondary', `--status-${s}-fg on its 16% tint`]);
    }
    for (let n = 0; n <= 5; n++) list.push([`var(--adm-${n}-fg)`, tint(`--adm-${n}`, 22), 'secondary', `--adm-${n}-fg on its 22% tint`]);
    list.push(['var(--gov-demo-fg)', tint('--cc-purple-600', 18), 'secondary', '--gov-demo-fg on the demo banner']);
    list.push(['var(--gov-gold-fg)', tint('--gov-gold', 12), 'secondary', '--gov-gold-fg on its 12% tint']);
    list.push(['var(--cc-gold-950)', 'var(--cc-gold-500)', 'secondary', 'gold button text on gold']);
    return list;
}

function stripComments(text) { return text.replace(/\/\*[\s\S]*?\*\//g, ''); }

/** The body of the first block that follows `selector {` at or after `from`. */
function blockAfter(text, selector, from = 0) {
    const at = text.indexOf(selector, from);
    if (at < 0) return null;
    const open = text.indexOf('{', at);
    let depth = 0;
    for (let i = open; i < text.length; i++) {
        if (text[i] === '{') depth++;
        else if (text[i] === '}' && --depth === 0) return { body: text.slice(open + 1, i), end: i };
    }
    return null;
}

function declarations(body) {
    const out = new Map();
    for (const m of body.matchAll(/(--[A-Za-z0-9_-]+)\s*:\s*([^;]+);/g)) out.set(m[1], m[2].replace(/\s+/g, ' ').trim());
    return out;
}

/** Reads both files. Returns the two token maps and the parts the shape checks need. */
export function readThemes(root = ROOT) {
    const tokens = stripComments(readFileSync(resolve(root, TOKENS), 'utf8'));
    const light = stripComments(readFileSync(resolve(root, LIGHT), 'utf8'));
    const dark = declarations(blockAfter(tokens, ':root {').body);
    const follow = blockAfter(light, ":root:not([data-theme='dark']) {");
    const chosen = blockAfter(light, ":root[data-theme='light'] {");
    const followSet = declarations(follow?.body ?? '');
    const chosenSet = declarations(chosen?.body ?? '');
    return { dark, light: new Map([...dark, ...chosenSet]), followSet, chosenSet, lightSheet: light, tokenSheet: tokens };
}

function splitArgs(text) {
    const parts = [];
    let depth = 0, start = 0;
    for (let i = 0; i < text.length; i++) {
        if (text[i] === '(') depth++;
        else if (text[i] === ')') depth--;
        else if (text[i] === ',' && depth === 0) { parts.push(text.slice(start, i).trim()); start = i + 1; }
    }
    parts.push(text.slice(start).trim());
    return parts;
}

/** Replaces every var(--name) with the value of that name, until none is left. */
function expand(expr, set) {
    let out = expr;
    for (let guard = 0; guard < 60 && out.includes('var('); guard++) {
        out = out.replace(/var\(\s*(--[A-Za-z0-9_-]+)\s*(?:,[^()]*)?\)/g, (_, name) => {
            if (!set.has(name)) throw new Error(`no value for ${name}`);
            return set.get(name);
        });
    }
    return out;
}

/** A colour as [r, g, b, alpha]. */
function colour(text) {
    const s = text.trim();
    if (s === 'transparent') return [0, 0, 0, 0];
    if (/^#[0-9a-f]{6}$/i.test(s)) return [...hexToRgb(s), 1];
    let m = s.match(/^oklch\(\s*([\d.]+)\s+([\d.]+)\s+([\d.]+)\s*\)$/i);
    if (m) return [...oklchToRgb(+m[1], +m[2], +m[3]), 1];
    m = s.match(/^rgba?\(\s*([\d.]+)[,\s]+([\d.]+)[,\s]+([\d.]+)(?:[,/\s]+([\d.]+))?\s*\)$/i);
    if (m) return [+m[1], +m[2], +m[3], m[4] === undefined ? 1 : +m[4]];
    m = s.match(/^color-mix\(([\s\S]*)\)$/i);
    if (m) {
        const [space, first, second] = splitArgs(m[1]);
        if (!/^in oklch$/i.test(space)) throw new Error(`only "in oklch" mixes are measured: ${s}`);
        const part = (arg) => {
            const p = arg.match(/^([\s\S]*?)\s+([\d.]+)%$/);
            return p ? [colour(p[1]), +p[2]] : [colour(arg), null];
        };
        let [a, pa] = part(first);
        let [b, pb] = part(second);
        if (pa === null && pb === null) { pa = 50; pb = 50; } else if (pa === null) pa = 100 - pb; else if (pb === null) pb = 100 - pa;
        const share = pa / (pa + pb);
        if (a[3] === 0) return [b[0], b[1], b[2], b[3] * (1 - share)];
        if (b[3] === 0) return [a[0], a[1], a[2], a[3] * share];
        return [...mixOklab(a.slice(0, 3), share * 100, b.slice(0, 3)), a[3] * share + b[3] * (1 - share)];
    }
    throw new Error(`cannot read the colour "${s}"`);
}

function over(top, under) {
    const a = top[3];
    return [0, 1, 2].map((i) => Math.round(top[i] * a + under[i] * (1 - a))).concat(1);
}

/** The contrast of one pair in one token set. */
export function measure(fgExpr, bgExpr, set) {
    const page = colour(expand('var(--gov-bg)', set));
    const bg = over(colour(expand(bgExpr, set)), page);
    const fg = over(colour(expand(fgExpr, set)), bg);
    return contrast(fg.slice(0, 3), bg.slice(0, 3));
}

/** Every pair below its limit, in both themes. */
export function failures(root = ROOT) {
    const { dark, light } = readThemes(root);
    const out = [];
    for (const [theme, set] of [['dark', dark], ['light', light]]) {
        for (const [fg, bg, kind, label] of pairs()) {
            // The 3 : 1 edge limit is a light-theme limit. The dark theme keeps its 1.5 : 1 edge.
            const limit = kind === 'edgeStrongLight' ? (theme === 'light' ? LIMITS.edgeStrongLight : LIMITS.edgeStrong)
                : kind === 'edgeStrong' && theme === 'light' ? LIMITS.edgeStrongLight : LIMITS[kind];
            const ratio = measure(fg, bg, set);
            out.push({ theme, label, ratio, limit, ok: ratio >= limit });
        }
    }
    return out;
}

/** Faults in the shape of the theme file. An empty list means the shape is right. */
export function shapeFaults(root = ROOT) {
    const { dark, followSet, chosenSet, lightSheet } = readThemes(root);
    const faults = [];
    if (!/@media\s*\(prefers-color-scheme:\s*light\)\s*\{\s*:root:not\(\[data-theme='dark'\]\)\s*\{/.test(lightSheet)) {
        faults.push("the follow-the-device copy is not inside @media (prefers-color-scheme: light) on :root:not([data-theme='dark'])");
    }
    if (!chosenSet.size) faults.push("there is no :root[data-theme='light'] block");
    for (const name of THEMED) {
        if (!dark.has(name)) faults.push(`${name} has no dark value in tokens.css`);
        if (!chosenSet.has(name)) faults.push(`${name} has no light value`);
    }
    for (const [name, value] of chosenSet) {
        if (!dark.has(name)) faults.push(`${name} is set for light and has no dark value in tokens.css`);
        if (followSet.get(name) !== value) faults.push(`${name} differs between the two copies of the light set`);
    }
    for (const name of followSet.keys()) if (!chosenSet.has(name)) faults.push(`${name} is missing from the chosen-light copy`);
    // A theme block holds token values only: every selector in the file is a root selector.
    for (const m of lightSheet.matchAll(/(^|[{}])\s*([^{}@]+?)\s*\{/g)) {
        const selector = m[2].trim();
        if (!/^:root(\[data-theme='light'\]|:not\(\[data-theme='dark'\]\))$/.test(selector)) faults.push(`a rule that is not a root token block: ${selector}`);
    }
    return faults;
}

const isMain = process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url);
if (isMain) {
    const all = process.argv.includes('--all');
    const rows = failures();
    const bad = rows.filter((r) => !r.ok);
    for (const r of all ? rows : bad) console.log(`${r.ok ? 'ok  ' : 'LOW '} ${r.theme.padEnd(5)} ${r.ratio.toFixed(2).padStart(5)} : 1  (limit ${r.limit})  ${r.label}`);
    const faults = shapeFaults();
    for (const f of faults) console.log(`SHAPE ${f}`);
    console.log(`${bad.length} pair${bad.length === 1 ? '' : 's'} below the limit, ${faults.length} shape fault${faults.length === 1 ? '' : 's'}.`);
    process.exit(bad.length || faults.length ? 1 : 0);
}
