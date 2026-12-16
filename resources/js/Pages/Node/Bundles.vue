<script setup>
/**
 * Tools to add (W-0526). A bundle is a named set of assistant tools, pages and connections.
 * A person adds or removes a bundle for themselves. The node operator adds it for everyone,
 * blocks it, or leaves the choice to each person. The node comes first.
 * The check says, bundle by bundle, what works and what is missing.
 * The programs part lists the programs bundles run on the box. The operator asks the box to
 * start, stop or check one; this page never runs them itself, a step on the box does.
 * The last part lists other self-hosted programs and outside services for reading only.
 */
import { reactive, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useSetupSubmit } from '@/composables/useSetupSubmit';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
// Lane bundle-check (W-0747): the check before an install or a removal.
import BundleCheck from '@/Components/Node/BundleCheck.vue';

const props = defineProps({
    sets: Array, can_node: Boolean, bundles: Array, external: Array, host: Object, programs: Array, can_programs: Boolean,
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
const tone = s => ({ running: 'success', built: 'success', partial: 'warning', planned: 'neutral' })[s] || 'neutral';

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
// The result of the last live check of each program, by program id.
const programChecks = ref({});
const mb = bytes => Math.round((bytes || 0) / 1048576);
const when = iso => iso ? new Date(iso).toLocaleString() : '';
const programTone = s => ({ running: 'success', stopped: 'neutral', unhealthy: 'warning' })[s] || 'neutral';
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
const pick = (id, on) => { picked.value = on ? [...new Set([...picked.value, id])] : picked.value.filter(x => x !== id); };
const toolOptions = x => [
    { value: 'start', label: t('c_setupconnect.tools_start'), disabled: x.state === 'running' },
    { value: 'stop', label: t('c_setupconnect.tools_stop'), disabled: x.state !== 'running' },
];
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
    <NodeFrame page="node-bundles" :title="t('c_personal.bnd_title')">
        <template #intro>{{ t('c_personal.bnd_intro') }}</template>
        <p v-if="notice" role="status" class="app-setting-card">{{ notice }}</p>
        <p v-if="error" role="alert" class="app-setting-card">{{ error }}</p>

        <!-- Setup flow S7.1 (W-0781): tools to show first, with the memory and disk measured on this box. -->
        <section v-if="part === 'features' && features" class="app-setting-card" aria-labelledby="bnd-features">
            <h2 id="bnd-features">{{ t('c_setupconnect.features_t') }}</h2>
            <p>{{ t('c_setupconnect.features_b') }}</p>
            <p v-if="features.host.memory_mb !== null" class="muted">{{ t('c_setupconnect.features_host', { total: features.host.memory_mb, free: features.host.memory_free_mb ?? '?', disk: features.host.disk_free_gb ?? '?' }) }}</p>
            <form @submit.prevent="saveFeatures">
                <div class="settings-tiles">
                    <div v-for="x in features.tiles" :key="x.id" class="settings-tile stack" :class="{ 'bnd-short': x.short }">
                        <CheckboxField :model-value="picked.includes(x.id)" @update:model-value="v => pick(x.id, v)"><strong>{{ x.name }}</strong></CheckboxField>
                        <span>{{ x.note }}</span>
                        <span class="muted">
                            <template v-if="x.memory_kind === 'measured'">{{ t('c_setupconnect.features_memory_measured', { n: mb(x.memory_bytes) }) }}</template>
                            <template v-else-if="x.memory_kind === 'estimate'">{{ t('c_setupconnect.features_memory_estimate', { n: mb(x.memory_bytes) }) }}</template>
                            <template v-else>{{ t('c_setupconnect.features_memory_none') }}</template>
                            <template v-if="x.disk_bytes !== null"> {{ t('c_setupconnect.features_disk', { n: mb(x.disk_bytes) }) }}</template>
                        </span>
                        <span v-if="x.short" class="settings-pill settings-pill--warn">{{ t('c_setupconnect.features_short') }}</span>
                    </div>
                </div>
                <p class="cluster">
                    <a v-if="setup?.back_url" class="btn btn--secondary" :href="setup.back_url">{{ t('c_setupconnect.back') }}</a>
                    <Btn type="submit" variant="primary" :disabled="stepBusy">{{ t('c_setupconnect.continue') }}</Btn>
                </p>
                <p v-if="stepError" role="alert" class="field-error">{{ stepError }}</p>
            </form>
        </section>

        <!-- Setup flow S7.4 (W-0781): server tools, each 'ready to start' or 'running', and the home network of the file share. -->
        <section v-if="part === 'server_tools'" class="app-setting-card" aria-labelledby="bnd-tools">
            <h2 id="bnd-tools">{{ t('c_setupconnect.tools_t') }}</h2>
            <p>{{ t('c_setupconnect.tools_b') }}</p>
            <p v-if="!host_ready" class="settings-notice">{{ t('c_setupconnect.tools_no_runner') }}</p>
            <form @submit.prevent="saveTools">
                <article v-for="x in tools" :key="x.id" class="bnd-prog" :aria-labelledby="'bnd-tool-' + x.id">
                    <h3 :id="'bnd-tool-' + x.id">{{ x.name }} <StatusBadge :tone="x.state === 'running' ? 'success' : x.state === 'waiting' ? 'warning' : 'neutral'">{{ t(`c_setupconnect.tools_state_${x.state}`) }}</StatusBadge></h3>
                    <p>{{ x.note }}</p>
                    <p class="muted">{{ toolMemory(x) }}</p>
                    <p v-if="x.with.length" class="muted">{{ t('c_setupconnect.tools_with', { names: x.with.map(toolName).join(', ') }) }}</p>
                    <p v-if="x.id === 'chat_calls'" class="muted">{{ t('c_setupconnect.tools_chat_note') }}</p>
                    <RadioGroup v-model="toolWant[x.id]" :name="'tool-' + x.id" :label="x.name" :options="toolOptions(x)" />
                    <template v-if="x.id === 'file_share' && folders">
                        <Field :label="t('c_setupconnect.tools_folders_bind')" :hint="t('c_setupconnect.tools_folders_bind_hint')" :error="stepErrors.folders_bind_address?.[0]">
                            <template #control="{ id, describedBy }"><input :id="id" v-model="net.folders_bind_address" :aria-describedby="describedBy" class="field-input" maxlength="15" autocomplete="off" spellcheck="false"></template>
                        </Field>
                        <Field :label="t('c_setupconnect.tools_folders_net')" :hint="t('c_setupconnect.tools_folders_net_hint')" :error="stepErrors.folders_home_network?.[0]">
                            <template #control="{ id, describedBy }"><input :id="id" v-model="net.folders_home_network" :aria-describedby="describedBy" class="field-input" maxlength="43" autocomplete="off" spellcheck="false"></template>
                        </Field>
                        <p class="muted">{{ t('c_setupconnect.tools_folders_env_note') }}</p>
                    </template>
                </article>
                <p v-if="calls_ready" role="status" class="settings-notice">{{ t('c_setupconnect.tools_calls_ready') }}</p>
                <p class="muted">{{ t('c_setupconnect.tools_site') }} <a v-if="site_href" :href="site_href">{{ t('c_setupconnect.tools_site_open') }}</a></p>
                <p class="muted">{{ t('c_setupconnect.tools_media') }} <a v-if="media_href" :href="media_href">{{ t('c_setupconnect.tools_media_open') }}</a></p>
                <p class="cluster">
                    <a v-if="setup?.back_url" class="btn btn--secondary" :href="setup.back_url">{{ t('c_setupconnect.back') }}</a>
                    <Btn type="submit" variant="primary" :disabled="stepBusy">{{ t('c_setupconnect.continue') }}</Btn>
                </p>
                <p v-if="stepError" role="alert" class="field-error">{{ stepError }}</p>
            </form>
        </section>

        <template v-if="!part">
        <section class="app-setting-card" aria-labelledby="bnd-who">
            <h2 id="bnd-who">{{ t('c_personal.bnd_who') }}</h2>
            <Field v-if="can_node" :label="t('c_personal.bnd_who_label')">
                <template #control="{ id }"><select :id="id" class="select" v-model="scope" :disabled="busy">
                    <option value="me">{{ t('c_personal.bnd_who_me') }}</option>
                    <option value="node">{{ t('c_personal.bnd_who_node') }}</option>
                </select></template>
            </Field>
            <p class="muted">{{ scope === 'node' ? t('c_personal.bnd_who_node_note') : t('c_personal.bnd_who_me_note') }}</p>
            <p class="muted">{{ t('c_personal.bnd_order') }}</p>
            <Btn variant="secondary" :disabled="busy" @click="check()">{{ t('c_personal.bnd_check_all') }}</Btn>
        </section>

        <article v-for="b in sets" :key="b.id" class="app-setting-card" :aria-labelledby="'bnd-' + b.id">
            <h2 :id="'bnd-' + b.id">
                {{ b.name }}
                <StatusBadge :tone="b.installed ? 'success' : 'neutral'">{{ b.installed ? t('c_personal.bnd_badge_on') : t('c_personal.bnd_badge_off') }}</StatusBadge>
            </h2>
            <p>{{ b.note }}</p>
            <p class="muted">{{ stateLine(b) }} {{ nodeLine(b) }}</p>

            <p v-if="scope === 'me'" class="bnd-actions">
                <Btn variant="secondary" v-if="!b.installed" :disabled="busy || b.by === 'kit' || b.by === 'node'" @click="act(b, 'install')">{{ t('c_personal.bnd_add') }}</Btn>
                <Btn variant="secondary" v-else :disabled="busy" @click="act(b, 'remove')">{{ t('c_personal.bnd_remove') }}</Btn>
                <Btn variant="secondary" :disabled="busy" @click="check(b)">{{ t('c_personal.bnd_check') }}</Btn>
            </p>
            <p v-else class="bnd-actions">
                <Btn variant="secondary" :disabled="busy || b.node === 'installed'" @click="act(b, 'install')">{{ t('c_personal.bnd_node_add') }}</Btn>
                <Btn variant="secondary" :disabled="busy || b.node === 'open'" @click="act(b, 'open')">{{ t('c_personal.bnd_node_leave') }}</Btn>
                <Btn variant="secondary" :disabled="busy || b.node === 'blocked'" @click="act(b, 'block')">{{ t('c_personal.bnd_node_block') }}</Btn>
            </p>
            <p class="muted">{{ t('c_personal.bnd_keeps') }} {{ b.keeps }}</p>
            <p v-for="p in programsOf(b)" :key="'uses-' + p.id" class="muted">
                {{ t('c_personal.bnd_prog_uses', { name: p.name, state: healthOf(p).lines.join(' ') }) }}
            </p>

            <template v-if="b.tools.length">
                <h3>{{ t('c_personal.bnd_tools') }}</h3>
                <ul>
                    <li v-for="x in b.tools" :key="x.id"><strong>{{ x.name }}</strong> <span class="muted">{{ toolWhy(x) }}</span></li>
                </ul>
            </template>

            <h3>{{ t('c_personal.bnd_pages') }}</h3>
            <ul>
                <li v-for="p in b.pages" :key="p.href">
                    <Link v-if="b.installed" :href="p.href">{{ p.name }}</Link>
                    <span v-else class="muted">{{ p.name }}</span>
                </li>
            </ul>
            <p v-if="!b.installed" class="muted">{{ t('c_personal.bnd_pages_off') }}</p>

            <template v-if="b.connections.length">
                <h3>{{ t('c_personal.bnd_connections') }}</h3>
                <ul>
                    <li v-for="c in b.connections" :key="c.id">
                        <strong>{{ c.name }}</strong>
                        <StatusBadge :tone="c.made ? 'success' : c.required ? 'warning' : 'neutral'">{{ c.made ? t('c_personal.bnd_conn_made') : c.required ? t('c_personal.bnd_conn_needed') : t('c_personal.bnd_conn_optional') }}</StatusBadge>
                        <span class="muted"> {{ c.why }}</span>
                        <ul v-if="!c.made">
                            <li v-for="p in c.providers" :key="p.id"><Link :href="p.href">{{ t('c_personal.bnd_conn_setup', { name: p.name }) }}</Link></li>
                        </ul>
                    </li>
                </ul>
            </template>

            <section v-if="checks[b.id]" :aria-labelledby="'bnd-check-' + b.id" role="status">
                <h3 :id="'bnd-check-' + b.id">{{ checks[b.id].ok ? t('c_personal.bnd_check_ok') : t('c_personal.bnd_check_missing') }}</h3>
                <ul v-if="checks[b.id].missing.length">
                    <li v-for="(m, i) in checks[b.id].missing" :key="'m' + i">
                        {{ m.text }}
                        <template v-for="l in m.links" :key="l.href + l.name"> <Link :href="l.href">{{ l.name }}</Link></template>
                    </li>
                </ul>
                <template v-if="checks[b.id].works.length">
                    <h4>{{ t('c_personal.bnd_check_works') }}</h4>
                    <ul><li v-for="(w, i) in checks[b.id].works" :key="'w' + i">{{ w }}</li></ul>
                </template>
                <template v-if="checks[b.id].notes.length">
                    <h4>{{ t('c_personal.bnd_check_notes') }}</h4>
                    <ul>
                        <li v-for="(n, i) in checks[b.id].notes" :key="'n' + i">
                            {{ n.text }}
                            <template v-for="l in n.links" :key="l.href + l.name"> <Link :href="l.href">{{ l.name }}</Link></template>
                        </li>
                    </ul>
                </template>
            </section>
        </article>

        <!-- Lane bundles (W-0526): the programs bundles run on the box, with health, measured figures and requests. -->
        <section v-if="programs.length" class="app-setting-card" aria-labelledby="bnd-prog">
            <h2 id="bnd-prog">{{ t('c_personal.bnd_prog_title') }}</h2>
            <p>{{ t('c_personal.bnd_prog_intro') }}</p>
            <p class="muted">{{ can_programs ? t('c_personal.bnd_prog_host_step') : t('c_personal.bnd_prog_operator_only') }}</p>
            <p v-if="host.memory_mb !== null || host.disk_free_gb !== null" class="muted">
                <template v-if="host.memory_mb !== null">{{ t('c_personal.bnd_host_memory', { n: host.memory_mb }) }} </template>
                <template v-if="host.disk_free_gb !== null">{{ t('c_personal.bnd_host_disk', { n: host.disk_free_gb }) }}</template>
            </p>
            <article v-for="p in programs" :key="p.id" class="bnd-prog" :aria-labelledby="'bnd-prog-' + p.id">
                <h3 :id="'bnd-prog-' + p.id">
                    {{ p.name }}
                    <StatusBadge :tone="programTone(healthOf(p).state)">{{ t(`c_personal.bnd_prog_state_${healthOf(p).state}`) }}</StatusBadge>
                    <StatusBadge v-if="healthOf(p).waiting" tone="warning">{{ t(`c_personal.bnd_prog_status_${healthOf(p).waiting.status}`) }}</StatusBadge>
                </h3>
                <p>{{ p.note }}</p>
                <p v-if="p.bundles.length" class="muted">{{ t('c_personal.bnd_prog_used_by', { names: p.bundles.map(x => x.name).join(', ') }) }}</p>
                <ul role="status">
                    <li v-for="(line, i) in healthOf(p).lines" :key="'h' + i">{{ line }}</li>
                    <li v-if="healthOf(p).reported_at" class="muted">{{ t('c_personal.bnd_prog_reported_at', { when: when(healthOf(p).reported_at) }) }}</li>
                </ul>
                <p class="muted">
                    <template v-if="p.figures.memory_kind === 'measured'">{{ t('c_personal.bnd_prog_memory_measured', { n: mb(p.figures.memory_bytes) }) }} {{ t('c_personal.bnd_prog_measured_at', { when: when(p.figures.memory_at) }) }}</template>
                    <template v-else>{{ t('c_personal.bnd_prog_memory_estimate', { n: mb(p.figures.memory_bytes) }) }}</template>
                    <template v-if="p.folders.length">
                        {{ p.figures.disk_kind === 'measured' ? t('c_personal.bnd_prog_disk_measured', { n: mb(p.figures.disk_bytes) }) : t('c_personal.bnd_prog_disk_none') }}
                    </template>
                </p>
                <p class="bnd-actions">
                    <template v-if="can_programs">
                        <Btn variant="secondary" :disabled="busy" @click="askProgram(p, 'start')">{{ t('c_personal.bnd_prog_start') }}</Btn>
                        <Btn variant="secondary" :disabled="busy" @click="askProgram(p, 'stop')">{{ t('c_personal.bnd_prog_stop') }}</Btn>
                        <Btn variant="secondary" :disabled="busy" @click="askProgram(p, 'check')">{{ t('c_personal.bnd_prog_ask') }}</Btn>
                    </template>
                    <Btn variant="secondary" :disabled="busy" @click="checkProgram(p)">{{ t('c_personal.bnd_prog_check') }}</Btn>
                </p>
                <template v-if="p.requests.length">
                    <h4>{{ t('c_personal.bnd_prog_history') }}</h4>
                    <ul>
                        <li v-for="r in p.requests" :key="r.id">
                            {{ t(`c_personal.bnd_prog_action_${r.action}`) }}: {{ t(`c_personal.bnd_prog_status_${r.status}`) }}
                            <span class="muted">{{ when(r.finished_at || r.requested_at) }}<template v-if="r.message">. {{ r.message }}</template></span>
                        </li>
                    </ul>
                </template>
            </article>
        </section>

        <!-- Lane bundle-check (W-0747): the check before an install or a removal. -->
        <BundleCheck :programs="programs" :sets="sets" />

        <section class="app-setting-card" aria-labelledby="bnd-programs">
            <h2 id="bnd-programs">{{ t('c_personal.bnd_programs') }}</h2>
            <p>{{ t('c_personal.bnd_programs_note') }}</p>
            <ul>
                <li v-for="p in bundles" :key="p.id">
                    <strong>{{ p.name }}</strong> <StatusBadge :tone="tone(p.status)">{{ p.status }}</StatusBadge>
                    <span class="muted"> {{ p.parts.join(', ') }}. {{ t('c_personal.bnd_programs_size', { ram: p.ram_mb, disk: p.disk_gb }) }}</span>
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="bnd-ext">
            <h2 id="bnd-ext">{{ t('c_personal.bnd_external') }}</h2>
            <p>{{ t('c_personal.bnd_external_note') }} <Link href="/connections/services">{{ t('c_personal.bnd_external_link') }}</Link></p>
            <ul>
                <li v-for="e in external" :key="e.id">
                    <strong>{{ e.name }}</strong><span class="muted"> {{ e.kind }}</span>
                </li>
            </ul>
        </section>
        </template>
    </NodeFrame>
</template>

<style scoped>
.bnd-actions { display: flex; flex-wrap: wrap; gap: 0.5rem; }
.bnd-prog { margin-top: 1rem; }
.bnd-short { outline: 2px solid var(--danger, currentColor); }
</style>
