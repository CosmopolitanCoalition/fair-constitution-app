/* Mounts a Community page or component with no browser (lane F29-W2), and reads the drawn tree the way
   a device does: which controls there are, what each one is called, and which of them only a pointer
   can use. It stands on sfcMount.mjs (the vm loader and the node tree) and the English i18n stub.

   const page = await mountCivic('resources/js/Pages/Elections/RankedBallot.vue', props, { page: { flash: {} } })
     page.m           the sfcMount result (text(), find(), errors, unmount())
     page.posts       every router.post / router.reload the page made: [{ kind, url, data }]
     page.controls()  the drawn controls: [{ node, tag, name, disabled }]
     page.unnamed()   controls a screen reader and the spoken assistant cannot name
     page.pointerOnly() drawn nodes only a pointer can use (hover, double click, drag, a click on a plain box)
     page.press(name) presses the first enabled control with that name (or a node); returns the node
   Options: page (shared props), stubs (module stand-ins by specifier), url, globals (window, document, ... for the vm).
*/
import { h } from 'vue';
import { createLoader, mount, settle } from './sfcMount.mjs';

const nothing = { render: () => null };
const passSlot = (tag) => ({ inheritAttrs: false, setup: (_, { slots, attrs }) => () => h(tag, attrs, slots.default?.()) });

const CONTROL_TAGS = new Set(['button', 'a', 'input', 'select', 'textarea', 'summary']);
const textOf = (n) => (n.type === 'text' ? n.text : n.type === 'comment' ? '' : n.children.map(textOf).join(' ')).replace(/\s+/g, ' ').trim();
const up = (n, pred) => { for (let p = n.parent; p; p = p.parent) if (pred(p)) return p; return null; };

function nameOf(node, all) {
    const p = node.props;
    if (p['aria-label']) return String(p['aria-label']);
    if (p['aria-labelledby']) return textOf(all.find((n) => n.props?.id === p['aria-labelledby']) || { type: 'text', text: '' });
    if (['input', 'select', 'textarea'].includes(node.tag)) {
        const label = up(node, (a) => a.tag === 'label') || (p.id ? all.find((n) => n.tag === 'label' && n.props.for === p.id) : null);
        return label ? textOf(label) : '';
    }
    return textOf(node) || String(p.title || '');
}

export async function mountCivic(path, props = {}, { page = {}, stubs = {}, url = '/', globals = {} } = {}) {
    const posts = [];
    const router = {
        post: (u, data, opts) => { posts.push({ kind: 'post', url: u, data }); opts?.onSuccess?.(); opts?.onFinish?.(); },
        reload: (opts) => { posts.push({ kind: 'reload', data: opts?.data }); opts?.onFinish?.(); },
        visit: (u) => posts.push({ kind: 'visit', url: u }),
        get: (u, data) => posts.push({ kind: 'get', url: u, data }),
    };
    const loader = createLoader({
        stubs: {
            '@inertiajs/vue3': {
                Link: passSlot('a'), Head: nothing, router,
                usePage: () => ({ props: { flash: {}, errors: {}, ...page }, url }),
                useForm: (data) => ({ ...data, processing: false, errors: {}, post() {}, reset() {} }),
                useRemember: (v) => v,
            },
            '@/Layouts/AppShellV2.vue': { default: nothing },
            '@/Components/Flows/FlowLaunchCards.vue': { default: nothing },
            '@/Components/Surface/LearnContent.vue': { default: nothing },
            '@/Components/Ui/Icon.vue': { default: { props: ['name'], render() { return h('i', { 'aria-hidden': 'true', 'data-icon': this.name }); } } },
            '@/Components/Ui/ReferenceText.vue': { default: passSlot('span') },
            '@/lib/frameTitle.js': { claimFrameTitle: () => {} },
            '@/lib/areaWords.js': { areaWord: () => '' },
            // Work row W-0962: a page that takes a spoken act listens on the window (lib/spokenAct.js). A test that gives
            // an act passes its own stand-in (tests/js/ballotVoice.test.mjs).
            '@/lib/spokenAct.js': { useSpoken: () => {}, sayToPage: () => {}, holdForPage: () => {} },
            '@/composables/useAnnounce': { useAnnounce: () => ({ announce: (text) => posts.push({ kind: 'announce', data: text }) }) },
            '@/composables/useLocaleFormat': { useLocaleFormat: () => ({ date: String, dateTime: String, number: String, time: String }) },
            '../../../css/cga/community.css': {},
            '../../../css/cga/community-courts.css': {},
            ...stubs,
        },
        globals: {
            requestAnimationFrame: (fn) => setTimeout(fn, 0), setInterval: () => 0, clearInterval: () => {},
            fetch: async () => ({ ok: false, json: async () => ({}) }),
            ...globals,
        },
    });
    const component = await loader.load(path);
    const m = mount(component, props);
    await settle();
    const nodes = () => m.find(() => true);
    const controls = () => {
        const all = nodes();
        return all.filter((n) => CONTROL_TAGS.has(n.tag) && (n.tag !== 'a' || n.props.href) && n.props.type !== 'hidden')
            .map((node) => ({ node, tag: node.tag, name: nameOf(node, all), disabled: node.props.disabled === true || node.props.disabled === '' }));
    };
    return {
        m, posts, controls, settle,
        unnamed: () => controls().filter((c) => !c.name),
        pointerOnly: () => nodes().filter((n) => {
            const p = n.props;
            if (p.onDblclick || p.draggable === 'true' || p.draggable === true || p.onDragstart) return true;
            if ((p.onMouseenter || p.onMouseover) && !(p.onFocus || p.onFocusin)) return true;
            const keyed = p.role && p.tabindex !== undefined && String(p.tabindex) !== '-1' && (p.onKeydown || p.onKeyup);
            return !!p.onClick && !CONTROL_TAGS.has(n.tag) && n.tag !== 'label' && !keyed;
        }),
        async press(target) {
            const c = typeof target === 'string' ? controls().find((x) => x.name === target && !x.disabled) : { node: target };
            if (!c) throw new Error('no enabled control named "' + target + '"; there are: ' + controls().map((x) => x.name).join(' | '));
            await c.node.props.onClick?.({ preventDefault() {}, stopPropagation() {}, target: c.node });
            await settle();
            return c.node;
        },
    };
}
