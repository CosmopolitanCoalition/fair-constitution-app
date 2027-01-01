<script setup>
/**
 * Private network (W-1112). Linked boxes reach each other on a network of their own, with no open port at
 * home. One of them is the meeting point; the others can stand ready to take its place. The owner chooses
 * here: join the network of a linked box, or make this box the meeting point. The box does the rest within
 * some minutes. A box that nobody reaches from outside can come in through a linked box, and this box can let
 * linked boxes in. Everyone else reads whether this box is on the network.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import FlowStart from '@/Components/Flows/FlowStart.vue';
import CopyValue from '@/Components/Wizard/CopyValue.vue';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { listText } from '@/lib/listText.js';
import { distanceShown, isImperial } from '@/lib/units.js';

const props = defineProps({
    can_manage: Boolean, ready: Boolean, role: { type: String, default: 'none' }, serving: Boolean, joins: Boolean, by_itself: Boolean, note: { type: String, default: null },
    host: { type: String, default: null }, host_fixed: Boolean, certificate: Boolean, program: { type: Object, default: null }, primary: { type: Object, default: null },
    client: { type: String, default: 'none' }, address: { type: String, default: null }, links: { type: Number, default: 0 },
    members: { type: Array, default: () => [] }, line: { type: Array, default: () => [] }, offers: { type: Array, default: () => [] },
    paths: { type: Array, default: () => [] }, entry: { type: Object, default: null },
});
const { t } = useI18n();
const lf = useLocaleFormat();
const state = ref({ ...props });
const host = ref(props.host || '');
const busy = ref(false), error = ref(''), notice = ref(''), asking = ref(''), turn = ref(0);
let clock = null;

async function act(name, data = {}, done = '') {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch('/node/network/act', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ act: name, ...data }) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = j; notice.value = done; asking.value = '';
        return true;
    } catch (e) { error.value = e.message; return false; } finally { busy.value = false; }
}
const serve = () => act('serve', { host: host.value }, t('c_personal.pvn_done_serve'));
const stop = () => act('stop', {}, t('c_personal.pvn_done_stop'));
const join = o => act('join', { node: o.id }, t('c_personal.pvn_done_join', { name: o.name }));
const rejoin = () => act('join', {}, t('c_personal.pvn_done_wait'));
const leave = () => act('leave', {}, t('c_personal.pvn_done_leave'));
const move = m => act('move', { node: m.id }, t('c_personal.pvn_done_move', { name: m.name }));
const take = () => act('move', {}, t('c_personal.pvn_done_take'));
const enter = d => act('enter', { node: d.id }, t('c_personal.pvn_done_enter', { name: d.name }));
const enterStop = () => act('enter_stop', {}, t('c_personal.pvn_done_enter_stop'));
const carryBox = (b, on) => act('carry_box', { node: b.id, on }, t(on ? 'c_personal.pvn_done_box_in' : 'c_personal.pvn_done_box_out', { name: b.name }));
async function carry(on) {
    if (!await act('carry', { on }, t(on ? 'c_personal.pvn_done_carry' : 'c_personal.pvn_done_carry_stop'))) turn.value++;
}
async function itself(on) {
    // After a refusal the switch is drawn again, so it shows what holds.
    if (!await act('by_itself', { on }, t(on ? 'c_personal.pvn_done_itself' : 'c_personal.pvn_done_not_itself'))) turn.value++;
}

async function reread() {
    try {
        const r = await fetch('/node/network/data', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok && !busy.value) state.value = await r.json();
    } catch { /* the next turn reads again */ }
}
onMounted(() => { clock = setInterval(() => { if (typeof document === 'undefined' || document.visibilityState !== 'hidden') reread(); }, 20000); });
onBeforeUnmount(() => clearInterval(clock));

/* The state as one mark, one tone and words, never a colour alone. */
const look = computed(() => {
    const s = state.value;
    if (s.role === 'none') return s.can_manage && s.joins && s.offers.length > 1 ? ['alert-triangle', 'warn', 'c_personal.pvn_now_choose'] : ['minus', 'muted', 'c_personal.pvn_now_none'];
    if (s.primary?.up === false) return ['alert-triangle', 'warn', 'c_personal.pvn_now_gone'];
    if (s.client === 'on') return ['check', 'ok', 'c_personal.pvn_now_on'];
    if (s.client === 'none') return ['clock', 'info', 'c_personal.pvn_now_starts'];
    return ['clock', 'info', 'c_personal.pvn_now_coming'];
});
const roles = { in_use: 'c_personal.pvn_role_in_use', ready: 'c_personal.pvn_role_ready', member: 'c_personal.pvn_role_member' };
const notes = ['closed', 'link_ended', 'not_linked'];
const point = computed(() => {
    const p = state.value.program || {};
    if (p.waiting) return ['clock', 'info', 'c_personal.pvn_point_waits'];
    if (p.state === 'running') return p.key ? ['check', 'ok', 'c_personal.pvn_point_runs'] : ['clock', 'info', 'c_personal.pvn_point_key'];
    return p.state === 'unknown' ? ['minus', 'muted', 'c_personal.pvn_point_unknown'] : ['alert-triangle', 'warn', 'c_personal.pvn_point_stopped'];
});
/* The way in through a linked box: the state, and what to do about it. */
const entry = computed(() => (state.value.entry?.ready ? state.value.entry : null));
const wayLook = computed(() => {
    const s = entry.value?.way?.state;
    return s === 'on' ? ['check', 'ok'] : s === 'asked' || s === 'not_on_network' ? ['clock', 'info'] : ['alert-triangle', 'warn'];
});
const wayStates = ['on', 'asked', 'closed', 'name_taken', 'not_on_network', 'refused', 'full', 'no_answer', 'no_names', 'link_ended'];
const awayText = km => (isImperial() ? t('c_personal.pvn_door_mi', { n: lf.number(distanceShown(km)) }) : t('c_personal.pvn_door_km', { n: lf.number(Math.round(km)) }));
const doorAbout = d => [d.km !== null ? awayText(d.km) : '', d.ms !== null ? t('c_personal.pvn_door_ms', { n: lf.number(d.ms) }) : ''].filter(Boolean).join(' · ');
const others = computed(() => state.value.offers.filter(o => !o.used));
const place = computed(() => state.value.members.filter(m => m.can_serve));
</script>

<template>
    <NodeFrame page="node-network" :title="t('c_personal.pvn_title')">
        <template #intro>{{ t('c_personal.pvn_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="pvn-now" data-first-screen>
            <h2 id="pvn-now">{{ t('c_personal.pvn_now_title') }}</h2>
            <p role="status" :data-role="state.role"><span class="frame-chip" :class="'frame-chip--' + look[1]"><Icon :name="look[0]" size="sm" />{{ t(look[2]) }}</span></p>
            <template v-if="state.can_manage">
                <p v-if="!state.ready">{{ t('c_personal.pvn_not_ready') }}</p>
                <template v-else>
                    <p v-if="roles[state.role]">{{ t(roles[state.role], { name: state.primary?.name || '' }) }}</p>
                    <p v-if="state.primary?.up === false && state.primary.since">{{ t('c_personal.pvn_gone_since', { when: lf.dateTime(state.primary.since) }) }}</p>
                    <p v-if="state.role === 'none' && notes.includes(state.note)" data-note>{{ t(`c_personal.pvn_note_${state.note}`) }}</p>
                    <p v-if="state.address" class="muted">{{ t('c_personal.pvn_address') }} <span data-no-i18n dir="ltr">{{ state.address }}</span></p>
                    <template v-if="state.role === 'none' && !state.links">
                        <p>{{ t('c_personal.pvn_no_links') }}</p>
                        <p><a href="/settings/sharing?part=links">{{ t('c_personal.pvn_to_links') }}</a></p>
                    </template>
                    <p v-else-if="state.role === 'none' && !state.offers.length">{{ t('c_personal.pvn_no_offers') }}</p>
                    <ul v-if="others.length" class="pvn-list">
                        <li v-for="o in others" :key="o.id" data-offer>
                            <span>{{ t('c_personal.pvn_offer', { name: o.name }) }}</span>
                            <Btn :variant="state.role === 'none' ? 'primary' : 'secondary'" :disabled="busy" :aria-label="t('c_personal.pvn_join_of', { name: o.name })" @click="join(o)">{{ t('c_personal.pvn_join_button') }}</Btn>
                        </li>
                    </ul>
                    <div v-if="state.role === 'ready' || state.role === 'member'" class="pvn-acts">
                        <Btn v-if="!state.joins" variant="primary" :disabled="busy" @click="rejoin">{{ t('c_personal.pvn_join_button') }}</Btn>
                        <Btn v-else variant="ghost" :disabled="busy" @click="leave">{{ t('c_personal.pvn_leave') }}</Btn>
                    </div>
                </template>
            </template>
            <p v-else>{{ t('c_personal.pvn_operator_only') }}</p>
            <FlowStart v-if="state.role === 'none'" surface="node.network" flow="private-network" :may="state.can_manage" :label="t('c_personal.pvn_start')" />
        </section>

        <section v-if="state.can_manage && state.ready" class="app-setting-card" aria-labelledby="pvn-point">
            <h2 id="pvn-point">{{ t('c_personal.pvn_point_title') }}</h2>
            <p>{{ t('c_personal.pvn_point_note') }}</p>
            <p v-if="state.serving" data-point><span class="frame-chip" :class="'frame-chip--' + point[1]"><Icon :name="point[0]" size="sm" />{{ t(point[2]) }}</span></p>
            <form @submit.prevent="serve">
                <Field v-if="!state.host_fixed" :label="t('c_personal.pvn_host')" :hint="t('c_personal.pvn_host_hint')">
                    <template #control="{ id, describedBy }"><input :id="id" v-model="host" class="field-input pvn-host" type="text" inputmode="url" autocomplete="off" autocapitalize="none" spellcheck="false" maxlength="253" dir="ltr" :aria-describedby="describedBy" /></template>
                </Field>
                <div class="pvn-acts">
                    <Btn v-if="!state.serving" type="submit" variant="secondary" :disabled="busy || (!state.host_fixed && !host)">{{ t('c_personal.pvn_serve') }}</Btn>
                    <template v-else>
                        <Btn v-if="!state.host_fixed && host !== state.host" type="submit" variant="primary" :disabled="busy || !host">{{ t('c_personal.pvn_host_save') }}</Btn>
                        <Btn v-if="asking !== 'stop'" variant="ghost" :disabled="busy" @click="asking = 'stop'">{{ t('c_personal.pvn_stop') }}</Btn>
                    </template>
                </div>
                <div v-if="asking === 'stop'" class="pvn-ask" role="group" :aria-label="t('c_personal.pvn_stop')">
                    <p>{{ t(state.role !== 'in_use' ? 'c_personal.pvn_stop_ready' : place.length ? 'c_personal.pvn_stop_moves' : 'c_personal.pvn_stop_ends') }}</p>
                    <div class="pvn-acts">
                        <Btn variant="secondary" :disabled="busy" @click="stop">{{ t('c_personal.pvn_stop') }}</Btn>
                        <Btn variant="ghost" @click="asking = ''">{{ t('c_personal.pvn_stay') }}</Btn>
                    </div>
                </div>
            </form>
            <template v-if="state.host">
                <h3>{{ t('c_personal.pvn_needs') }}</h3>
                <ul class="pvn-needs">
                    <li><Icon :name="state.certificate ? 'check' : 'alert-triangle'" size="sm" /><span>{{ t(state.certificate ? 'c_personal.pvn_cert_ok' : 'c_personal.pvn_cert_none') }} <a v-if="!state.certificate" href="/operator/dns">{{ t('c_personal.pvn_cert_link') }}</a></span></li>
                    <li><Icon name="globe" size="sm" /><span>{{ t('c_personal.pvn_need_dns') }}</span></li>
                    <li><Icon name="shield" size="sm" /><span>{{ t('c_personal.pvn_need_web') }}</span></li>
                    <li><Icon name="shield" size="sm" /><span>{{ t('c_personal.pvn_need_find') }}</span></li>
                </ul>
                <CopyValue :label="t('c_personal.pvn_name_label')" :value="state.host" />
            </template>
        </section>

        <section v-if="state.can_manage && state.role === 'in_use'" class="app-setting-card" aria-labelledby="pvn-boxes">
            <h2 id="pvn-boxes">{{ t('c_personal.pvn_boxes_title') }}</h2>
            <p v-if="!state.members.length">{{ t('c_personal.pvn_boxes_none') }}</p>
            <ul class="pvn-list">
                <li v-for="m in state.members" :key="m.id" data-member>
                    <span><strong>{{ m.name }}</strong></span>
                    <span class="frame-chip" :class="m.on ? 'frame-chip--ok' : 'frame-chip--muted'"><Icon :name="m.on ? 'check' : 'minus'" size="sm" />{{ t(m.on ? 'c_personal.pvn_box_on' : m.joined ? 'c_personal.pvn_box_off' : 'c_personal.pvn_box_coming') }}</span>
                    <span v-if="m.can_serve">{{ t('c_personal.pvn_box_ready') }}</span>
                </li>
            </ul>
            <p class="muted">{{ t('c_personal.pvn_boxes_note') }}</p>
        </section>

        <section v-if="state.can_manage && (state.role === 'in_use' || state.role === 'ready')" class="app-setting-card" aria-labelledby="pvn-move">
            <h2 id="pvn-move">{{ t('c_personal.pvn_move_title') }}</h2>
            <template v-if="state.role === 'in_use'">
                <p>{{ t(place.length ? 'c_personal.pvn_move_note' : 'c_personal.pvn_move_none') }}</p>
                <ul v-if="place.length" class="pvn-list">
                    <li v-for="m in place" :key="m.id" data-place>
                        <span><strong>{{ m.name }}</strong></span>
                        <Btn variant="secondary" :disabled="busy" :aria-label="t('c_personal.pvn_move_of', { name: m.name })" @click="move(m)">{{ t('c_personal.pvn_move') }}</Btn>
                        <span v-if="m.left_behind.length" data-left>{{ t('c_personal.pvn_left_behind', { names: listText(m.left_behind) }) }}</span>
                    </li>
                </ul>
            </template>
            <template v-else>
                <p>{{ t('c_personal.pvn_ready_note', { name: state.primary?.name || '' }) }}</p>
                <div class="pvn-switch"><CheckboxField :key="turn" :model-value="state.by_itself" :disabled="busy" @update:model-value="itself">{{ t('c_personal.pvn_itself') }}</CheckboxField></div>
                <div v-if="state.primary?.up === false" class="pvn-acts"><Btn variant="secondary" :disabled="busy" @click="take">{{ t('c_personal.pvn_take') }}</Btn></div>
            </template>
        </section>

        <section v-if="state.can_manage && entry && state.role !== 'none'" class="app-setting-card" aria-labelledby="pvn-way">
            <h2 id="pvn-way">{{ t('c_personal.pvn_way_title') }}</h2>
            <p>{{ t('c_personal.pvn_way_note') }}</p>
            <template v-if="entry.way">
                <p role="status" :data-way="entry.way.state"><span class="frame-chip" :class="'frame-chip--' + wayLook[1]"><Icon :name="wayLook[0]" size="sm" />{{ t(`c_personal.pvn_way_${wayStates.includes(entry.way.state) ? entry.way.state : 'closed'}`, { name: entry.way.name || '' }) }}</span></p>
                <template v-if="entry.way.state === 'on'">
                    <h3>{{ t('c_personal.pvn_way_urls') }}</h3>
                    <ul class="pvn-list"><li v-for="u in entry.way.urls" :key="u"><a :href="u" data-no-i18n dir="ltr">{{ u }}</a></li></ul>
                    <p v-if="entry.way.dns === 'made'">{{ t('c_personal.pvn_way_dns_made') }}</p>
                </template>
                <template v-if="entry.way.dns === 'copy' && entry.way.state !== 'link_ended'">
                    <h3>{{ t('c_personal.pvn_way_dns_copy') }}</h3>
                    <p>{{ t('c_personal.pvn_way_dns_note') }}</p>
                    <ul class="pvn-list">
                        <li v-for="r in entry.way.records" :key="r.host" data-record>
                            <CopyValue :label="t('c_personal.pvn_way_record_name', { type: r.type })" :value="r.host" />
                            <CopyValue :label="t('c_personal.pvn_way_record_value')" :value="r.value" />
                        </li>
                    </ul>
                </template>
                <div class="pvn-acts"><Btn variant="ghost" :disabled="busy" @click="enterStop">{{ t('c_personal.pvn_enter_stop') }}</Btn></div>
            </template>
            <p v-else-if="!entry.needed">{{ t('c_personal.pvn_way_own') }}</p>
            <template v-else>
                <p v-if="!entry.names.length">{{ t('c_personal.pvn_way_no_names_yet') }} <a href="/operator/dns">{{ t('c_personal.pvn_cert_link') }}</a></p>
                <p v-if="!entry.doors.length">{{ t('c_personal.pvn_way_no_doors') }}</p>
                <ul v-else class="pvn-list">
                    <li v-for="(d, i) in entry.doors" :key="d.id" data-door>
                        <span><strong>{{ d.name }}</strong></span>
                        <span v-if="i === 0 && entry.doors.length > 1" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.pvn_door_nearest') }}</span>
                        <span v-if="doorAbout(d)" class="muted">{{ doorAbout(d) }}</span>
                        <Btn :variant="i === 0 ? 'primary' : 'secondary'" :disabled="busy || !entry.names.length" :aria-label="t('c_personal.pvn_enter_of', { name: d.name })" @click="enter(d)">{{ t('c_personal.pvn_enter') }}</Btn>
                    </li>
                </ul>
            </template>
            <template v-if="!entry.way && entry.needed && entry.near.length">
                <h3>{{ t('c_personal.pvn_near_title') }}</h3>
                <p>{{ t('c_personal.pvn_near_note') }}</p>
                <ul class="pvn-list"><li v-for="n in entry.near" :key="n.id" data-near><span data-no-i18n dir="ltr">{{ n.name }}</span><span class="muted">{{ awayText(n.km) }}</span></li></ul>
                <p><a href="/settings/sharing?part=links">{{ t('c_personal.pvn_to_links') }}</a></p>
            </template>
        </section>

        <section v-if="state.can_manage && entry && state.role !== 'none'" class="app-setting-card" aria-labelledby="pvn-carry">
            <h2 id="pvn-carry">{{ t('c_personal.pvn_carry_title') }}</h2>
            <p>{{ t('c_personal.pvn_carry_note') }}</p>
            <p v-if="!entry.host && !entry.carries">{{ t('c_personal.pvn_carry_no_address') }}</p>
            <div v-else class="pvn-switch"><CheckboxField :key="turn" :model-value="entry.carries" :disabled="busy" @update:model-value="carry">{{ t('c_personal.pvn_carry') }}</CheckboxField></div>
            <template v-if="entry.carries">
                <ul class="pvn-needs">
                    <li><Icon name="shield" size="sm" /><span>{{ entry.forward ? t('c_personal.pvn_carry_forward', { port: entry.port, box: entry.forward }) : t('c_personal.pvn_carry_port', { port: entry.port }) }}</span></li>
                </ul>
                <p v-if="!entry.carried.length">{{ t('c_personal.pvn_carry_none') }}</p>
                <ul v-else class="pvn-list">
                    <li v-for="b in entry.carried" :key="b.id" data-carried>
                        <span><strong>{{ b.name }}</strong></span>
                        <span class="frame-chip" :class="b.on ? 'frame-chip--ok' : 'frame-chip--muted'"><Icon :name="b.on ? 'check' : 'minus'" size="sm" />{{ t(b.on ? 'c_personal.pvn_carry_on' : b.allowed ? 'c_personal.pvn_carry_off' : 'c_personal.pvn_carry_refused') }}</span>
                        <span class="muted" data-no-i18n dir="ltr">{{ listText(b.names) }}</span>
                        <Btn variant="ghost" :disabled="busy" :aria-label="t(b.allowed ? 'c_personal.pvn_box_out_of' : 'c_personal.pvn_box_in_of', { name: b.name })" @click="carryBox(b, !b.allowed)">{{ t(b.allowed ? 'c_personal.pvn_box_out' : 'c_personal.pvn_box_in') }}</Btn>
                    </li>
                </ul>
            </template>
        </section>

        <section v-if="state.can_manage && state.role !== 'none' && state.paths?.length" class="app-setting-card" aria-labelledby="pvn-paths">
            <h2 id="pvn-paths">{{ t('c_personal.pvn_paths_title') }}</h2>
            <ul class="pvn-list">
                <li v-for="p in state.paths" :key="p.id" data-path>
                    <span><strong>{{ p.name }}</strong></span>
                    <span class="frame-chip" :class="p.private ? 'frame-chip--ok' : 'frame-chip--muted'"><Icon :name="p.private ? 'check' : 'minus'" size="sm" />{{ t(p.private ? 'c_personal.pvn_path_private' : 'c_personal.pvn_path_before') }}</span>
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="pvn-what">
            <h2 id="pvn-what">{{ t('c_personal.pvn_what_title') }}</h2>
            <ul>
                <li>{{ t('c_personal.pvn_what_messages') }}</li>
                <li>{{ t('c_personal.pvn_what_linked') }}</li>
                <li>{{ t('c_personal.pvn_what_down') }}</li>
                <li>{{ t('c_personal.pvn_what_knows') }}</li>
                <li>{{ t('c_personal.pvn_what_way') }}</li>
            </ul>
            <p><a href="/node/my-devices">{{ t('c_personal.pdv_link') }}</a></p>
            <p><a href="/node/exposed">{{ t('c_personal.exp_link') }}</a></p>
        </section>
    </NodeFrame>
</template>

<style scoped>
.pvn-acts { display: flex; flex-wrap: wrap; gap: var(--space-2); margin-block: var(--space-2); }
.pvn-acts :deep(.btn), .pvn-list :deep(.btn) { min-block-size: 2.75rem; white-space: normal; }
.pvn-list, .pvn-needs { display: grid; gap: var(--space-3); margin: var(--space-3) 0; padding: 0; list-style: none; }
.pvn-list > li { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2) var(--space-3); overflow-wrap: anywhere; }
.pvn-needs > li { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: var(--space-2); align-items: start; }
.pvn-host { inline-size: min(28rem, 100%); min-block-size: 2.75rem; }
.pvn-ask { border-inline-start: 3px solid var(--gov-border); padding-inline-start: var(--space-3); }
.pvn-switch :deep(.checkbox) { min-block-size: 2.75rem; }
</style>
