// Lists every bare control in the page files under one folder.
//
// A bare control is a plain <button>, <input>, <select> or <textarea> tag that a
// page writes itself. A control is not bare when a shared component holds it:
//   - <Btn>, <CheckboxField>, <RadioGroup> and <ChipToggle> draw their own tag,
//     so the page file has no plain tag at all;
//   - a plain tag inside <Field> sits in that component's control slot
//     (<template #control="{ id }">), which gives it the label and the id.
// The shared components are in resources/js/Components/Ui.
//
// Run:  node scripts/style/bare-controls.mjs resources/js/Pages/Personal
//       node scripts/style/bare-controls.mjs resources/js/Pages/Personal --json
// The test tests/js/personalBareControls.test.mjs imports scanFolder().

import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

export const CONTROL_TAGS = ['button', 'input', 'select', 'textarea'];

// A plain tag under one of these components is held by that component.
export const HOLDERS = ['Field'];

// Tags that never have a closing tag.
const VOID_TAGS = new Set(['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr']);

/** The text of the page's own <template> block, and the line it starts on. */
export function templateBlock(source) {
    const open = source.match(/^<template[^>]*>/m);
    if (!open) return { text: '', line: 1, offset: 0 };
    const start = open.index + open[0].length;
    const end = source.lastIndexOf('</template>');
    const text = source.slice(start, end > start ? end : source.length);
    return { text, line: source.slice(0, start).split('\n').length, offset: start };
}

/** Read the attributes of one opening tag. Returns the list and the index after the tag. */
function readAttributes(text, from) {
    const attrs = [];
    let i = from;
    let selfClose = false;
    while (i < text.length) {
        while (i < text.length && /\s/.test(text[i])) i++;
        if (text[i] === '>') { i++; break; }
        if (text[i] === '/' && text[i + 1] === '>') { selfClose = true; i += 2; break; }
        const nameStart = i;
        while (i < text.length && !/[\s=>]/.test(text[i]) && !(text[i] === '/' && text[i + 1] === '>')) i++;
        const name = text.slice(nameStart, i);
        if (name === '') { i++; continue; }
        let value = null;
        if (text[i] === '=') {
            i++;
            const quote = text[i];
            if (quote === '"' || quote === "'") {
                const close = text.indexOf(quote, i + 1);
                value = text.slice(i + 1, close < 0 ? text.length : close);
                i = close < 0 ? text.length : close + 1;
            } else {
                const valueStart = i;
                while (i < text.length && !/[\s>]/.test(text[i])) i++;
                value = text.slice(valueStart, i);
            }
        }
        attrs.push({ name, value, start: nameStart, end: i });
    }
    return { attrs, end: i, selfClose };
}

/**
 * Read a template into a tree of elements. Each element has name, attrs, start and
 * end of its opening tag, the start and end of its closing tag, its parent and its children.
 * Text between tags is kept as { text, start, end } children.
 */
export function parseTemplate(text) {
    const root = { name: '#root', attrs: [], children: [], parent: null };
    let node = root;
    let i = 0;
    let textStart = 0;
    const flushText = (to) => {
        if (to > textStart) node.children.push({ text: text.slice(textStart, to), start: textStart, end: to, parent: node });
    };
    while (i < text.length) {
        if (text.startsWith('{{', i)) {
            const close = text.indexOf('}}', i);
            i = close < 0 ? text.length : close + 2;
            continue;
        }
        if (text.startsWith('<!--', i)) {
            flushText(i);
            const close = text.indexOf('-->', i);
            i = close < 0 ? text.length : close + 3;
            textStart = i;
            continue;
        }
        if (text[i] === '<' && text[i + 1] === '/' && /[A-Za-z]/.test(text[i + 2] || '')) {
            flushText(i);
            const close = text.indexOf('>', i);
            const name = text.slice(i + 2, close).trim();
            let target = node;
            while (target !== root && target.name !== name) target = target.parent;
            if (target !== root) {
                target.closeStart = i;
                target.closeEnd = close + 1;
                node = target.parent;
            }
            i = close + 1;
            textStart = i;
            continue;
        }
        if (text[i] === '<' && /[A-Za-z]/.test(text[i + 1] || '')) {
            flushText(i);
            let j = i + 1;
            while (j < text.length && /[\w.:-]/.test(text[j])) j++;
            const name = text.slice(i + 1, j);
            const read = readAttributes(text, j);
            const element = { name, attrs: read.attrs, start: i, end: read.end, selfClose: read.selfClose, children: [], parent: node };
            node.children.push(element);
            if (!read.selfClose && !VOID_TAGS.has(name)) node = element;
            i = read.end;
            textStart = i;
            continue;
        }
        i++;
    }
    flushText(text.length);
    return root;
}

/** Every element of a tree, in the order it is written. */
export function walkElements(node, out = []) {
    for (const child of node.children || []) {
        if (child.name) {
            out.push(child);
            walkElements(child, out);
        }
    }
    return out;
}

function isHeld(element) {
    for (let up = element.parent; up; up = up.parent) {
        if (HOLDERS.includes(up.name)) return true;
    }
    return false;
}

/** The bare controls of one page source: [{ tag, line, open }]. */
export function scanSource(source) {
    const block = templateBlock(source);
    const tree = parseTemplate(block.text);
    const found = [];
    for (const element of walkElements(tree)) {
        if (!CONTROL_TAGS.includes(element.name) || isHeld(element)) continue;
        found.push({
            tag: element.name,
            line: block.line + block.text.slice(0, element.start).split('\n').length - 1,
            open: block.text.slice(element.start, element.end).replace(/\s+/g, ' '),
        });
    }
    return found;
}

/** The bare controls of every .vue file directly under a folder: [{ file, controls }]. */
export function scanFolder(folder, { only = () => true } = {}) {
    const dir = resolve(folder);
    const rows = [];
    for (const name of readdirSync(dir).sort()) {
        const full = join(dir, name);
        if (!name.endsWith('.vue') || !statSync(full).isFile() || !only(name)) continue;
        rows.push({ file: name, controls: scanSource(readFileSync(full, 'utf8')) });
    }
    return rows;
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    const folder = process.argv[2];
    if (!folder) {
        console.error('Give a folder of page files, for example: node scripts/style/bare-controls.mjs resources/js/Pages/Personal');
        process.exit(2);
    }
    const rows = scanFolder(folder);
    if (process.argv.includes('--json')) {
        console.log(JSON.stringify(rows, null, 2));
    } else {
        let total = 0;
        for (const row of rows) {
            total += row.controls.length;
            console.log(`${relative(process.cwd(), join(resolve(folder), row.file))}  ${row.controls.length}`);
            for (const control of row.controls) console.log(`    line ${control.line}  ${control.open}`);
        }
        console.log(`\n${total} bare controls in ${rows.length} files`);
    }
}
