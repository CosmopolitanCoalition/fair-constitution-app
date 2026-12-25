<script setup>
import SortedRows from '@/Components/Ui/SortedRows.vue';
import SortTh from '@/Components/Ui/SortTh.vue';
import { vStackTable } from '@/lib/stackTable.js'; // lane F29-W3: the narrow form of the tables below
/**
 * The Machines and network page (lane monitoring, W-0724 and W-0739).
 *
 * It shows the open Zabbix problems and the network devices (UniFi, and devices the box watches itself over SNMP, W-0849) of every source the person sees, with each
 * device online or offline and a tree of how the devices connect. The large view makes the text
 * bigger so the page reads on a TV. The person who made a connection changes its priority table,
 * who gets its tasks, its protected networks and its push address. Nothing on the page shows a key.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import NetworkMap from '@/Components/Personal/NetworkMap.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { listText } from '@/lib/listText.js';

const props = defineProps({ ready: Boolean, sources: Array, owners: Array, setup: Object });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const sources = ref(props.sources || []);
const large = ref(false);
const busy = ref(false), error = ref(''), notice = ref('');
// A push secret is shown once, right after it is made, and only in this page's memory.
const freshSecret = ref({});
const networkText = ref(Object.fromEntries((props.sources || []).map(s => [s.id, (s.networks || []).join(', ')])));

const SEVERITY_KEYS = ['c_personal.mon_sev_0', 'c_personal.mon_sev_1', 'c_personal.mon_sev_2', 'c_personal.mon_sev_3', 'c_personal.mon_sev_4', 'c_personal.mon_sev_5'];
const UNIFI_ROWS = { device_offline: 'c_personal.mon_row_device_offline', wan_down: 'c_personal.mon_row_wan_down', port_down: 'c_personal.mon_row_port_down', unknown_client: 'c_personal.mon_row_unknown_client' };
const PRIORITY_KEYS = { 0: 'c_personal.mon_p0', 1: 'c_personal.mon_p1', 2: 'c_personal.mon_p2', 3: 'c_personal.mon_p3' };
const KIND_KEYS = { gateway: 'c_personal.mon_kind_gateway', switch: 'c_personal.mon_kind_switch', access_point: 'c_personal.mon_kind_access_point', port: 'c_personal.mon_kind_port', other: 'c_personal.mon_kind_other' };
const TITLE_KEYS = { zabbix: 'c_personal.mon_zabbix_title', unifi: 'c_personal.mon_unifi_title', snmp: 'c_personal.mon_snmp_title' };
const STATE_KEYS = { online: 'c_personal.mon_state_online', offline: 'c_personal.mon_state_offline', unknown: 'c_personal.mon_state_unknown' };
const WAN_KEYS = { up: 'c_personal.mon_wan_up', down: 'c_personal.mon_wan_down', unknown: 'c_personal.mon_wan_unknown' };
const OWNER_KEYS = { person: 'c_personal.mon_owner_person', household: 'c_personal.mon_owner_household', organization: 'c_personal.mon_owner_organization' };

const empty = computed(() => !sources.value.length);

function rowLabel(source, key) {
    return source.kind === 'zabbix' ? t(SEVERITY_KEYS[Number(key)] || SEVERITY_KEYS[0]) : t(UNIFI_ROWS[key] || UNIFI_ROWS.device_offline);
}
function ownerLabel(o) {
    return o.type === 'person' ? t('c_personal.mon_owner_me') : `${t(OWNER_KEYS[o.type])}: ${o.name}`;
}
function ownerValue(source) {
    return `${source.owner_type}:${source.owner_id}`;
}
function when(value) {
    if (!value) return '';
    const d = new Date(value);
    return Number.isNaN(d.getTime()) ? String(value) : localeFmt.dateTime(d);
}
/** The tree as rows with a depth, so it draws as an indented list that fits any screen. */
function flatten(nodes, depth = 0, out = []) {
    for (const n of nodes || []) {
        out.push({ ...n, depth });
        flatten(n.children, depth + 1, out);
    }
    return out;
}
async function request(path, method, data) {
    const r = await csrfFetch(path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}
function put(one) {
    sources.value = sources.value.map(s => (s.id === one.id ? one : s));
}
async function act(fn, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try { await fn(); if (done) notice.value = done; } catch (e) { error.value = e.message || t('c_personal.failed'); } finally { busy.value = false; }
}
// The state of the machines and devices is read again while the page is in front, so a display on a wall stays right.
// The fields the keeper may be changing are left as they are.
const READ_AGAIN_MS = 20000;
let timer = null;
async function readAgain() {
    if (busy.value || document.hidden) return;
    try {
        const fresh = (await request('/machines/data', 'GET')).sources || [];
        const kept = Object.fromEntries(sources.value.map(s => [s.id, s]));
        sources.value = fresh.map(s => (kept[s.id] ? { ...s, priorities: kept[s.id].priorities, networks: kept[s.id].networks } : s));
    } catch { /* The next read tries again. The page keeps what it shows. */ }
}
onMounted(() => { timer = setInterval(readAgain, READ_AGAIN_MS); });
onBeforeUnmount(() => clearInterval(timer));
const refresh = () => act(async () => { const j = await request('/machines/data', 'GET'); sources.value = j.sources || []; });
const pollNow = s => act(async () => put(await request(`/machines/${s.id}/poll`, 'POST')), t('c_personal.mon_read_done'));
const savePriorities = s => act(async () => put(await request(`/machines/${s.id}/priorities`, 'PUT', { priorities: s.priorities })), t('c_personal.mon_saved'));
function saveOwner(s, value) {
    const [type, id] = String(value).split(':');
    return act(async () => put(await request(`/machines/${s.id}/owner`, 'PUT', { owner_type: type, owner_id: id })), t('c_personal.mon_saved'));
}
function saveNetworks(s) {
    const networks = String(networkText.value[s.id] || '').split(',').map(x => x.trim()).filter(Boolean);
    return act(async () => put(await request(`/machines/${s.id}/networks`, 'PUT', { networks })), t('c_personal.mon_saved'));
}
const markKnown = (s, c) => act(async () => put(await request(`/machines/${s.id}/clients/${c.id}/known`, 'POST')), t('c_personal.mon_saved'));
const makeSecret = s => act(async () => {
    const j = await request(`/machines/${s.id}/push-secret`, 'POST');
    freshSecret.value = { ...freshSecret.value, [s.id]: j.secret };
    put(await request(`/machines/${s.id}`, 'GET'));
}, t('c_personal.mon_push_made'));
const dropSecret = s => act(async () => {
    put(await request(`/machines/${s.id}/push-secret`, 'DELETE'));
    freshSecret.value = { ...freshSecret.value, [s.id]: null };
}, t('c_personal.mon_push_off'));
</script>

<template>
    <PageScaffold :title="t('c_personal.mon_title')">
        <template #intro>{{ t('c_personal.mon_intro') }}</template>
        <div :class="['mon', { 'mon--large': large }]">
            <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
            <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
            <div class="cluster">
                <Btn variant="secondary" :pressed="large" @click="large = !large">{{ t('c_personal.mon_large') }}</Btn>
                <Btn variant="secondary" :disabled="busy" @click="refresh">{{ t('c_personal.mon_refresh') }}</Btn>
            </div>

            <section v-if="!ready || empty" class="app-setting-card" aria-labelledby="mon-none">
                <h2 id="mon-none">{{ t('c_personal.mon_none_title') }}</h2>
                <p>{{ t('c_personal.mon_none_body') }}</p>
                <div class="cluster">
                    <Btn as="a" variant="primary" :href="setup.snmp">{{ t('c_personal.mon_setup_snmp') }}</Btn>
                    <Btn as="a" variant="primary" :href="setup.zabbix">{{ t('c_personal.mon_setup_zabbix') }}</Btn>
                    <Btn as="a" variant="primary" :href="setup.unifi">{{ t('c_personal.mon_setup_unifi') }}</Btn>
                </div>
                <p class="muted">{{ t('c_personal.mon_syslog') }}</p>
            </section>

            <details v-if="ready && !empty" class="app-setting-card">
                <summary>{{ t('c_personal.mon_add') }}</summary>
                <div class="cluster">
                    <Btn as="a" variant="secondary" :href="setup.snmp">{{ t('c_personal.mon_setup_snmp') }}</Btn>
                    <Btn as="a" variant="secondary" :href="setup.unifi">{{ t('c_personal.mon_setup_unifi') }}</Btn>
                    <Btn as="a" variant="secondary" :href="setup.zabbix">{{ t('c_personal.mon_setup_zabbix') }}</Btn>
                </div>
            </details>

            <section v-for="s in sources" :key="s.id" class="app-setting-card" :aria-labelledby="`mon-${s.id}`">
                <h2 :id="`mon-${s.id}`">{{ t(TITLE_KEYS[s.kind] || TITLE_KEYS.unifi) }} · {{ s.provider }}</h2>
                <p role="status">
                    <span class="settings-pill">{{ s.last_status === 'failed' ? t('c_personal.mon_status_failed') : (s.last_status === 'ok' ? t('c_personal.mon_status_ok') : t('c_personal.mon_status_waiting')) }}</span>
                    <span v-if="s.last_status === 'failed' && s.last_message"> {{ s.last_message }}</span>
                    <span v-if="s.polled_at" class="muted"> · {{ t('c_personal.mon_read_at', { when: when(s.polled_at) }) }}</span>
                </p>
                <div v-if="s.keeper" class="cluster"><Btn variant="secondary" :disabled="busy" @click="pollNow(s)">{{ t('c_personal.mon_read_now') }}</Btn></div>

                <template v-if="s.kind === 'zabbix'">
                    <h3>{{ t('c_personal.mon_problems_title') }}</h3>
                    <p v-if="!s.problems.length" class="muted">{{ t('c_personal.mon_problems_none') }}</p>
                    <ul class="settings-list">
                        <li v-for="p in s.problems" :key="p.id">
                            <strong>{{ p.host }}</strong> · {{ p.name }}
                            <span class="settings-pill">{{ t(SEVERITY_KEYS[p.severity] || SEVERITY_KEYS[0]) }}</span>
                            <span class="settings-pill">{{ p.status === 'open' ? t('c_personal.mon_problem_open') : t('c_personal.mon_problem_resolved') }}</span>
                            <br><span class="muted">{{ t('c_personal.mon_problem_since', { when: when(p.opened_at) }) }}<template v-if="p.task_id"> · {{ t('c_personal.mon_problem_task') }}</template></span>
                        </li>
                    </ul>
                </template>

                <template v-else>
                    <template v-if="s.kind === 'unifi'">
                        <h3>{{ t('c_personal.mon_wan_title') }}</h3>
                        <p><span class="settings-pill">{{ t(WAN_KEYS[s.wan] || WAN_KEYS.unknown) }}</span></p>
                    </template>

                    <h3>{{ t('c_personal.mon_tree_title') }}</h3>
                    <p v-if="!s.tree.length" class="muted">{{ t('c_personal.mon_devices_none') }}</p>
                    <NetworkMap v-if="s.kind === 'unifi'" :tree="s.tree" :kind-keys="KIND_KEYS" :state-keys="STATE_KEYS" />
                    <ul class="mon-tree" :aria-label="t('c_personal.mon_tree_title')">
                        <li v-for="n in flatten(s.tree)" :key="n.id" :style="{ paddingInlineStart: `${n.depth * 1.5}em` }">
                            <span aria-hidden="true">{{ n.depth ? '└ ' : '' }}</span>
                            <strong>{{ n.name }}</strong> · {{ t(KIND_KEYS[n.kind] || KIND_KEYS.other) }}
                            <span :class="['settings-pill', n.state === 'offline' ? 'mon-off' : '']">{{ t(STATE_KEYS[n.state] || STATE_KEYS.unknown) }}</span>
                        </li>
                    </ul>

                    <h3>{{ t('c_personal.mon_devices_title') }}</h3>
                    <SortedRows :rows="s.devices" v-slot="{ rows: sortedRows, sort: tableSort }"><table v-stack-table class="mon-table">
                        <thead><tr><SortTh :sort="tableSort" col="name" scope="col">{{ t('c_personal.mon_col_name') }}</SortTh><SortTh :sort="tableSort" col="kind" :value="(d) => t(KIND_KEYS[d.kind] || KIND_KEYS.other)" scope="col">{{ t('c_personal.mon_col_kind') }}</SortTh><SortTh :sort="tableSort" col="state" :value="(d) => t(STATE_KEYS[d.state] || STATE_KEYS.unknown)" scope="col">{{ t('c_personal.mon_col_state') }}</SortTh></tr></thead>
                        <tbody>
                            <tr v-for="d in sortedRows" :key="d.id">
                                <td>{{ d.name }}</td>
                                <td>{{ t(KIND_KEYS[d.kind] || KIND_KEYS.other) }}</td>
                                <td>{{ t(STATE_KEYS[d.state] || STATE_KEYS.unknown) }}</td>
                            </tr>
                        </tbody>
                    </table></SortedRows>

                    <template v-if="s.kind === 'unifi'">
                    <h3>{{ t('c_personal.mon_clients_title') }}</h3>
                    <p>{{ t('c_personal.mon_clients_body') }}</p>
                    <form v-if="s.keeper" class="cluster" @submit.prevent="saveNetworks(s)">
                        <Field :label="t('c_personal.mon_networks')">
                            <template #control="{ id }"><input :id="id" v-model="networkText[s.id]" class="field-input" type="text" maxlength="400"></template>
                        </Field>
                        <Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_personal.mon_save') }}</Btn>
                    </form>
                    <p v-if="!s.clients.length" class="muted">{{ t('c_personal.mon_clients_none') }}</p>
                    <ul class="settings-list">
                        <li v-for="c in s.clients" :key="c.id">
                            <strong>{{ c.name || t('c_personal.mon_client_unnamed') }}</strong> · {{ c.network }}
                            <span class="settings-pill">{{ c.known ? t('c_personal.mon_client_known') : t('c_personal.mon_client_unknown') }}</span>
                            <Btn v-if="s.keeper && !c.known" size="sm" variant="secondary" :disabled="busy" @click="markKnown(s, c)">{{ t('c_personal.mon_client_mark') }}</Btn>
                        </li>
                    </ul>
                    </template>
                </template>

                <template v-if="s.keeper">
                    <h3>{{ t('c_personal.mon_priorities_title') }}</h3>
                    <p>{{ t('c_personal.mon_priorities_body') }}</p>
                    <form @submit.prevent="savePriorities(s)">
                        <div class="cluster">
                            <Field v-for="(value, key) in s.priorities" :key="key" :label="rowLabel(s, key)">
                                <template #control="{ id }">
                                    <select :id="id" v-model.number="s.priorities[key]" class="field-input">
                                        <option v-for="p in [1, 2, 3, 0]" :key="p" :value="p">{{ t(PRIORITY_KEYS[p]) }}</option>
                                    </select>
                                </template>
                            </Field>
                        </div>
                        <div class="cluster"><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.mon_save') }}</Btn></div>
                    </form>

                    <h3>{{ t('c_personal.mon_owner_title') }}</h3>
                    <p>{{ t('c_personal.mon_owner_body') }}</p>
                    <Field :label="t('c_personal.mon_owner_pick')">
                        <template #control="{ id }">
                            <select :id="id" class="field-input" :value="ownerValue(s)" :disabled="busy" @change="e => saveOwner(s, e.target.value)">
                                <option v-for="o in owners" :key="`${o.type}:${o.id}`" :value="`${o.type}:${o.id}`">{{ ownerLabel(o) }}</option>
                            </select>
                        </template>
                    </Field>

                    <template v-if="s.kind === 'zabbix' && s.push">
                        <h3>{{ t('c_personal.mon_push_title') }}</h3>
                        <p>{{ t('c_personal.mon_push_body') }}</p>
                        <p><code>{{ s.push.path }}</code></p>
                        <p class="muted">{{ t('c_personal.mon_push_fields', { fields: listText(Object.values(s.push.fields)) }) }}</p>
                        <p v-if="s.push.on" class="muted">{{ t('c_personal.mon_push_hint', { hint: s.push.hint }) }}</p>
                        <Field v-if="freshSecret[s.id]" :label="t('c_personal.mon_push_secret')" :hint="t('c_personal.mon_push_once')">
                            <template #control="{ id }"><input :id="id" class="field-input" type="text" readonly :value="freshSecret[s.id]"></template>
                        </Field>
                        <div class="cluster">
                            <Btn variant="secondary" :disabled="busy" @click="makeSecret(s)">{{ s.push.on ? t('c_personal.mon_push_replace') : t('c_personal.mon_push_make') }}</Btn>
                            <Btn v-if="s.push.on" variant="danger" :disabled="busy" @click="dropSecret(s)">{{ t('c_personal.mon_push_drop') }}</Btn>
                        </div>
                    </template>
                </template>
            </section>
        </div>
    </PageScaffold>
</template>

<style scoped>
.mon--large { font-size: 1.5rem; }
.mon-tree { list-style: none; padding: 0; margin: 0 0 1rem; }
.mon-tree li { padding-block: 0.25em; overflow-wrap: anywhere; }
.mon-off { font-weight: 700; }
.mon-table { width: 100%; border-collapse: collapse; }
.mon-table th, .mon-table td { text-align: start; padding: 0.25em 0.5em; overflow-wrap: anywhere; }
</style>
