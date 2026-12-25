<script setup>
/**
 * Reach this node from outside. The page walks the node operator through a tunnel: make it in the
 * provider's dashboard, paste the token here, then check the address. The box starts the tunnel by
 * itself after Save (W-0616): the page shows where that stands. The two commands are still there
 * for a box that was installed without its helper service.
 * The token goes to the vault. The server never sends it back. Everyone else reads the status.
 */
import { reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useSetupSubmit } from '@/composables/useSetupSubmit';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import ReachCheckStep from '@/Components/Reach/ReachCheckStep.vue';
import CopyValue from '@/Components/Wizard/CopyValue.vue';
import SecretInput from '@/Components/Wizard/SecretInput.vue';
import Icon from '@/Components/Ui/Icon.vue';
import FlowStart from '@/Components/Flows/FlowStart.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { listText } from '@/lib/listText.js';
const lf = useLocaleFormat(); // dates and numbers in the app language

const props = defineProps({
    ready: Boolean, can_manage: Boolean, method: String, host: String, token_stored: Boolean, last_check: Object,
    service_url: String, check_path: String, token_file: String, commands: Object,
    // W-0616: where the tunnel program stands (PublicAccess::tunnel).
    tunnel: { type: Object, default: null },
    // first-run-links (W-0613): the address this node gives other nodes.
    stated_address: String,
    // W-0673: the direct path at home (DirectPath::state).
    direct: { type: Object, default: null },
    // W-0539: the domains this box keeps a DNS key for. With one, the box makes the tunnel by itself.
    key_domains: { type: Array, default: () => [] },
    // Operator order 2026-12-23: the three ways from outside and where each stands (ReachGuide::ways).
    ways: { type: Array, default: () => [] },
    // Lane S2 (wn-reach-check): the newest network check run.
    network_check: { type: Object, default: null },
    // Setup flow S5.1 (W-0781): the step part, its choices, what needs a secure address, and the step prop.
    part: { type: String, default: '' }, choices: { type: Array, default: () => [] }, needs: { type: Array, default: () => [] },
    secure: { type: Boolean, default: false }, setup: { type: Object, default: null },
});
const { t } = useI18n();
const state = ref({ ...props });
const busy = ref(false), error = ref(''), notice = ref('');
const form = ref({ method: props.method || 'tunnel', host: props.host || '', token: '' });

async function call(method, path, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/node/reach${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = j;
        if (done) notice.value = done;
        return true;
    } catch (e) { error.value = e.message; return false; } finally { busy.value = false; }
}
// The typed token is cleared from the page as soon as it is saved.
const save = () => call('POST', '', form.value, t('c_personal.tun_saved')).then(ok => { if (ok) form.value.token = ''; });
/* W-0539: the box makes the tunnel at the provider. The typed key is used one time and cleared from the page at once. */
const maker = ref({ host: props.host || '', key: '' });
async function makeTunnel() {
    const data = { ...maker.value };
    maker.value.key = '';
    if (await call('POST', '/make', data, '')) { notice.value = state.value.said || ''; form.value = { method: 'tunnel', host: state.value.host || '', token: '' }; }
}
const remove = () => call('DELETE', '', null, t('c_personal.tun_removed')).then(ok => { if (ok) form.value = { method: 'tunnel', host: '', token: '' }; });
const check = () => call('POST', '/address-check', null, '');
/* W-0616: the box starts the tunnel by itself. The page reads the state again, and the operator can ask again. */
const reread = async () => { try { const r = await fetch('/node/reach/data', { headers: { Accept: 'application/json' }, credentials: 'same-origin' }); if (r.ok) state.value = { ...state.value, ...(await r.json()) }; } catch { /* the next press reads again */ } };
const askTunnel = action => call('POST', '/tunnel', { action }, t(action === 'stop' ? 'c_personal.tun_auto_asked_stop' : 'c_personal.tun_auto_asked'));
/* One word for the state: a start or stop that waits, else what the box last reported. */
const tunnelKey = tn => (!tn ? 'unknown' : tn.waiting ? (tn.silent ? 'silent' : tn.waiting === 'stop' ? 'stopping' : 'starting') : ['running', 'stopped', 'unhealthy'].includes(tn.state) ? tn.state : 'unknown');
const tunnelLook = k => (k === 'running' ? ['check', 'ok'] : k === 'starting' || k === 'stopping' ? ['clock', 'info'] : k === 'unknown' || k === 'stopped' ? ['minus', 'muted'] : ['alert-triangle', 'warn']);

/* W-0673: the direct path at home. The box starts port 443 by itself; the check runs inside the box. */
const askDirect = action => call('POST', '/direct', { action }, t(action === 'stop' ? 'c_personal.dp_asked_stop' : 'c_personal.dp_asked'));
const checkDirect = () => call('POST', '/direct/check', null, '');
const directKey = sv => (!sv ? 'unknown' : sv.waiting ? (sv.silent ? 'silent' : sv.waiting === 'stop' ? 'stopping' : 'starting') : ['running', 'stopped', 'unhealthy'].includes(sv.state) ? sv.state : 'unknown');
const directStatuses = ['ok', 'no_name', 'no_certificate', 'no_service', 'wrong_certificate', 'wrong_answer'];
const directStatus = s => (directStatuses.includes(s) ? s : 'no_service');
const routerKey = r => (['home', 'other', 'none'].includes(r) ? r : 'unknown');

const WAY_LOOK = { on: ['check', 'ok'], set: ['clock', 'warn'], off: ['minus', 'muted'] };
const anyWay = () => (state.value.ways || []).some(x => x.state !== 'off');

const when = v => (v ? lf.dateTime(v) : '');
const statuses = ['reachable', 'wrong_host', 'certificate', 'not_reachable', 'refused', 'no_address'];
const statusKey = s => (statuses.includes(s) ? s : 'not_reachable');
/* Lane R5: a check result as a mark and a tone, never a colour alone. */
const statusLook = s => (statusKey(s) === 'reachable' ? ['check', 'ok'] : statusKey(s) === 'no_address' ? ['minus', 'muted'] : ['alert-triangle', 'warn']);

/* Setup flow S5.1: one choice, then the address and the token when the choice needs them. Saved through the step. */
const step = reactive({ choice: props.host ? (props.method || 'tunnel') : 'later', host: props.host || '', token: '' });
const { busy: stepBusy, error: stepError, errors: stepErrors, send } = useSetupSubmit(() => props.setup, t);
const isSecure = () => (props.setup?.context ? !!props.setup.context.secure : props.secure);
const saveStep = () => send(step.choice === 'later' ? { choice: 'later' } : { choice: step.choice, host: step.host, token: step.token || null });
</script>

<template>
    <NodeFrame page="node-reach" :title="t('c_personal.tun_title')">
        <template #intro>{{ t('c_personal.tun_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!state.ready" role="status" class="settings-notice">{{ t('c_personal.tun_not_ready') }}</p>

        <!-- Setup flow S5.1 (W-0781): reach from outside the home, as one question. -->
        <section v-if="part === 'reach' && setup" class="app-setting-card" aria-labelledby="tun-setup">
            <h2 id="tun-setup">{{ t('c_setupconnect.reach_ask') }}</h2>
            <p class="muted">{{ isSecure() ? t('c_setupconnect.reach_now_secure') : t('c_setupconnect.reach_now_plain') }}</p>
            <form class="tun-form" @submit.prevent="saveStep">
                <RadioGroup v-model="step.choice" name="reach-choice" :label="t('c_setupconnect.reach_t')" :options="choices.map(c => ({ value: c, label: t(`c_setupconnect.reach_${c}`) }))" />
                <template v-if="step.choice !== 'later'">
                    <Field :label="t('c_setupconnect.reach_host')" :hint="t('c_setupconnect.reach_host_hint')" :error="stepErrors.host?.[0]">
                        <template #control="{ id, describedBy }"><input :id="id" v-model="step.host" :aria-describedby="describedBy" class="field-input" type="text" required maxlength="300" autocomplete="off" spellcheck="false"></template>
                    </Field>
                    <SecretInput v-if="step.choice === 'tunnel'" v-model="step.token" :label="t('c_setupconnect.reach_token')" :hint="t('c_setupconnect.reach_token_hint')" :error="stepErrors.token?.[0]" name="reach-step-token" />
                    <p v-if="step.choice === 'tunnel'" class="muted">{{ t('c_setupconnect.reach_runner_note') }}</p>
                </template>
                <h3>{{ t('c_setupconnect.reach_needs_t') }}</h3>
                <ul class="tun-list"><li v-for="n in needs" :key="n">{{ t(`c_setupconnect.reach_need_${n}`) }}</li></ul>
                <div class="cluster">
                    <a v-if="setup.back_url" class="btn btn--secondary" :href="setup.back_url">{{ t('c_setupconnect.back') }}</a>
                    <Btn type="submit" variant="primary" :disabled="stepBusy">{{ t('c_setupconnect.continue') }}</Btn>
                </div>
                <p v-if="stepError" role="alert" class="field-error">{{ stepError }}</p>
            </form>
        </section>

        <!-- The management page body. A step part shows the step form only, so a rehearsal cannot save through /node/reach. -->
        <template v-if="!part">
        <!-- Operator order 2026-12-23: what this is for (the intro), where the three ways stand, and the first act as one button. -->
        <section class="app-setting-card" aria-labelledby="tun-first" data-first-screen>
            <h2 id="tun-first">{{ t('c_boxpages.rch_first_t') }}</h2>
            <ul class="tun-ways">
                <li v-for="x in state.ways || []" :key="x.id" :data-way="x.id">
                    <span class="frame-chip" :class="'frame-chip--' + WAY_LOOK[x.state][1]"><Icon :name="WAY_LOOK[x.state][0]" size="sm" />{{ t(`c_boxpages.rch_state_${x.state}`) }}</span>
                    <span><strong>{{ t(`c_boxpages.rch_way_${x.id}`) }}</strong><template v-if="x.name && x.state !== 'off'"> · <span data-no-i18n>{{ x.name }}</span></template><br><span class="muted">{{ t(`c_boxpages.rch_way_${x.id}_d`) }}</span></span>
                </li>
            </ul>
            <FlowStart surface="node.reach" flow="reach-box" :may="!!state.can_manage" :label="anyWay() ? t('c_boxpages.rch_start_more') : t('c_boxpages.rch_start')" />
            <p v-if="!state.can_manage" class="muted">{{ t('c_personal.tun_operator_only') }}</p>
        </section>

        <section class="app-setting-card" aria-labelledby="tun-now">
            <h2 id="tun-now">{{ t('c_personal.tun_now_title') }}</h2>
            <p v-if="!state.host">{{ t('c_personal.tun_now_none') }}</p>
            <dl v-else class="tun">
                <dt>{{ t('c_personal.tun_address') }}</dt>
                <dd><strong data-no-i18n>https://{{ state.host }}</strong></dd>
                <dt>{{ t('c_personal.tun_way') }}</dt>
                <dd>{{ t(`c_personal.tun_way_${state.method}`) }}</dd>
                <template v-if="state.method === 'tunnel'">
                    <dt>{{ t('c_personal.tun_token') }}</dt>
                    <dd>{{ state.token_stored ? t('c_personal.tun_token_stored') : t('c_personal.tun_token_missing') }}</dd>
                </template>
                <dt>{{ t('c_personal.tun_last_check') }}</dt>
                <dd>
                    <template v-if="state.last_check">
                        <span class="frame-chip" :class="'frame-chip--' + statusLook(state.last_check.status)[1]"><Icon :name="statusLook(state.last_check.status)[0]" size="sm" />{{ t(`c_personal.tun_status_${statusKey(state.last_check.status)}`) }}</span> {{ when(state.last_check.at) }}
                    </template>
                    <template v-else>{{ t('c_personal.tun_never_checked') }}</template>
                </dd>
            </dl>
            <!-- first-run-links (W-0613): the saved address is the one other nodes are told. -->
            <p v-if="state.stated_address" class="muted">{{ t('c_personal.frl_stated_address', { address: state.stated_address }) }}</p>
            <p v-else class="muted">{{ t('c_personal.frl_stated_none') }}</p>
        </section>

        <!-- Lane S2 (wn-reach-check): the network check. The operator runs it; everyone reads the newest run. -->
        <section class="app-setting-card">
            <ReachCheckStep :autostart="false" :show-continue="false" :initial="state.network_check || null" :heading-level="3" :can-run="!!state.can_manage" />
        </section>

        <!-- W-0673: the direct path at home. Everyone reads it; the operator starts port 443 and runs the check. -->
        <section v-if="state.direct" class="app-setting-card" aria-labelledby="dp-title" data-direct-path>
            <h2 id="dp-title">{{ t('c_personal.dp_title') }}</h2>
            <p class="muted">{{ t('c_personal.dp_intro') }}</p>
            <p v-if="!state.direct.name">{{ t('c_personal.dp_no_name') }}</p>
            <template v-else>
                <dl class="tun">
                    <dt>{{ t('c_personal.dp_name') }}</dt>
                    <dd><strong data-no-i18n>{{ state.direct.name }}</strong></dd>
                    <dt>{{ t('c_personal.dp_home_address') }}</dt>
                    <dd><span v-if="state.direct.home_address" data-no-i18n>{{ state.direct.home_address }}</span><template v-else>{{ t('c_personal.dp_no_home_address') }} <a href="/node/zone">{{ t('c_personal.dp_zone_link') }}</a></template></dd>
                    <dt>{{ t('c_personal.dp_cert_title') }}</dt>
                    <dd>
                        <span v-if="state.direct.certificate" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.dp_cert_good', { date: when(state.direct.certificate.expires_at) }) }}</span>
                        <template v-else><span class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.dp_cert_none') }}</span> {{ t('c_personal.dp_cert_how') }} <a href="/settings/domains">{{ t('c_personal.dp_domains_link') }}</a></template>
                    </dd>
                    <dt>{{ t('c_personal.dp_service_title') }}</dt>
                    <dd><span class="frame-chip" :class="'frame-chip--' + tunnelLook(directKey(state.direct.service))[1]" :data-direct="directKey(state.direct.service)"><Icon :name="tunnelLook(directKey(state.direct.service))[0]" size="sm" />{{ t(`c_personal.dp_service_${directKey(state.direct.service)}`) }}</span></dd>
                </dl>
                <template v-if="state.direct.router">
                    <h3>{{ t('c_personal.dp_router_title') }}</h3>
                    <p class="muted">{{ t('c_personal.dp_router_note') }}</p>
                    <CopyValue :label="t('c_personal.dp_name')" :value="state.direct.router.name" />
                    <CopyValue :label="t('c_personal.dp_home_address')" :value="state.direct.router.address" />
                    <p><a href="/node/local-names">{{ t('c_personal.lcn_link') }}</a></p>
                    <p><a href="/node/exposed">{{ t('c_personal.exp_link') }}</a></p>
                    <p><a href="/node/network">{{ t('c_personal.pvn_link') }}</a></p>
                    <p><a href="/node/my-devices">{{ t('c_personal.pdv_link') }}</a></p>
                    <details>
                        <summary>{{ t('c_personal.dp_router_lines') }}</summary>
                        <CopyValue :label="t('c_personal.dp_router_hosts')" :value="state.direct.router.hosts" />
                        <CopyValue :label="t('c_personal.dp_router_dnsmasq')" :value="state.direct.router.dnsmasq" />
                        <CopyValue :label="t('c_personal.dp_router_unbound')" :value="state.direct.router.unbound" />
                    </details>
                </template>
                <div v-if="state.can_manage" class="cluster">
                    <Btn variant="secondary" :disabled="busy" @click="askDirect('start')">{{ t('c_personal.dp_start') }}</Btn>
                    <Btn v-if="directKey(state.direct.service) === 'running'" variant="ghost" :disabled="busy" @click="askDirect('stop')">{{ t('c_personal.dp_stop') }}</Btn>
                    <Btn variant="secondary" :disabled="busy" @click="checkDirect">{{ t('c_personal.dp_check') }}</Btn>
                </div>
                <div v-if="state.direct.last_check" role="status" class="tun-result" :data-direct-check="directStatus(state.direct.last_check.status)">
                    <p><span class="frame-chip" :class="directStatus(state.direct.last_check.status) === 'ok' ? 'frame-chip--ok' : 'frame-chip--warn'"><Icon :name="directStatus(state.direct.last_check.status) === 'ok' ? 'check' : 'alert-triangle'" size="sm" />{{ t(`c_personal.dp_status_${directStatus(state.direct.last_check.status)}`) }}</span> {{ when(state.direct.last_check.at) }}</p>
                    <p>{{ t(`c_personal.dp_router_${routerKey(state.direct.last_check.router)}`) }}</p>
                </div>
                <details v-if="state.direct.commands" :open="directKey(state.direct.service) === 'silent'">
                    <summary>{{ t('c_personal.dp_hand_title') }}</summary>
                    <ol class="tun-list">
                        <li><CopyValue :label="t('c_personal.dp_cmd_list')" :value="state.direct.commands.list" /></li>
                        <li><CopyValue :label="t('c_personal.dp_cmd_start')" :value="state.direct.commands.start" /></li>
                    </ol>
                </details>
            </template>
            <p class="muted">{{ t('c_personal.dp_outside_note') }}</p>
        </section>

        <template v-if="state.can_manage">
            <section class="app-setting-card" aria-labelledby="tun-ways">
                <h2 id="tun-ways">{{ t('c_personal.tun_ways_title') }}</h2>
                <p class="muted">{{ t('c_personal.tun_ways_note') }}</p>
                <ul class="tun-list">
                    <li><strong>{{ t('c_personal.tun_way_tunnel') }}.</strong> {{ t('c_personal.tun_way_tunnel_note') }}</li>
                    <li><strong>{{ t('c_personal.tun_way_relay') }}.</strong> {{ t('c_personal.tun_way_relay_note') }}</li>
                    <li><strong>{{ t('c_personal.tun_way_address') }}.</strong> {{ t('c_personal.tun_way_address_note') }}</li>
                </ul>
                <p class="muted">{{ t('c_personal.tun_login_note') }}</p>
            </section>

            <!-- W-0539: the short way. The box makes the tunnel, the DNS record and the token by itself. -->
            <section v-if="state.ready" class="app-setting-card" aria-labelledby="tmk-title" data-tunnel-maker>
                <h2 id="tmk-title">{{ t('c_personal.tmk_title') }}</h2>
                <p class="muted">{{ t('c_personal.tmk_note') }}</p>
                <p v-if="(state.key_domains || []).length">{{ t('c_personal.tmk_has_key') }} <strong data-no-i18n>{{ listText(state.key_domains) }}</strong></p>
                <form class="tun-form" @submit.prevent="makeTunnel">
                    <Field :label="t('c_personal.tun_host_label')">
                        <template #control="{ id }"><input :id="id" v-model="maker.host" class="field-input" type="text" required maxlength="300" autocomplete="off" spellcheck="false" data-no-i18n placeholder="home.example.org"></template>
                    </Field>
                    <SecretInput v-model="maker.key" :label="t('c_personal.tmk_key')" :hint="t('c_personal.tmk_key_note')" name="reach-make-key" />
                    <div class="cluster"><Btn type="submit" variant="primary" :disabled="busy">{{ busy ? t('c_personal.tmk_making') : t('c_personal.tmk_make') }}</Btn></div>
                </form>
                <p class="muted">{{ t('c_personal.tmk_by_hand') }}</p>
            </section>

            <section class="app-setting-card" aria-labelledby="tun-step1">
                <h2 id="tun-step1">{{ t('c_personal.tun_step1_title') }}</h2>
                <p class="muted">{{ t('c_personal.tun_step1_note') }}</p>
                <ol class="tun-list">
                    <li>{{ t('c_personal.tun_step1_a') }}</li>
                    <li>{{ t('c_personal.tun_step1_b') }}</li>
                    <li>{{ t('c_personal.tun_step1_c') }}</li>
                    <li>{{ t('c_personal.tun_step1_d') }}</li>
                    <li>{{ t('c_personal.tun_step1_e') }}</li>
                </ol>
                <CopyValue v-if="state.service_url" :label="t('c_boxspace.reach_service_url')" :value="state.service_url" />
                <div class="wz-links"><a class="btn btn--ghost" href="/connections/setup/public_access"><Icon name="list-checks" size="sm" />{{ t('c_boxspace.reach_guided') }}</a></div>
            </section>

            <section class="app-setting-card" aria-labelledby="tun-step2">
                <h2 id="tun-step2">{{ t('c_personal.tun_step2_title') }}</h2>
                <p class="muted">{{ t('c_personal.tun_step2_note') }}</p>
                <form v-if="state.ready" class="tun-form" @submit.prevent="save">
                    <Field :label="t('c_personal.tun_way')">
                        <template #control="{ id }"><select :id="id" class="select" v-model="form.method">
                            <option value="tunnel">{{ t('c_personal.tun_way_tunnel') }}</option>
                            <option value="relay">{{ t('c_personal.tun_way_relay') }}</option>
                            <option value="address">{{ t('c_personal.tun_way_address') }}</option>
                        </select></template>
                    </Field>
                    <Field :label="t('c_personal.tun_host_label')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.host" type="text" required maxlength="300" autocomplete="off" spellcheck="false" data-no-i18n placeholder="home.example.org"></template>
                    </Field>
                    <SecretInput v-if="form.method === 'tunnel'" v-model="form.token" :label="t('c_personal.tun_token_label')" name="reach-token" />
                    <p v-if="form.method === 'tunnel'" class="muted">{{ state.token_stored ? t('c_personal.tun_token_keep_note') : t('c_personal.tun_token_note') }}</p>
                    <div class="cluster">
                        <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.tun_save') }}</Btn>
                        <Btn variant="ghost" v-if="state.host" :disabled="busy" @click="remove">{{ t('c_personal.tun_remove') }}</Btn>
                    </div>
                </form>
            </section>

            <section v-if="state.method === 'tunnel'" class="app-setting-card" aria-labelledby="tun-step3">
                <h2 id="tun-step3">{{ t('c_personal.tun_auto_title') }}</h2>
                <p class="muted">{{ t('c_personal.tun_auto_note') }}</p>
                <div role="status" class="tun-result" :data-tunnel="tunnelKey(state.tunnel)">
                    <p><span class="frame-chip" :class="'frame-chip--' + tunnelLook(tunnelKey(state.tunnel))[1]"><Icon :name="tunnelLook(tunnelKey(state.tunnel))[0]" size="sm" />{{ t(`c_personal.tun_auto_${tunnelKey(state.tunnel)}`) }}</span></p>
                    <p v-for="(line, i) in state.tunnel?.lines || []" :key="i" class="muted">{{ line }}</p>
                </div>
                <div class="cluster">
                    <Btn variant="secondary" :disabled="busy" @click="reread"><Icon name="refresh-cw" size="sm" />{{ t('c_personal.tun_auto_reread') }}</Btn>
                    <Btn v-if="state.can_manage && state.token_stored" variant="secondary" :disabled="busy" @click="askTunnel('start')">{{ t('c_personal.tun_auto_start') }}</Btn>
                    <Btn v-if="state.can_manage && state.token_stored && tunnelKey(state.tunnel) === 'running'" variant="ghost" :disabled="busy" @click="askTunnel('stop')">{{ t('c_personal.tun_auto_stop') }}</Btn>
                </div>
                <!-- A box installed without its helper service: the same two steps by hand. -->
                <details :open="tunnelKey(state.tunnel) === 'silent'" data-tunnel-by-hand>
                    <summary>{{ t('c_personal.tun_hand_title') }}</summary>
                    <p class="muted">{{ t('c_personal.tun_hand_note') }}</p>
                    <ol class="tun-list">
                        <li><CopyValue v-if="state.commands?.write" :label="t('c_personal.tun_step3_a')" :value="state.commands.write" :hint="t('c_personal.tun_step3_a_or', { file: state.token_file })" /></li>
                        <li><CopyValue v-if="state.commands?.start" :label="t('c_personal.tun_step3_b')" :value="state.commands.start" /></li>
                        <li><CopyValue v-if="state.commands?.logs" :label="t('c_personal.tun_step3_c')" :value="state.commands.logs" /></li>
                    </ol>
                    <p class="muted">{{ t('c_personal.tun_step3_stop') }}</p>
                    <CopyValue v-if="state.commands?.stop" :label="t('c_boxspace.reach_stop')" :value="state.commands.stop" />
                    <CopyValue v-if="state.commands?.remove" :label="t('c_boxspace.reach_remove')" :value="state.commands.remove" />
                </details>
            </section>

            <section class="app-setting-card" aria-labelledby="tun-step4">
                <h2 id="tun-step4">{{ t('c_personal.tun_step4_title') }}</h2>
                <p class="muted">{{ t('c_personal.tun_step4_note') }}</p>
                <Btn variant="secondary" :disabled="busy || !state.host" @click="check">{{ t('c_personal.tun_check_now') }}</Btn>
                <div v-if="state.checked" role="status" class="tun-result">
                    <p><span class="frame-chip" :class="'frame-chip--' + statusLook(state.checked.status)[1]"><Icon :name="statusLook(state.checked.status)[0]" size="sm" />{{ t(`c_personal.tun_status_${statusKey(state.checked.status)}`) }}</span></p>
                    <p>{{ t(`c_personal.tun_help_${statusKey(state.checked.status)}`) }}</p>
                    <p v-if="state.checked.detail" class="muted">{{ t('c_personal.tun_answer_code_fmt', { code: state.checked.detail }) }}</p>
                </div>
            </section>
        </template>
        </template>
    </NodeFrame>
</template>

<style scoped>
.tun { display: grid; grid-template-columns: minmax(8rem, max-content) 1fr; gap: 0.25rem 1rem; margin: 0; }
.tun dt { font-weight: 600; } .tun dd { margin: 0; overflow-wrap: anywhere; }
.tun-list { display: grid; gap: 0.5rem; padding-inline-start: 1.25rem; margin: 0.5rem 0; }
.tun-ways { display: grid; gap: var(--space-3); list-style: none; padding: 0; margin-block: var(--space-3); }
.tun-ways li { display: grid; grid-template-columns: 9rem minmax(0, 1fr); gap: var(--space-2); align-items: start; }
.tun-ways .frame-chip { justify-self: start; }
.tun-form { display: grid; gap: 0.75rem; margin-block-start: 0.75rem; }
.tun-form label { display: grid; gap: 0.25rem; }
.tun-result { margin-block-start: 0.75rem; }
@media (max-width: 30rem) { .tun { grid-template-columns: 1fr; } }
@media (max-width: 30rem) { .tun-ways li { grid-template-columns: 1fr; } }
</style>
