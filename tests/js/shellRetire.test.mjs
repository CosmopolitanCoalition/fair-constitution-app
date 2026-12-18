// The old shell is removed. This pin keeps it removed: the files stay gone, no
// source file imports them, and the five pages that used the old shell take the
// default frame (no layout of their own) and render through PageScaffold.
import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const jsRoot = fileURLToPath(new URL('../../resources/js', import.meta.url));

const REMOVED = [
    ['Layouts', 'AppShell.vue'],
    ['Navigation', 'nav.js'],
    ['Components', 'Shell', 'AppHeader.vue'],
    ['Components', 'Shell', 'AppSidebar.vue'],
    ['Components', 'Shell', 'DevBar.vue'],
    ['Pages', 'Operator', 'Console.vue'],
];

const MOVED = [
    ['Pages', 'Dev', 'ElectoralKit.vue'],
    ['Pages', 'Dev', 'ExecutiveOrgKit.vue'],
    ['Pages', 'Dev', 'JudiciaryKit.vue'],
    ['Pages', 'Dev', 'LegislatureKit.vue'],
    ['Pages', 'Operator', 'Operations.vue'],
];

function sources(dir, out = []) {
    for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
        const abs = path.join(dir, e.name);
        if (e.isDirectory()) {
            // The language catalogs hold no imports.
            if (e.name !== 'i18n') sources(abs, out);
        } else if (/\.(vue|js|mjs)$/.test(e.name)) {
            out.push(abs);
        }
    }
    return out;
}

test('the old shell files are gone', () => {
    for (const seg of REMOVED) {
        assert.equal(fs.existsSync(path.join(jsRoot, ...seg)), false, `${seg.join('/')} is removed`);
    }
});

test('no source file imports the old shell or its parts', () => {
    const old = /from\s+['"](?:@\/|\.{1,2}\/)(?:[\w./-]*\/)?(?:Layouts\/AppShell\.vue|Navigation\/nav\.js|Shell\/AppHeader\.vue|Shell\/AppSidebar\.vue|Shell\/DevBar\.vue|Operator\/Console\.vue|AppShell\.vue|nav\.js)['"]/;
    const hits = [];
    for (const abs of sources(jsRoot)) {
        if (old.test(fs.readFileSync(abs, 'utf8'))) hits.push(path.relative(jsRoot, abs));
    }
    assert.deepEqual(hits, []);
});

test('the five moved pages take the default frame and use PageScaffold', () => {
    for (const seg of MOVED) {
        const src = fs.readFileSync(path.join(jsRoot, ...seg), 'utf8');
        assert.doesNotMatch(src, /defineOptions\(\s*\{\s*layout\s*:/, `${seg.join('/')} sets no layout of its own`);
        // Lane R5: the box pages (Pages/Operator) render through the box page frame, Node/NodeFrame.
        assert.match(src, /<(PageScaffold|NodeFrame)[\s>]/, `${seg.join('/')} renders through PageScaffold or NodeFrame`);
    }
});

test('app.js gives every page without a layout the default frame', () => {
    const app = fs.readFileSync(path.join(jsRoot, 'app.js'), 'utf8');
    assert.match(app, /page\.default\.layout = DeviceShell;/);
});
