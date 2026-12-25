<script setup>
/**
 * Reach from outside: the network check (lane S2, wn-reach-check).
 *
 * Runs the box's network check, shows each check as it ends (state by text, shape and colour),
 * then ONE recommended way with its steps. The first-start flow mounts this as its
 * "Reach from outside" step; the reach page mounts it with autostart and continue off.
 *
 * Props: none required.
 *   autostart     start a run when mounted (default true). Only the node operator may run one;
 *                 anyone else reads the newest run.
 *   showContinue  show the way choice and the Continue button (default true).
 *   initial       a run object to show first (the reach page passes its newest run).
 *   headingLevel  1, 2 or 3 (default 2). 1 where the check is the whole screen (the first start).
 *   canRun        false hides the run button for a person who is not the node operator (default true).
 * Emits:
 *   done({ way, reason, chosen, router, check_id })  way is reachable, open_ports or tunnel;
 *                 chosen is what the person picked: reachable, open_ports, tunnel or home.
 */
import { computed, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';

const props = defineProps({
    autostart: { type: Boolean, default: true },
    showContinue: { type: Boolean, default: true },
    initial: { type: Object, default: null },
    headingLevel: { type: Number, default: 2 },
    canRun: { type: Boolean, default: true },
});
const emit = defineEmits(['done']);
const { t } = useI18n();
const titleId = `rc-title-${useId()}`;

const run = ref(props.initial);
const busy = ref(false);
const error = ref('');
const readOnly = ref(!props.canRun);
const chosen = ref('');
const actions = ref(null);
let timer = null;
let polls = 0;
const POLL_MS = 1500;
const MAX_POLLS = 240;

const headingTag = computed(() => ({ 1: 'h1', 3: 'h3' }[props.headingLevel] || 'h2'));
const subTag = computed(() => ({ 1: 'h2', 3: 'h4' }[props.headingLevel] || 'h3'));
const going = computed(() => ['queued', 'running'].includes(run.value?.status));
const rows = computed(() => run.value?.checks || []);
const finished = computed(() => rows.value.filter(r => ['pass', 'fail', 'unknown'].includes(r.state)).length);
const verdict = computed(() => (run.value?.status === 'done' ? run.value.verdict : null));
const choices = computed(() => {
    if (!verdict.value) return [];
    const list = verdict.value.way === 'reachable' ? ['reachable', 'tunnel', 'open_ports', 'home'] : ['tunnel', 'open_ports', 'home'];
    return list.map(v => ({
        value: v,
        label: v === verdict.value.way ? t('c_reachcheck.choice_recommended', { label: t(`c_reachcheck.choice_${v}`) }) : t(`c_reachcheck.choice_${v}`),
    }));
});

watch(verdict, v => { if (v && !chosen.value) chosen.value = v.way; }, { immediate: true });

const SHAPES = { pass: '✓', fail: '✕', unknown: '?', running: '…', waiting: '·' };
const shape = s => SHAPES[s] || SHAPES.waiting;
const reason = r => (r.reason ? t(`c_reachcheck.reason_${r.reason}`, r.params || {}) : '');

async function json(url, options) {
    const r = await csrfFetch(url, { headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, ...options });
    const j = await r.json().catch(() => ({}));
    return { r, j };
}

function stopPolling() { if (timer) { clearTimeout(timer); timer = null; } }

function poll() {
    stopPolling();
    if (!run.value?.id || !going.value) return;
    if (++polls > MAX_POLLS) { error.value = t('c_reachcheck.too_long'); return; }
    timer = setTimeout(async () => {
        try {
            const { r, j } = await json(`/node/reach/check/${encodeURIComponent(run.value.id)}`, { method: 'GET' });
            if (r.ok) run.value = j;
        } catch { /* the next poll tries again */ }
        poll();
    }, POLL_MS);
}

async function readLatest() {
    try {
        const { r, j } = await json('/node/reach/data', { method: 'GET' });
        if (r.ok && j.network_check) run.value = j.network_check;
    } catch { /* nothing to show yet */ }
}

async function start() {
    busy.value = true; error.value = ''; polls = 0; chosen.value = '';
    try {
        const { r, j } = await json('/node/reach/check', { method: 'POST' });
        if (r.status === 403) { readOnly.value = true; if (!run.value) await readLatest(); return; }
        if (!r.ok) throw new Error(j.message || t('c_reachcheck.failed'));
        run.value = j;
    } catch (e) { error.value = e.message; } finally { busy.value = false; poll(); }
}

function finish() {
    const v = verdict.value;
    emit('done', { way: v?.way || null, reason: v?.reason || null, chosen: chosen.value || v?.way || null, router: v?.router || null, check_id: run.value?.id || null });
}

/* Left and right arrows move between the action buttons. The way choice uses the radio arrows. */
function onActionKey(e) {
    if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(e.key) || !actions.value) return;
    const items = [...actions.value.querySelectorAll('button:not([disabled]), a[href]')];
    const at = items.indexOf(document.activeElement);
    if (at < 0 || !items.length) return;
    e.preventDefault();
    const next = e.key === 'Home' ? 0 : e.key === 'End' ? items.length - 1 : (at + (e.key === 'ArrowRight' ? 1 : -1) + items.length) % items.length;
    items[next].focus();
}

onMounted(() => {
    if (going.value) poll();
    else if (props.autostart && !run.value && !readOnly.value) start();
    else if (!run.value) readLatest();
});
onBeforeUnmount(stopPolling);
</script>

<template>
    <section class="rc" :aria-labelledby="titleId">
        <component :is="headingTag" :id="titleId">{{ t('c_reachcheck.title') }}</component>
        <p class="rc-muted">{{ t('c_reachcheck.intro') }}</p>

        <p class="rc-status" role="status" aria-live="polite">
            <template v-if="going">{{ t('c_reachcheck.running_fmt', { n: Math.min(finished + 1, rows.length), total: rows.length }) }}</template>
            <template v-else-if="run?.status === 'failed'">{{ t('c_reachcheck.stopped') }}</template>
            <template v-else-if="run?.status === 'done'">{{ t('c_reachcheck.done') }}</template>
            <template v-else>{{ t('c_reachcheck.never') }}</template>
        </p>
        <p v-if="error" role="alert" class="rc-error">{{ error }}</p>
        <p v-if="readOnly" class="rc-muted">{{ t('c_reachcheck.owner_only') }}</p>

        <ol v-if="rows.length" class="rc-rows">
            <li v-for="r in rows" :key="r.id" class="rc-row" :class="`rc-row--${r.state}`">
                <span class="rc-mark" :class="`rc-mark--${r.state}`" aria-hidden="true">{{ shape(r.state) }}</span>
                <span class="rc-body">
                    <span class="rc-line"><strong>{{ t(`c_reachcheck.check_${r.id}`) }}</strong><span class="rc-state">{{ t(`c_reachcheck.state_${r.state}`) }}</span></span>
                    <span v-if="r.reason" class="rc-reason">{{ reason(r) }}</span>
                </span>
            </li>
        </ol>

        <div v-if="verdict" class="rc-verdict" :class="`rc-verdict--${verdict.way}`">
            <component :is="subTag">{{ t(`c_reachcheck.way_${verdict.way}`) }}</component>
            <p>{{ t(`c_reachcheck.why_${verdict.reason}`) }}</p>
            <p v-if="verdict.router && verdict.router.matched" class="rc-muted">{{ t('c_reachcheck.router_fmt', { name: verdict.router.name }) }}</p>
            <template v-if="verdict.way !== 'reachable'">
                <component :is="subTag" class="rc-sub">{{ t('c_reachcheck.steps_title') }}</component>
                <ol class="rc-steps">
                    <li v-for="(s, i) in verdict.steps" :key="`s${i}`">{{ s }}</li>
                    <template v-if="verdict.way === 'tunnel'">
                        <li>{{ t('c_reachcheck.tunnel_step_1') }}</li>
                        <li>{{ t('c_reachcheck.tunnel_step_2') }}</li>
                        <li>{{ t('c_reachcheck.tunnel_step_3') }}</li>
                    </template>
                </ol>
                <p v-if="verdict.way === 'tunnel'"><a class="rc-link" :href="verdict.tunnel_page || '/node/reach'">{{ t('c_reachcheck.tunnel_link') }}</a></p>
            </template>
            <template v-if="verdict.notes && verdict.notes.length">
                <component :is="subTag" class="rc-sub">{{ t('c_reachcheck.notes_title') }}</component>
                <ul class="rc-steps"><li v-for="(n, i) in verdict.notes" :key="`n${i}`">{{ n }}</li></ul>
            </template>
        </div>

        <div v-if="verdict && showContinue" class="rc-choice">
            <RadioGroup v-model="chosen" name="reach-way" :label="t('c_reachcheck.choose_t')" :options="choices" />
        </div>

        <div ref="actions" class="rc-actions" @keydown="onActionKey">
            <Btn v-if="!readOnly" :variant="verdict ? 'secondary' : 'primary'" :disabled="busy || going" @click="start">
                {{ run ? t('c_reachcheck.again') : t('c_reachcheck.run') }}
            </Btn>
            <Btn v-if="showContinue" data-fs-next variant="primary" :disabled="going" @click="finish">{{ t('c_reachcheck.continue') }}</Btn>
        </div>
    </section>
</template>

<style scoped>
.rc { display: grid; gap: var(--space-3, 0.75rem); }
.rc-muted { color: var(--text-muted); margin: 0; }
.rc-status { margin: 0; font-weight: var(--weight-semibold); }
.rc-error { color: var(--status-danger); margin: 0; }
.rc-rows { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--space-2, 0.5rem); }
.rc-row { display: grid; grid-template-columns: auto 1fr; gap: var(--space-3, 0.75rem); align-items: start; min-height: var(--target-min); padding: var(--space-2, 0.5rem) var(--space-3, 0.75rem); border: 1px solid var(--border); border-radius: var(--radius-md); background: var(--surface); }
.rc-body { display: grid; gap: var(--space-1); }
.rc-line { display: flex; flex-wrap: wrap; gap: var(--space-2, 0.5rem); align-items: baseline; }
.rc-state { font-size: var(--text-sm); color: var(--text-secondary); }
.rc-reason { color: var(--text-secondary); overflow-wrap: anywhere; }
/* State is carried by the word and the shape. Colour repeats it. */
.rc-mark { display: inline-grid; place-items: center; inline-size: 1.75rem; block-size: 1.75rem; font-weight: var(--weight-bold); border: 2px solid currentColor; }
.rc-mark--pass { color: var(--status-success); border-radius: var(--radius-full); }
.rc-mark--fail { color: var(--status-danger); border-radius: var(--radius-sm); }
.rc-mark--unknown { color: var(--status-warning); border-style: dashed; border-radius: var(--radius-sm); }
.rc-mark--running, .rc-mark--waiting { color: var(--text-muted); border-style: dotted; border-radius: var(--radius-full); }
.rc-verdict { padding: var(--space-3, 0.75rem); border: 2px solid var(--border); border-radius: var(--radius-md); background: var(--surface-raised); }
.rc-verdict--reachable { border-color: var(--status-success); }
.rc-verdict--open_ports, .rc-verdict--tunnel { border-color: var(--status-info); }
.rc-verdict > :first-child { margin-block-start: 0; }
.rc-sub { margin-block: var(--space-3, 0.75rem) var(--space-1); font-size: var(--text-base); }
.rc-steps { display: grid; gap: var(--space-2, 0.5rem); margin: 0; padding-inline-start: 1.25rem; }
.rc-link { display: inline-flex; align-items: center; min-height: var(--target-min); }
.rc-actions { display: flex; flex-wrap: wrap; gap: var(--space-3, 0.75rem); }
.rc-actions :deep(.btn) { min-height: var(--target-min); min-width: 8rem; }
@media (prefers-reduced-motion: no-preference) { .rc-row--running .rc-mark { animation: rc-pulse 1.2s var(--ease-standard, ease) infinite; } }
@keyframes rc-pulse { 50% { opacity: 0.4; } }
</style>
