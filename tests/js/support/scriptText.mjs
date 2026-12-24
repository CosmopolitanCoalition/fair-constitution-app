// Finds English text in script code that a person can see and that does not go through the
// translation call. Used by tests/js/i18nScriptText.test.mjs. DB-free, reads source files only.
//
// What it reads: every .js file, both script blocks of every .vue file, and every expression of a
// template ({{ ... }}, :prop="...", @event="..."). tests/js/i18nRawScan.test.mjs reads the plain
// template text and the static attributes; the two scans together cover a page.
import { readdirSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { parse as parseSfc, babelParse } from '@vue/compiler-sfc';
import * as CompilerDOM from '@vue/compiler-dom';

export const jsRoot = fileURLToPath(new URL('../../../resources/js', import.meta.url));

// A catalogue key: namespace.key, or the start of one that is completed at run time.
const KEY = /^[a-z][a-zA-Z0-9_]*(\.[a-zA-Z0-9_-]+)*\.?[a-zA-Z0-9_-]*$/;
export const isKey = (s) => typeof s === 'string' && KEY.test(s) && /[._]/.test(s);

// The translation call and the local wrappers around it. The name is enough: the default text of
// such a call is the English entry of the catalogue.
const CALLS = /^(\$?t|\$?te|tr|tt|tx|text|translate|say|label|word|words|msg|copy|i18nT|tc|\$?rt|L|T)$/;

const DEV_CALL = /^(console|performance)$/;
const MACHINE_CALL = new Set([
    'querySelector', 'querySelectorAll', 'getElementById', 'closest', 'matches', 'addEventListener',
    'removeEventListener', 'getItem', 'setItem', 'removeItem', 'defineProps', 'defineEmits', 'emit', '$emit',
    'includes', 'startsWith', 'endsWith', 'indexOf', 'split', 'RegExp', 'Symbol', 'require', 'getAttribute',
    'has', 'get', 'createElement', 'createElementNS', 'getContext', 'getPropertyValue', 'setProperty', 'matchMedia', 'test',
]);

const calleeName = (c) => {
    if (!c) return '';
    if (c.type === 'Identifier') return c.name;
    if (/MemberExpression$/.test(c.type)) return c.property?.name ?? '';
    return '';
};
const calleeRoot = (c) => {
    let n = c;
    while (n && /MemberExpression$/.test(n.type)) n = n.object;
    return n?.name ?? '';
};

const stringOf = (n) => {
    if (!n) return null;
    if (n.type === 'StringLiteral') return n.value;
    if (n.type === 'TemplateLiteral') return n.quasis[0]?.value?.cooked ?? null;
    if (n.type === 'BinaryExpression' && n.operator === '+') return stringOf(n.left);
    return null;
};

// Attribute and property names whose value is code, never text for a person.
const MACHINE_PROP = /^(class|className|style|key|id|href|src|url|d|path|viewBox|transform|icon|glyph|type|role|rel|method|accept|autocomplete|cssText|font|fontFamily|filter|background|color|border|boxShadow|transition|animation|gridTemplateColumns|gridTemplateRows|gridArea|padding|margin|transformOrigin|allow|sandbox|credentials|cls|tone|headers|Accept|clip|inset|flex|fill|stroke|attribution|cat|component|sql|cite|citation|ref|basis_cite|code|codes)$/i;

// Does the literal read as English for a person?
export function looksLikeProse(raw) {
    // Map tooltips and popups are built as HTML: read the words between the tags.
    const s = /<\/?[a-z][^>]*>/.test(raw) ? String(raw).replace(/&[a-z]+;/g, ' ').replace(/<[^>]*(>|$)/g, ' ') : String(raw);
    if (!/[A-Za-z]{2}/.test(s)) return false;
    const t = s.trim();
    if (isKey(t)) return false;
    if (/^(https?:|wss?:|data:|blob:|mailto:|tel:|\/|\.\/|\.\.\/|#|@|\?|&|<)/.test(t)) return false;
    if (/^[MmLl][-\d. ]/.test(t)) return false;
    if (/^[A-Z0-9_:-]+$/.test(t)) return false;                                  // CODE, F-IND-001
    if (/\b(Art\.|Article)\s*[IVXLCDM]+/.test(t) && !/[a-z]{4,}/.test(t.replace(/Article/g, ''))) return false;
    if (/(px|rem|vh|vw|%|deg|ms)\b/.test(t) && /[:()\d]/.test(t) && !/^[A-Z][a-z]+ [a-z]/.test(t)) return false;
    const words = t.split(/\s+/);
    if (words.length === 1) return /^[A-Z][a-z]+[a-z.,:!?…]*$/.test(t);           // 'Assistant'
    // A class list or CSS value: every word is lower case and one of them has a dash, colon or digit.
    if (words.every((w) => !/^[A-Z]/.test(w)) && words.some((w) => /[a-z0-9]-[a-z0-9[]|^[a-z]+:|\[|\/\d/.test(w))) return false;
    if (!/[A-Za-z]{2,}/.test(t)) return false;
    return true;
}

function walkAst(root, onLiteral, start = {}) {
    (function visit(node, ctx) {
        if (!node || typeof node.type !== 'string') return;
        switch (node.type) {
            case 'ImportDeclaration': case 'ExportAllDeclaration': case 'TSTypeAnnotation': return;
            case 'ThrowStatement': visit(node.argument, ctx); return;
            case 'CallExpression': case 'OptionalCallExpression': case 'NewExpression': {
                const name = calleeName(node.callee);
                visit(node.callee, ctx);
                if (DEV_CALL.test(calleeRoot(node.callee)) || MACHINE_CALL.has(name) || node.callee.type === 'Import') return;
                const keyed = node.arguments.some((a) => { const s = stringOf(a); return s !== null && isKey(s) && /\./.test(s); });
                if (keyed) return;
                // text('not_connected', 'Not connected') and text(key, 'Not connected'): a wrapper with its key.
                const first = node.arguments[0];
                if (CALLS.test(name) && first && (first.type === 'StringLiteral' ? /^[a-z][A-Za-z0-9_.-]*$/.test(first.value) : true)) {
                    if (first.type !== 'StringLiteral') visit(first, ctx);
                    return;
                }
                for (const a of node.arguments) visit(a, { ...ctx, call: name, shown: false });
                return;
            }
            case 'ArrayExpression':
                if (node.elements.some((e) => { const s = stringOf(e); return s !== null && /\./.test(s) && isKey(s); })) return;
                for (const e of node.elements) visit(e, ctx);
                return;
            case 'ObjectExpression': {
                // { k: 'ns.key', en: 'English' }: the text beside a key is the default of that key.
                const keyed = node.properties.some((p) => p.type === 'ObjectProperty' && (() => { const s = stringOf(p.value); return s !== null && /\./.test(s) && isKey(s) && !/\.(js|json|vue|png|jpg|svg|mp4|css)$/.test(s); })());
                for (const p of node.properties) {
                    if (p.type !== 'ObjectProperty') { visit(p, ctx); continue; }
                    const prop = p.key?.name ?? p.key?.value ?? '';
                    if (MACHINE_PROP.test(String(prop))) continue;
                    if (keyed && (p.value.type === 'StringLiteral' || p.value.type === 'TemplateLiteral')) continue;
                    visit(p.value, { ...ctx, prop: String(prop) });
                }
                return;
            }
            case 'BinaryExpression':
                if (['===', '!==', '==', '!=', 'in', 'instanceof'].includes(node.operator)) return;
                break;
            case 'ConditionalExpression':
                visit(node.test, { ...ctx, shown: false }); visit(node.consequent, ctx); visit(node.alternate, ctx);
                return;
            case 'SwitchCase':
                for (const c of node.consequent) visit(c, ctx);
                return;
            case 'MemberExpression': case 'OptionalMemberExpression':
                visit(node.object, ctx);
                if (node.computed && node.property.type !== 'StringLiteral') visit(node.property, ctx);
                return;
            case 'AssignmentExpression': {
                const target = node.left?.property?.name ?? '';
                if (MACHINE_PROP.test(target)) return;
                visit(node.left, ctx); visit(node.right, ctx);
                return;
            }
            case 'StringLiteral': onLiteral(node.value, node, ctx); return;
            case 'TemplateLiteral':
                onLiteral(node.quasis.map((q) => q.value.cooked).join('{}'), node, { ...ctx, template: true });
                for (const e of node.expressions) visit(e, ctx);
                return;
            case 'DirectiveLiteral': return;
            default:
        }
        for (const k of Object.keys(node)) {
            if (k === 'loc' || k === 'leadingComments' || k === 'trailingComments' || k === 'innerComments' || k === 'extra') continue;
            const v = node[k];
            if (Array.isArray(v)) for (const c of v) visit(c, ctx);
            else if (v && typeof v.type === 'string') visit(v, ctx);
        }
    })(root, start);
}

const parseTemplate = (src) => CompilerDOM.parse(src);
const TPL_MACHINE = /^(class|style|key|href|src|id|is|icon|to|type|d|viewBox|transform|name|method|cite|tone)$/;

// Bound attributes whose value a person reads or hears.
const SHOWN_ATTR = /^(title|placeholder|alt|aria-label|aria-description|label|help|hint|description|caption|eyebrow|empty-text|text|note|message)$/;

export function sourceFiles() {
    return readdirSync(jsRoot, { recursive: true, encoding: 'utf8' })
        .map((rel) => rel.split(path.sep).join('/'))
        .filter((rel) => /\.(vue|js)$/.test(rel) && !rel.startsWith('i18n/'))
        .sort();
}

/** Every English literal outside the translation call: [{ rel, line, text }]. */
export function scanSource(rel, source) {
    const found = [];
    const take = (baseLine) => (text, node, ctx) => {
        if (!looksLikeProse(text) && !(ctx.shown && /[A-Za-z]{2}/.test(text.replace(/\{\}/g, '')) && !isKey(text.trim()))) return;
        found.push({ rel, line: baseLine + (node.loc?.start?.line ?? 1) - 1, text: text.replace(/\s+/g, ' '), prop: ctx.prop ?? '', call: ctx.call ?? '' });
    };
    const script = (content, line) => walkAst(babelParse(content, { sourceType: 'module', plugins: ['jsx'] }).program, take(line));
    if (rel.endsWith('.js')) { script(source, 1); return found; }
    const { descriptor } = parseSfc(source, { filename: rel });
    for (const block of [descriptor.script, descriptor.scriptSetup]) if (block) script(block.content, block.loc.start.line);
    if (!descriptor.template) return found;
    const base = descriptor.template.loc.start.line;
    const expr = (exp, shown = false) => {
        const content = exp?.content;
        if (!content || !/['"`]/.test(content)) return;
        let src = content;
        const loop = src.match(/^\s*[\s\S]+?\s+(?:in|of)\s+([\s\S]+)$/);
        let ast;
        try { ast = babelParse(`(${src})`, { sourceType: 'module' }); } catch {
            try { ast = babelParse(src, { sourceType: 'module' }); } catch {
                try { ast = babelParse(`(${loop?.[1] ?? ''})`, { sourceType: 'module' }); } catch { return; }
            }
        }
        walkAst(ast.program, take(base + (exp.loc.start.line - 1)), { shown });
    };
    (function walk(node, off) {
        if (node.type === 5) { if (!off) expr(node.content, true); return; }
        if (node.type === 1) {
            const skip = off || node.props.some((p) => p.type === 6 && p.name === 'data-no-i18n');
            if (!skip) for (const p of node.props) {
                if (p.type !== 7) continue;
                if (p.name === 'bind' && TPL_MACHINE.test(p.arg?.content ?? '')) continue;
                expr(p.exp, p.name === 'bind' && SHOWN_ATTR.test(p.arg?.content ?? ''));
            }
            for (const c of node.children) walk(c, skip);
            return;
        }
        for (const c of node.children ?? []) walk(c, off);
    })(parseTemplate(descriptor.template.content), false);
    return found;
}

export function scanAll() {
    return sourceFiles().flatMap((rel) => scanSource(rel, readFileSync(path.join(jsRoot, rel), 'utf8')));
}
