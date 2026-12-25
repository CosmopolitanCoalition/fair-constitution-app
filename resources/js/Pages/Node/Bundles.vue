<script setup>
/**
 * Tools to add (W-0526). A bundle is a named set of assistant tools, pages and connections.
 * A person adds or removes a bundle for themselves. The node operator adds it for everyone,
 * blocks it, or leaves the choice to each person. The node comes first.
 * The check says, bundle by bundle, what works and what is missing.
 * The programs part lists the programs bundles run on the box. The operator asks the box to
 * start, stop or check one; this page never runs them itself, a step on the box does.
 * The last part lists other self-hosted programs and outside services for reading only.
 *
 * Lane R5b: redrawn in the cards of the frame; every state is a mark and a word. The setup steps
 * S7.1 and S7.4 (the parts 'features' and 'server_tools') are one question each, in the first-start
 * pattern (Setup/StepFrame, Setup/ChoiceCards).
 */
import { computed, reactive, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useSetupSubmit } from '@/composables/useSetupSubmit';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import StateChip from '@/Components/Node/StateChip.vue';
import StepFrame from '@/Components/Setup/StepFrame.vue';
import ChoiceCards from '@/Components/Setup/ChoiceCards.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
// Lane bundle-check (W-0747): the check before an install or a removal.
import BundleCheck from '@/Components/Node/BundleCheck.vue';
// W-0779, W-0793: the map data and the communities of Earth.
// W-1118: the bridges to outside chats.
import ChatBridges from '@/Components/Node/ChatBridges.vue';
import MapDataCard from '@/Components/Node/MapDataCard.vue';
import FlowStart from '@/Components/Flows/FlowStart.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { listText } from '@/lib/listText.js';
const lf = useLocaleFormat(); // dates and numbers in the app language

const props = defineProps({
    sets: Array, can_node: Boolean, bundles: Array, external: Array, host: Object, programs: Array, can_programs: Boolean, bridges: { type: Array, default: () => [] },
    // Setup flow wave V2 (W-0781): the part 'features' (S7.1) or 'server_tools' (S7.4), and the step prop.
    part: { type: String, default: '' }, features: { type: Object, default: null }, tools: { type: Array, default: () => [] },
    calls_ready: { type: Boolean, default: false }, host_ready: { type: Boolean, default: true }, folders: { type: Object, default: null },
    site_href: { type: String, default: '' }, media_href: { type: String, default: '' }, setup: { type: Object, default: null },
});
const { t } = useI18n();
const sets = ref(props.sets);
// The result of the last check of each bundle, by bundle id.
const checks = ref({});
const busy = ref(false), error = ref(''), notice = ref('');
// Who the buttons are for: "me", or "node" for the operator's choice for everyone.
const scope = ref('me');
/* A catalog row's build state as a mark and a word (c_boxpages.bnd_cat_*). */
const CATALOG = { running: ['check', 'ok'], built: ['check', 'info'], partial: ['clock', 'warn'], planned: ['minus', 'muted'] };
const catLook = s => CATALOG[s] || ['minus', 'muted'];
const catWord = s => t('c_boxpages.bnd_cat_' + (CATALOG[s] ? s : 'planned'));

async function post(url, body) {
    const r = await csrfFetch(url, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}

// Add, remove, block or open one bundle, for the owner chosen above.
async function act(b, action) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const j = await post('/node/bundles/set', { bundle: b.id, scope: scope.value, action });
        sets.value = j.sets;
        if (j.programs) { programs.value = j.programs; programChecks.value = {}; }
        notice.value = action === 'remove'
            ? t('c_personal.bnd_removed', { name: b.name }) + ' ' + (j.keeps || '')
            : action === 'install' ? t('c_personal.bnd_added', { name: b.name }) : t('c_personal.bnd_saved');
        if (scope.value === 'me' && action === 'install') await check(b, true);
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

// Ask the node what works for one bundle, or for all of them when no bundle is given.
async function check(b = null, quiet = false) {
    if (!quiet) { busy.value = true; error.value = ''; notice.value = ''; }
    try {
        const j = await post('/node/bundles/check', b ? { bundle: b.id } : {});
        sets.value = j.sets;
        const next = { ...checks.value };
        for (const c of j.checks) next[c.id] = c;
        checks.value = next;
    } catch (e) { error.value = e.message; } finally { if (!quiet) busy.value = false; }
}

// The one line under a bundle's name: is it added for this person, and if not, why.
const stateLine = b => {
    if (b.installed) return b.mine === 'installed' ? t('c_personal.bnd_state_mine') : t('c_personal.bnd_state_node');
    if (b.by === 'kit') return t('c_personal.bnd_state_kit');
    if (b.by === 'node') return t('c_personal.bnd_state_blocked');
    if (b.by === 'person') return t('c_personal.bnd_state_removed');
    return t('c_personal.bnd_state_none');
};
const nodeLine = b => t(`c_personal.bnd_node_${b.node}`);
const toolWhy = x => x.on ? t('c_personal.bnd_tool_on') : t(`c_personal.bnd_tool_${x.by === 'not-built' ? 'not_built' : x.by}`);

// Lane bundles (W-0526): the programs bundles run on the box. The operator asks the box to start,
// stop or check one. A step on the box carries out the request. Everyone can check a program.
const programs = ref(props.programs || []);
// W-1118: a bridge to an outside chat has its own card, with its notice and its licence.
const plainPrograms = computed(() => programs.value.filter(p => !p.origin));
// The result of the last live check of each program, by program id.
const programChecks = ref({});
const mb = bytes => Math.round((bytes || 0) / 1048576);
const when = iso => iso ? lf.dateTime(iso) : '';
const programLook = s => ({ running: ['check', 'ok'], stopped: ['minus', 'muted'], unhealthy: ['alert-triangle', 'warn'] })[s] || ['minus', 'muted'];
const programsOf = b => programs.value.filter(p => p.bundles.some(x => x.id === b.id));
// The newest health of one program: the live check when there is one, else the last host report.
const healthOf = p => programChecks.value[p.id] || p.health;

async function askProgram(p, action) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const j = await post('/node/bundles/programs/request', { program: p.id, action });
        programs.value = j.programs;
        // The earlier live check is older than this request. The page shows the new state from the server.
        const next = { ...programChecks.value };
        delete next[p.id];
        programChecks.value = next;
        notice.value = t('c_personal.bnd_prog_requested');
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

/* Setup flow S7.1: the tiles the owner picks. S7.4: start and stop requests and the home network of the file share. */
const { busy: stepBusy, error: stepError, errors: stepErrors, send } = useSetupSubmit(() => props.setup, t);
const picked = ref((props.features?.tiles || []).filter(x => x.on).map(x => x.id));
const saveFeatures = () => send({ tiles: picked.value });
const toolOptions = x => [
    { value: 'start', label: t('c_setupconnect.tools_start'), icon: 'play', disabled: x.state === 'running' },
    { value: 'stop', label: t('c_setupconnect.tools_stop'), icon: 'stop', disabled: x.state !== 'running' },
];
const tileNote = x => [x.note,
    x.memory_kind === 'measured' ? t('c_setupconnect.features_memory_measured', { n: mb(x.memory_bytes) })
        : x.memory_kind === 'estimate' ? t('c_setupconnect.features_memory_estimate', { n: mb(x.memory_bytes) }) : t('c_setupconnect.features_memory_none'),
    x.disk_bytes !== null ? t('c_setupconnect.features_disk', { n: mb(x.disk_bytes) }) : '',
    x.short ? '\u26a0 ' + t('c_setupconnect.features_short') : ''].filter(Boolean).join(' ');
const tileOptions = computed(() => (props.features?.tiles || []).map(x => ({ value: x.id, label: x.name, note: tileNote(x), icon: x.short ? 'alert-triangle' : 'box' })));
const toolLook = s => (s === 'running' ? ['check', 'ok'] : s === 'waiting' ? ['clock', 'warn'] : ['minus', 'muted']);
const toolWant = reactive({});
const net = reactive({ folders_bind_address: props.folders?.bind_address === '127.0.0.1' ? '' : (props.folders?.bind_address || ''), folders_home_network: props.folders?.home_network || '' });
const toolName = id => (props.tools.find(x => x.id === id) || {}).name || id;
function saveTools() {
    const start = Object.keys(toolWant).filter(id => toolWant[id] === 'start');
    const stop = Object.keys(toolWant).filter(id => toolWant[id] === 'stop');
    const body = { start, stop };
    if (net.folders_bind_address) body.folders_bind_address = net.folders_bind_address;
    if (net.folders_home_network) body.folders_home_network = net.folders_home_network;
    return send(body);
}
const toolMemory = x => x.figures?.memory_kind === 'measured'
    ? t('c_setupconnect.features_memory_measured', { n: mb(x.figures.memory_bytes) })
    : t('c_setupconnect.features_memory_estimate', { n: mb(x.figures?.memory_bytes) });

async function checkProgram(p) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const j = await post('/node/bundles/programs/check', { program: p.id });
        programs.value = j.programs;
        const next = { ...programChecks.value };
        for (const c of j.checks) next[c.id] = c;
        programChecks.value = next;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
</script>

<template>
    <!-- Setup flow S7.1 (W-0781): tools to show first, with the memory and disk measured on this box. -->
    <StepFrame v-if="part === 'features' && features" :title="t('c_setupconnect.features_t')" :setup="setup" :error="stepError || ''">
        <template #lede>{{ t('c_setupconnect.features_b') }}</template>
        <p v-if="features.host.memory_mb !== null" class="frame-row-s">{{ t('c_setupconnect.features_host', { total: features.host.memory_mb, free: features.host.memory_free_mb ?? '?', disk: features.host.disk_free_gb ?? '?' }) }}</p>
        <form id="bnd-features" class="wz-form" @submit.prevent="saveFeatures">
            <ChoiceCards v-model="picked" multiple :options="tileOptions" :label="t('c_setupconnect.features_t')" />
        </form>
        <template #next><Btn type="submit" form="bnd-features" variant="primary" :disabled="stepBusy">{{ t('c_setupconnect.continue') }}</Btn></template>
    </StepFrame>

    <!-- Setup flow S7.4 (W-0781): server tools, each 'ready to start' or 'running', and the home network of the file share. -->
    <StepFrame v-else-if="part === 'server_tools'" :title="t('c_setupconnect.tools_t')" :setup="setup" :error="stepError || ''">
        <template #lede>{{ t('c_setupconnect.tools_b') }}</template>
        <div v-if="!host_ready" class="wz-msg"><Icon name="info" size="sm" /><p>{{ t('c_setupconnect.tools_no_runner') }}</p></div>
        <form id="bnd-tools" class="wz-form" @submit.prevent="saveTools">
            <article v-for="x in tools" :key="x.id" class="bx-sub" :aria-labelledby="'bnd-tool-' + x.id">
                <h2 :id="'bnd-tool-' + x.id" class="bx-h3">{{ x.name }}</h2>
                <p class="bx-chips"><span class="frame-chip" :class="'frame-chip--' + toolLook(x.state)[1]"><Icon :name="toolLook(x.state)[0]" size="sm" />{{ t(`c_setupconnect.tools_state_${x.state}`) }}</span></p>
                <p>{{ x.note }}</p>
                <p class="frame-row-s">{{ toolMemory(x) }}</p>
                <p v-if="x.with.length" class="frame-row-s">{{ t('c_setupconnect.tools_with', { names: listText(x.with.map(toolName)) }) }}</p>
                <p v-if="x.id === 'chat_calls'" class="frame-row-s">{{ t('c_setupconnect.tools_chat_note') }}</p>
                <ChoiceCards v-model="toolWant[x.id]" :options="toolOptions(x)" :label="x.name" />
                <template v-if="x.id === 'file_share' && folders">
                    <Field :label="t('c_setupconnect.tools_folders_bind')" :hint="t('c_setupconnect.tools_folders_bind_hint')" :error="stepErrors.folders_bind_address?.[0]">
                        <template #control="{ id, describedBy }"><input :id="id" v-model="net.folders_bind_address" :aria-describedby="describedBy" class="field-input" maxlength="15" autocomplete="off" spellcheck="false" inputmode="decimal"></template>
                    </Field>
                    <Field :label="t('c_setupconnect.tools_folders_net')" :hint="t('c_setupconnect.tools_folders_net_hint')" :error="stepErrors.folders_home_network?.[0]">
                        <template #control="{ id, describedBy }"><input :id="id" v-model="net.folders_home_network" :aria-describedby="describedBy" class="field-input" maxlength="43" autocomplete="off" spellcheck="false"></template>
                    </Field>
                    <p class="frame-row-s">{{ t('c_setupconnect.tools_folders_env_note') }}</p>
                </template>
            </article>
            <div v-if="calls_ready" role="status" class="wz-msg wz-msg--ok"><Icon name="check" size="sm" /><p>{{ t('c_setupconnect.tools_calls_ready') }}</p></div>
            <p class="frame-row-s">{{ t('c_setupconnect.tools_site') }} <a v-if="site_href" :href="site_href">{{ t('c_setupconnect.tools_site_open') }}</a></p>
            <p class="frame-row-s">{{ t('c_setupconnect.tools_media') }} <a v-if="media_href" :href="media_href">{{ t('c_setupconnect.tools_media_open') }}</a></p>
        </form>
        <template #next><Btn type="submit" form="bnd-tools" variant="primary" :disabled="stepBusy">{{ t('c_setupconnect.continue') }}</Btn></template>
    </StepFrame>

    <NodeFrame page="node-bundles" v-else :title="t('c_personal.bnd_title')">
        <template #intro>{{ t('c_personal.bnd_intro') }}</template>
        <div v-if="notice" role="status" class="wz-msg wz-msg--ok"><Icon name="check" size="sm" /><p>{{ notice }}</p></div>
        <div v-if="error" role="alert" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><p>{{ error }}</p></div>

        <FrameCard :title="t('c_personal.bnd_who')" mark="users" space="box">
            <ChoiceCards v-if="can_node" v-model="scope" :label="t('c_personal.bnd_who_label')"
                         :options="[{ value: 'me', label: t('c_personal.bnd_who_me'), note: t('c_personal.bnd_who_me_note'), icon: 'user' }, { value: 'node', label: t('c_personal.bnd_who_node'), note: t('c_personal.bnd_who_node_note'), icon: 'box' }]" />
            <p v-else class="frame-row-s">{{ t('c_personal.bnd_who_me_note') }}</p>
            <p class="frame-row-s">{{ t('c_personal.bnd_order') }}</p>
            <div class="frame-card-foot"><Btn variant="secondary" :disabled="busy" @click="check()"><Icon name="list-checks" size="sm" />{{ t('c_personal.bnd_check_all') }}</Btn></div>
        </FrameCard>

        <FrameCard v-for="b in sets" :key="b.id" :title="b.name" mark="box" space="box">
            <p class="bx-chips">
                <span class="frame-chip" :class="b.installed ? 'frame-chip--ok' : 'frame-chip--muted'"><Icon :name="b.installed ? 'check' : 'minus'" size="sm" />{{ b.installed ? t('c_personal.bnd_badge_on') : t('c_personal.bnd_badge_off') }}</span>
            </p>
            <p>{{ b.note }}</p>
            <p class="frame-row-s">{{ stateLine(b) }} {{ nodeLine(b) }}</p>

            <!-- W-0527: the set as a guide, one screen at a time. -->
            <FlowStart v-if="scope === 'me' && b.by !== 'kit' && b.by !== 'node'" surface="node.bundles" flow="set-up-bundle" :subject="'bundle:' + b.id" :practice="false" variant="primary" :label="t('c_boxpages.bnd_guide')" />
            <div v-if="scope === 'me'" class="wz-actions">
                <Btn variant="secondary" v-if="!b.installed" :disabled="busy || b.by === 'kit' || b.by === 'node'" @click="act(b, 'install')">{{ t('c_personal.bnd_add') }}</Btn>
                <Btn variant="secondary" v-else :disabled="busy" @click="act(b, 'remove')">{{ t('c_personal.bnd_remove') }}</Btn>
                <Btn variant="ghost" :disabled="busy" @click="check(b)">{{ t('c_personal.bnd_check') }}</Btn>
            </div>
            <div v-else class="wz-actions">
                <Btn variant="secondary" :disabled="busy || b.node === 'installed'" @click="act(b, 'install')">{{ t('c_personal.bnd_node_add') }}</Btn>
                <Btn variant="secondary" :disabled="busy || b.node === 'open'" @click="act(b, 'open')">{{ t('c_personal.bnd_node_leave') }}</Btn>
                <Btn variant="ghost" :disabled="busy || b.node === 'blocked'" @click="act(b, 'block')">{{ t('c_personal.bnd_node_block') }}</Btn>
            </div>
            <p class="frame-row-s">{{ t('c_personal.bnd_keeps') }} {{ b.keeps }}</p>
            <p v-for="p in programsOf(b)" :key="'uses-' + p.id" class="frame-row-s">
                {{ t('c_personal.bnd_prog_uses', { name: p.name, state: healthOf(p).lines.join(' ') }) }}
            </p>

            <details class="bx-more">
                <summary>{{ t('c_boxpages.bnd_whats_in') }}</summary>
                <template v-if="b.tools.length">
                    <h3 class="bx-h3">{{ t('c_personal.bnd_tools') }}</h3>
                    <ul class="bx-marks">
                        <li v-for="x in b.tools" :key="x.id"><Icon :name="x.on ? 'check' : 'minus'" size="sm" /><span><strong>{{ x.name }}</strong> <span class="frame-row-s">{{ toolWhy(x) }}</span></span></li>
                    </ul>
                </template>

                <h3 class="bx-h3">{{ t('c_personal.bnd_pages') }}</h3>
                <ul class="bx-marks">
                    <li v-for="p in b.pages" :key="p.href"><Icon name="file-text" size="sm" />
                        <Link v-if="b.installed" :href="p.href">{{ p.name }}</Link>
                        <span v-else class="frame-row-s">{{ p.name }}</span>
                    </li>
                </ul>
                <p v-if="!b.installed" class="frame-row-s">{{ t('c_personal.bnd_pages_off') }}</p>

                <template v-if="b.connections.length">
                    <h3 class="bx-h3">{{ t('c_personal.bnd_connections') }}</h3>
                    <ul class="frame-list">
                        <li v-for="c in b.connections" :key="c.id" class="frame-row bx-row-wrap">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ c.name }}</span>
                                <span class="frame-row-s">{{ c.why }}</span>
                            </span>
                            <span class="frame-chip" :class="c.made ? 'frame-chip--ok' : c.required ? 'frame-chip--warn' : 'frame-chip--muted'"><Icon :name="c.made ? 'check' : c.required ? 'alert-triangle' : 'minus'" size="sm" />{{ c.made ? t('c_personal.bnd_conn_made') : c.required ? t('c_personal.bnd_conn_needed') : t('c_personal.bnd_conn_optional') }}</span>
                            <div v-if="!c.made && c.providers.length" class="wz-links bx-row-actions">
                                <Link v-for="p in c.providers" :key="p.id" :href="p.href">{{ t('c_personal.bnd_conn_setup', { name: p.name }) }}</Link>
                            </div>
                        </li>
                    </ul>
                </template>
            </details>

            <section v-if="checks[b.id]" :aria-labelledby="'bnd-check-' + b.id" role="status" class="wz-msg" :class="checks[b.id].ok ? 'wz-msg--ok' : 'wz-msg--bad'">
                <Icon :name="checks[b.id].ok ? 'check' : 'alert-triangle'" size="sm" />
                <div class="wz-msg-body">
                    <h3 :id="'bnd-check-' + b.id" class="bx-h3">{{ checks[b.id].ok ? t('c_personal.bnd_check_ok') : t('c_personal.bnd_check_missing') }}</h3>
                    <ul v-if="checks[b.id].missing.length" class="bx-marks">
                        <li v-for="(m, i) in checks[b.id].missing" :key="'m' + i"><Icon name="minus" size="sm" /><span>{{ m.text }}<template v-for="l in m.links" :key="l.href + l.name"> <Link :href="l.href">{{ l.name }}</Link></template></span></li>
                    </ul>
                    <template v-if="checks[b.id].works.length">
                        <h4 class="bx-h3">{{ t('c_personal.bnd_check_works') }}</h4>
                        <ul class="bx-marks"><li v-for="(w, i) in checks[b.id].works" :key="'w' + i"><Icon name="check" size="sm" />{{ w }}</li></ul>
                    </template>
                    <template v-if="checks[b.id].notes.length">
                        <h4 class="bx-h3">{{ t('c_personal.bnd_check_notes') }}</h4>
                        <ul class="bx-marks">
                            <li v-for="(n, i) in checks[b.id].notes" :key="'n' + i"><Icon name="info" size="sm" /><span>{{ n.text }}<template v-for="l in n.links" :key="l.href + l.name"> <Link :href="l.href">{{ l.name }}</Link></template></span></li>
                        </ul>
                    </template>
                </div>
            </section>
        </FrameCard>

        <!-- Lane bundles (W-0526): the programs bundles run on the box, with health, measured figures and requests. -->
        <FrameCard v-if="plainPrograms.length" :title="t('c_personal.bnd_prog_title')" mark="gear" space="box">
            <p>{{ t('c_personal.bnd_prog_intro') }}</p>
            <p class="frame-row-s"><Icon :name="can_programs ? 'info' : 'lock'" size="sm" /> {{ can_programs ? t('c_personal.bnd_prog_host_step') : t('c_personal.bnd_prog_operator_only') }}</p>
            <p v-if="host.memory_mb !== null || host.disk_free_gb !== null" class="frame-row-s">
                <template v-if="host.memory_mb !== null">{{ t('c_personal.bnd_host_memory', { n: host.memory_mb }) }} </template>
                <template v-if="host.disk_free_gb !== null">{{ t('c_personal.bnd_host_disk', { n: host.disk_free_gb }) }}</template>
            </p>
            <article v-for="p in plainPrograms" :key="p.id" class="bx-sub" :aria-labelledby="'bnd-prog-' + p.id">
                <h3 :id="'bnd-prog-' + p.id" class="bx-h3">{{ p.name }}</h3>
                <p class="bx-chips">
                    <span class="frame-chip" :class="'frame-chip--' + programLook(healthOf(p).state)[1]"><Icon :name="programLook(healthOf(p).state)[0]" size="sm" />{{ t(`c_personal.bnd_prog_state_${healthOf(p).state}`) }}</span>
                    <StateChip v-if="healthOf(p).waiting" state="pending">{{ t(`c_personal.bnd_prog_status_${healthOf(p).waiting.status}`) }}</StateChip>
                </p>
                <p>{{ p.note }}</p>
                <p v-if="p.bundles.length" class="frame-row-s">{{ t('c_personal.bnd_prog_used_by', { names: listText(p.bundles.map(x => x.name)) }) }}</p>
                <!-- The live region is the parent: a role on the list itself takes the list away from a screen reader. -->
                <div role="status">
                <ul class="bx-marks">
                    <li v-for="(line, i) in healthOf(p).lines" :key="'h' + i"><Icon name="info" size="sm" />{{ line }}</li>
                    <li v-if="healthOf(p).reported_at" class="frame-row-s"><Icon name="clock" size="sm" />{{ t('c_personal.bnd_prog_reported_at', { when: when(healthOf(p).reported_at) }) }}</li>
                </ul>
                </div>
                <p class="frame-row-s">
                    <template v-if="p.figures.memory_kind === 'measured'">{{ t('c_personal.bnd_prog_memory_measured', { n: mb(p.figures.memory_bytes) }) }} {{ t('c_personal.bnd_prog_measured_at', { when: when(p.figures.memory_at) }) }}</template>
                    <template v-else>{{ t('c_personal.bnd_prog_memory_estimate', { n: mb(p.figures.memory_bytes) }) }}</template>
                    <template v-if="p.folders.length">
                        {{ p.figures.disk_kind === 'measured' ? t('c_personal.bnd_prog_disk_measured', { n: mb(p.figures.disk_bytes) }) : t('c_personal.bnd_prog_disk_none') }}
                    </template>
                </p>
                <div class="wz-actions">
                    <template v-if="can_programs">
                        <Btn size="sm" variant="secondary" :disabled="busy" @click="askProgram(p, 'start')"><Icon name="play" size="sm" />{{ t('c_personal.bnd_prog_start') }}</Btn>
                        <Btn size="sm" variant="secondary" :disabled="busy" @click="askProgram(p, 'stop')"><Icon name="stop" size="sm" />{{ t('c_personal.bnd_prog_stop') }}</Btn>
                        <Btn size="sm" variant="secondary" :disabled="busy" @click="askProgram(p, 'check')">{{ t('c_personal.bnd_prog_ask') }}</Btn>
                    </template>
                    <Btn size="sm" variant="ghost" :disabled="busy" @click="checkProgram(p)">{{ t('c_personal.bnd_prog_check') }}</Btn>
                </div>
                <details v-if="p.requests.length" class="bx-more">
                    <summary>{{ t('c_personal.bnd_prog_history') }}</summary>
                    <ul class="frame-list">
                        <li v-for="r in p.requests" :key="r.id" class="frame-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ t(`c_personal.bnd_prog_action_${r.action}`) }}</span>
                                <span class="frame-row-s">{{ when(r.finished_at || r.requested_at) }}<template v-if="r.message">. {{ r.message }}</template></span>
                            </span>
                            <StateChip :state="r.status">{{ t(`c_personal.bnd_prog_status_${r.status}`) }}</StateChip>
                        </li>
                    </ul>
                </details>
            </article>
        </FrameCard>

        <!-- W-1118: the bridges to outside chats. -->
        <ChatBridges :bridges="bridges" :programs="programs" :can-program="can_programs" :busy="busy" @ask="askProgram" />

        <!-- Lane bundle-check (W-0747): the check before an install or a removal. -->
        <BundleCheck :programs="programs" :sets="sets" />

        <!-- W-0779, W-0793: the map data and the communities of Earth: held, downloaded, offered to other boxes. -->
        <MapDataCard />

        <div class="frame-grid">
            <FrameCard :title="t('c_personal.bnd_programs')" mark="box" space="box">
                <p class="frame-row-s">{{ t('c_personal.bnd_programs_note') }}</p>
                <ul class="frame-list">
                    <li v-for="p in bundles" :key="p.id" class="frame-row bx-row-wrap">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ p.name }}</span>
                            <span class="frame-row-s">{{ listText(p.parts) }}. {{ t('c_personal.bnd_programs_size', { ram: p.ram_mb, disk: p.disk_gb }) }}</span>
                        </span>
                        <span class="frame-chip" :class="'frame-chip--' + catLook(p.status)[1]"><Icon :name="catLook(p.status)[0]" size="sm" />{{ catWord(p.status) }}</span>
                    </li>
                </ul>
            </FrameCard>

            <FrameCard :title="t('c_personal.bnd_external')" mark="globe" space="box" more="/connections/services" :more-label="t('c_personal.bnd_external_link')">
                <p class="frame-row-s">{{ t('c_personal.bnd_external_note') }}</p>
                <ul class="frame-list">
                    <li v-for="e in external" :key="e.id" class="frame-row bx-row-wrap">
                        <span class="frame-row-main"><span class="frame-row-t">{{ e.name }}</span><span class="frame-row-s">{{ e.kind }}</span></span>
                        <span class="frame-row-s"><template v-for="(s, i) in e.setups" :key="s.href"><template v-if="i"> · </template><Link :href="s.href">{{ t(`c_personal.bnd_external_${s.label}`, { name: e.name }) }}</Link></template></span>
                    </li>
                </ul>
            </FrameCard>
        </div>
    </NodeFrame>
</template>
