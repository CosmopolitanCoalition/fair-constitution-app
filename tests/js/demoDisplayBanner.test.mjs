// node --experimental-vm-modules --test tests/js/demoDisplayBanner.test.mjs
//
// PIN (W-0828): the display-only demo banner.
//
// The node sends demoDisplay.banner. It is true on a community page while the demo is active.
// The banner shows then and only then. A node operator also gets the link to the switch.
//
// DB-free. Evaluates the component's <script setup> with stubbed vue / inertia / i18n,
// then reads the reactive state the template's v-if binds to.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';
import { computed, reactive, ref, watch } from 'vue';

const FILE = new URL('../../resources/js/Components/Shell/DemoDisplayBanner.vue', import.meta.url);

async function mount(pageProps, storage = null, url = '/jurisdictions/earth') {
    const file = await readFile(FILE, 'utf8');
    const source = file.match(/<script setup>([\s\S]*?)<\/script>/)[1];
    const context = vm.createContext(storage ? { sessionStorage: storage } : {});
    const mod = new vm.SourceTextModule(source + '\nexport { show, operator, switchHref, hide, page };', { context });
    const pageObj = reactive({ props: pageProps, url });
    await mod.link((name) => {
        let values = { default: {} };
        if (name === 'vue') values = { computed, ref, watch };
        else if (name === '@inertiajs/vue3') values = { Link: {}, usePage: () => pageObj };
        else if (name === 'vue-i18n') values = { useI18n: () => ({ t: (key) => key }) };
        return new vm.SyntheticModule(
            Object.keys(values),
            function () { for (const [k, v] of Object.entries(values)) this.setExport(k, v); },
            { context },
        );
    });
    await mod.evaluate();
    return mod.namespace;
}

test('the banner shows on a community page while the demo is active', async () => {
    const api = await mount(reactive({ demoDisplay: { on: true, active: true, banner: true } }));
    assert.equal(api.show.value, true);
});

test('the banner hides when the demo stops for a real government', async () => {
    const props = reactive({ demoDisplay: { on: true, active: true, banner: true } });
    const api = await mount(props);
    props.demoDisplay = { on: true, active: false, banner: false };
    assert.equal(api.show.value, false);
});

test('the banner hides on a page that is not a community page, and when the prop is missing', async () => {
    assert.equal((await mount(reactive({ demoDisplay: { on: true, active: true, banner: false } }))).show.value, false);
    assert.equal((await mount(reactive({}))).show.value, false);
    assert.equal((await mount(reactive({ demoDisplay: { banner: 'yes' } }))).show.value, false);
});

test('only an operator gets the link to the switch', async () => {
    const op = await mount(reactive({ demoDisplay: { banner: true }, auth: { user: { is_operator: true } } }));
    assert.equal(op.operator.value, true);
    assert.equal(op.switchHref, '/node#node-community-demo');
    const person = await mount(reactive({ demoDisplay: { banner: true }, auth: { user: { is_operator: false } } }));
    assert.equal(person.operator.value, false);
    const guest = await mount(reactive({ demoDisplay: { banner: true } }));
    assert.equal(guest.operator.value, false);
});

test('the banner uses the same themed banner tone as the simulation banner, and its keys exist', async () => {
    const file = await readFile(FILE, 'utf8');
    assert.match(file, /<Banner v-if="show" tone="demo" class="banner--line"/);
    const en = JSON.parse(await readFile(new URL('../../resources/js/i18n/locales/en/c_personal.json', import.meta.url), 'utf8'));
    for (const key of file.matchAll(/c_personal\.(demo_display_[a-z_]+)/g)) {
        assert.equal(typeof en[key[1]], 'string', `missing key ${key[1]}`);
    }
    const home = await readFile(new URL('../../resources/js/Pages/Node/Home.vue', import.meta.url), 'utf8');
    for (const key of home.matchAll(/c_personal\.(demo_display_[a-z_]+)/g)) {
        assert.equal(typeof en[key[1]], 'string', `missing key ${key[1]}`);
    }
    const shell = await readFile(new URL('../../resources/js/Layouts/AppShellV2.vue', import.meta.url), 'utf8');
    assert.match(shell, /<SimulationBanner \/>\s*<DemoDisplayBanner \/>/);
});

function memoryStorage() {
    const m = new Map();
    return { getItem: (k) => (m.has(k) ? m.get(k) : null), setItem: (k, v) => m.set(k, String(v)) };
}

test('the notice shows once per session: on the page where it is first seen, then not on the next page', async () => {
    const storage = memoryStorage();
    const first = await mount(reactive({ demoDisplay: { banner: true } }), storage, '/jurisdictions/earth');
    assert.equal(first.show.value, true);
    first.page.url = '/jurisdictions/earth/legislature';
    assert.equal(first.show.value, false, 'the next page leaves it out');
    const reload = await mount(reactive({ demoDisplay: { banner: true } }), storage, '/jurisdictions/mars');
    assert.equal(reload.show.value, false, 'a new page load in the same session leaves it out');
});

test('Hide leaves the notice out at once and for the session', async () => {
    const storage = memoryStorage();
    const api = await mount(reactive({ demoDisplay: { banner: true } }), storage);
    assert.equal(api.show.value, true);
    api.hide();
    assert.equal(api.show.value, false);
    assert.equal((await mount(reactive({ demoDisplay: { banner: true } }), storage)).show.value, false);
});
