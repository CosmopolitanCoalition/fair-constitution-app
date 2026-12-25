// node --experimental-vm-modules --test tests/js/a11yNodeOperatorPages.test.mjs
//
// W-1110 pin: the faults of the sweep on the pages of this box, the operator and the system.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import test from 'node:test';
import { parse } from '@vue/compiler-sfc';

const js = fileURLToPath(new URL('../../resources/js/', import.meta.url));
const template = (rel) => parse(readFileSync(js + rel, 'utf8')).descriptor.template;
const walk = (node, see, above = []) => {
    see(node, above);
    for (const child of node.children ?? []) walk(child, see, [...above, node]);
};
const vueFiles = readdirSync(js, { recursive: true }).map((f) => String(f).replaceAll('\\', '/')).filter((f) => f.endsWith('.vue'));

test('the first section title under the h1 is an h2, and no title skips a level', () => {
    const names = ['AssistantStart', 'AssistantShared', 'CodingAgent', 'CodeWork', 'Commands', 'ChangeLab', 'Lab', 'MediaWorker', 'Parity', 'Zone'];
    for (const rel of names.map((n) => `Pages/Node/${n}.vue`)) {
        let last = 1; // the h1 of Node/NodeFrame
        let count = 0;
        walk(template(rel).ast, (n) => {
            const level = Number(n.tag?.match(/^h([1-6])$/)?.[1]);
            if (!level) return;
            assert.ok(level > 1 && level <= last + 1, `${rel} line ${n.loc.start.line}: h${level} after h${last}`);
            last = level;
            count++;
        });
        assert.ok(count > 0, rel + ' has section titles');
    }
    // The cards of this page draw their own h2 (Ui/Card), so its own titles are h3.
    const own = [];
    walk(template('Pages/Operator/Moderation.vue').ast, (n) => { if (/^h[1-6]$/.test(n.tag ?? '')) own.push(n.tag); });
    assert.deepEqual([...new Set(own)], ['h3']);
});

test('a live region is the parent of a list, never the list itself', () => {
    walk(template('Pages/Node/Bundles.vue').ast, (n) => {
        if (!['ul', 'ol'].includes(n.tag)) return;
        assert.ok(!n.props.some((p) => p.name === 'role'), `line ${n.loc.start.line}: a role on a list takes the list away`);
    });
});

test('no control stands inside the sort button of a column head', () => {
    let heads = 0;
    for (const rel of vueFiles) {
        const src = readFileSync(js + rel, 'utf8');
        if (!src.includes('<SortTh')) continue;
        walk(template(rel).ast, (n, above) => {
            if (n.tag === 'SortTh') heads++;
            if (!['Hint', 'Btn', 'button', 'Link', 'a', 'input', 'select'].includes(n.tag)) return;
            const at = above.findLastIndex((x) => x.tag === 'SortTh');
            if (at < 0) return;
            const beside = above.slice(at + 1).some((x) => x.tag === 'template' && x.props.some((p) => p.name === 'slot' && p.arg?.content === 'beside'));
            assert.ok(beside, `${rel} line ${n.loc.start.line}: <${n.tag}> must be in the #beside slot of SortTh`);
        });
    }
    assert.ok(heads > 0);
    walk(template('Components/Ui/SortTh.vue').ast, (n, above) => {
        if (n.tag === 'slot' && n.props.some((p) => p.name === 'name' && p.value?.content === 'beside')) assert.ok(!above.some((x) => x.tag === 'button'));
    });
});

test('/building takes every colour from the tokens, and a long count can wrap', () => {
    for (const rel of ['Pages/Build/Progress.vue', 'Components/Progress/StageBars.vue']) {
        const src = template(rel).content;
        assert.doesNotMatch(src, /\b(?:text|bg|border)-(?:gray|emerald|amber|black|white)\b/, rel);
    }
    assert.match(template('Components/Progress/StageBars.vue').content, /flex flex-wrap items-baseline justify-between/);
});
