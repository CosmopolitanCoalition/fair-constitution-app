<script setup>
/**
 * What is open (W-1112). Every service of this box that listens, who may reach it and why, and what the
 * firewall helper on the box really sees. A port that nobody listed is marked. The owner closes the box
 * here: it stays closed only when the owner keeps it in the two minutes after. The helper on the box holds
 * that clock, so the box opens again by itself when this page cannot reach it any more.
 * What this box really does, and every act, are for the node operator. Everyone else reads the list.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import FlowStart from '@/Components/Flows/FlowStart.vue';
import CopyValue from '@/Components/Wizard/CopyValue.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { listText } from '@/lib/listText.js';

const props = defineProps({
    can_manage: Boolean, ready: Boolean, helper: { type: String, default: null }, seen_at: { type: String, default: null },
    phase: { type: String, default: null }, asked: Boolean, left: { type: Number, default: null }, kept: Boolean, said: { type: String, default: '' },
    services: { type: Array, default: () => [] }, unlisted: { type: Array, default: () => [] }, blocked: { type: Array, default: () => [] }, short: { type: Number, default: 0 },
});
const { t } = useI18n();
const lf = useLocaleFormat();
const state = ref({ ...props });
const busy = ref(false), error = ref(''), notice = ref(''), lost = ref(false);
const seconds = ref(props.left);
let clock = null, turn = 0;

function take(j) {
    state.value = j;
    // The seconds of the box count. Between two answers this page counts down by itself.
    seconds.value = j.left;
}
async function send(path, data, done = '') {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(path, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(data) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        notice.value = done;
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}
const firewall = async (action, done) => { const j = await send('/node/exposed/firewall', { action }, done); if (j) take(j); };
const close = () => firewall('close', t('c_personal.exp_asked_close'));
const keep = () => firewall('keep', t('c_personal.exp_asked_keep'));
const open = () => firewall('open', t('c_personal.exp_asked_open'));
async function setReach(s, event) {
    const j = await send('/node/exposed/reach', { service: s.id, reach: event.target.value }, t('c_personal.exp_reach_saved', { name: s.name }));
    // A choice the box refused goes back to the one that holds.
    if (j) take(j); else event.target.value = s.reach;
}
const stopProgram = async s => { await send('/node/bundles/programs/request', { program: s.program, action: 'stop' }, t('c_personal.exp_stop_asked', { name: s.name })); };

async function reread() {
    try {
        const r = await fetch('/node/exposed/data', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!r.ok) return;
        take(await r.json()); lost.value = false;
    } catch { lost.value = true; }
}
/* Something moves on the box: a choice waits, or the two minutes run. */
const moving = computed(() => state.value.asked || state.value.phase === 'trial');
onMounted(() => {
    clock = setInterval(() => {
        if (seconds.value > 0) seconds.value -= 1;
        turn += 1;
        if (state.value.can_manage && !busy.value && turn % (moving.value ? 2 : 30) === 0) reread();
    }, 1000);
});
onBeforeUnmount(() => clearInterval(clock));

/* The state as one mark, one tone and words, never a colour alone. */
const look = computed(() => {
    const s = state.value;
    if (s.helper !== 'on') return ['alert-triangle', 'warn', `c_personal.exp_helper_${['none', 'silent', 'no_tool'].includes(s.helper) ? s.helper : 'none'}`];
    if (s.asked) return ['clock', 'info', 'c_personal.exp_now_asked'];
    if (s.phase === 'trial') return ['clock', 'warn', s.kept ? 'c_personal.exp_now_keeping' : 'c_personal.exp_now_trial'];
    if (s.phase === 'closed') return ['check', 'ok', 'c_personal.exp_now_closed'];
    return ['info', 'info', 'c_personal.exp_now_watch'];
});
const said = computed(() => (['not_kept', 'refused', 'ask_again', 'opened_at_box'].includes(state.value.said) && !moving.value ? `c_personal.exp_said_${state.value.said}` : ''));
const mark = s => (s.wide ? ['alert-triangle', 'danger', 'c_personal.exp_seen_wide'] : s.seen === 'unknown' ? ['minus', 'muted', 'c_personal.exp_seen_unknown']
    : s.seen === 'quiet' ? ['minus', 'muted', 'c_personal.exp_seen_quiet'] : s.inside ? ['check', 'muted', 'c_personal.exp_seen_inside'] : ['check', 'ok', 'c_personal.exp_seen_open']);
const portsOf = s => listText(s.ports.map(p => `${p.port}/${p.proto.toUpperCase()}`));
const who = x => x.name || x.who || t('c_personal.exp_who_unknown');
/* What answers the network first, then the rest of the list. */
const inUse = computed(() => state.value.services.filter(s => s.seen === 'open' && (!s.inside || s.wide)));
const rest = computed(() => state.value.services.filter(s => !inUse.value.includes(s)));
const groups = computed(() => (state.value.can_manage && state.value.helper !== 'none'
    ? [['use', 'c_personal.exp_group_use', inUse.value], ['rest', 'c_personal.exp_group_rest', rest.value]] : [['all', 'c_personal.exp_group_all', state.value.services]]));
</script>

<template>
    <NodeFrame page="node-exposed" :title="t('c_personal.exp_title')">
        <template #intro>{{ t('c_personal.exp_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="lost && moving" role="alert" class="settings-notice settings-notice--error">{{ t('c_personal.exp_lost') }}</p>

        <section class="app-setting-card" aria-labelledby="exp-now" data-first-screen>
            <h2 id="exp-now">{{ t('c_personal.exp_now_title') }}</h2>
            <template v-if="state.can_manage">
                <p role="status" :data-phase="state.phase"><span class="frame-chip" :class="'frame-chip--' + look[1]"><Icon :name="look[0]" size="sm" />{{ t(look[2]) }}</span></p>
                <p v-if="!state.ready">{{ t('c_personal.exp_not_ready') }}</p>
                <p v-if="said">{{ t(said) }}</p>
                <template v-if="state.phase === 'trial' && !state.kept">
                    <p class="exp-clock" role="timer" aria-live="off" data-left>{{ t('c_personal.exp_left', { n: lf.number(seconds ?? 0) }) }}</p>
                    <p>{{ t('c_personal.exp_trial_note') }}</p>
                    <div class="exp-acts">
                        <Btn variant="primary" :disabled="busy" @click="keep"><Icon name="check" size="sm" />{{ t('c_personal.exp_keep') }}</Btn>
                        <Btn variant="secondary" :disabled="busy" @click="open">{{ t('c_personal.exp_open_now') }}</Btn>
                    </div>
                </template>
                <template v-else-if="state.helper === 'on'">
                    <p class="muted">{{ t(state.phase === 'closed' ? 'c_personal.exp_closed_note' : 'c_personal.exp_close_note') }}</p>
                    <div class="exp-acts">
                        <Btn v-if="state.phase !== 'closed'" variant="secondary" :disabled="busy || state.asked" @click="close">{{ t('c_personal.exp_close') }}</Btn>
                        <Btn v-else variant="secondary" :disabled="busy" @click="open">{{ t('c_personal.exp_open') }}</Btn>
                    </div>
                </template>
                <template v-else>
                    <p>{{ t(`c_personal.exp_fix_${['none', 'silent', 'no_tool'].includes(state.helper) ? state.helper : 'none'}`) }}</p>
                    <CopyValue v-if="state.helper === 'silent'" :label="t('c_personal.exp_command')" value="sudo systemctl restart cga-box-firewall" />
                    <CopyValue v-else-if="state.helper === 'no_tool'" :label="t('c_personal.exp_command')" value="sudo apt-get install nftables" />
                    <CopyValue v-else :label="t('c_personal.exp_command')" value="./get-started.sh" />
                </template>
                <p v-if="state.seen_at" class="muted">{{ t('c_personal.exp_seen_at', { when: lf.dateTime(state.seen_at) }) }}</p>
            </template>
            <p v-else>{{ t('c_personal.exp_operator_only') }}</p>
            <!-- The guide stays away while the two minutes run and when the box is closed already. -->
            <FlowStart v-if="!['trial', 'closed'].includes(state.phase)" surface="node.exposed" flow="close-box" :may="state.can_manage" :label="t('c_personal.exp_start')" />
        </section>

        <section v-if="state.can_manage && state.helper !== 'none'" class="app-setting-card" :class="{ 'exp-odd': state.unlisted.length }" aria-labelledby="exp-odd">
            <h2 id="exp-odd">{{ t('c_personal.exp_odd_title') }}</h2>
            <p v-if="!state.unlisted.length"><span class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.exp_odd_none') }}</span></p>
            <template v-else>
                <p>{{ t(state.phase !== 'closed' ? 'c_personal.exp_odd_note' : state.unlisted.some(x => x.through) ? 'c_personal.exp_odd_closed_part' : 'c_personal.exp_odd_closed') }}</p>
                <ul class="exp-list">
                    <li v-for="x in state.unlisted" :key="x.proto + x.port" class="exp-line" data-unlisted>
                        <span class="frame-chip frame-chip--danger"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.exp_odd_mark') }}</span>
                        <span><strong data-no-i18n dir="ltr">{{ x.port }}/{{ x.proto.toUpperCase() }}</strong> · <span data-no-i18n>{{ who(x) }}</span></span>
                        <span v-if="x.through" data-through>{{ t(`c_personal.exp_odd_through_${x.through}`) }}</span>
                    </li>
                </ul>
            </template>
            <p v-if="state.short" class="muted">{{ t('c_personal.exp_short', { n: lf.number(state.short) }) }}</p>
        </section>

        <section v-if="state.can_manage && state.helper !== 'none' && state.phase !== 'closed'" class="app-setting-card" aria-labelledby="exp-stop">
            <h2 id="exp-stop">{{ t('c_personal.exp_stop_title') }}</h2>
            <p v-if="!state.blocked.length">{{ t('c_personal.exp_stop_none') }}</p>
            <template v-else>
                <p class="muted">{{ t('c_personal.exp_stop_note') }}</p>
                <ul class="exp-list">
                    <li v-for="x in state.blocked" :key="x.proto + x.port + x.from" class="exp-line" data-blocked>
                        <span class="frame-chip" :class="x.tried ? 'frame-chip--warn' : 'frame-chip--muted'"><Icon :name="x.tried ? 'alert-triangle' : 'minus'" size="sm" />{{ t(x.tried ? 'c_personal.exp_stop_tried' : 'c_personal.exp_stop_quiet') }}</span>
                        <span>{{ t(x.from === 'home' ? 'c_personal.exp_stop_home' : 'c_personal.exp_stop_outside', { name: who(x) }) }} <span class="muted" data-no-i18n dir="ltr">{{ x.port }}/{{ x.proto.toUpperCase() }}</span></span>
                    </li>
                </ul>
            </template>
        </section>

        <section v-for="[id, title, list] in groups" :key="id" class="app-setting-card" :aria-labelledby="'exp-' + id">
            <h2 :id="'exp-' + id">{{ t(title) }}</h2>
            <p v-if="!list.length">{{ t('c_personal.exp_group_none') }}</p>
            <ul class="exp-services">
                <li v-for="s in list" :key="s.id" :data-service="s.id">
                    <div class="exp-text">
                        <h3>{{ s.name }}</h3>
                        <p>{{ s.why }}</p>
                        <p class="muted">{{ t('c_personal.exp_ports') }} <span data-no-i18n dir="ltr">{{ portsOf(s) }}</span></p>
                    </div>
                    <div class="exp-side">
                        <span v-if="state.can_manage" class="frame-chip" :class="'frame-chip--' + mark(s)[1]"><Icon :name="mark(s)[0]" size="sm" />{{ t(mark(s)[2]) }}</span>
                        <Field v-if="state.can_manage && s.choices.length > 1" class="exp-reach" :label="t('c_personal.exp_reach_label')">
                            <template #control="{ id: fieldId }"><select :id="fieldId" class="select" :value="s.reach" :disabled="busy || state.phase === 'trial'" :aria-label="t('c_personal.exp_reach_of', { name: s.name })" @change="setReach(s, $event)">
                                <option v-for="r in s.choices" :key="r" :value="r">{{ t(`c_personal.exp_r_${r}`) }}</option>
                            </select></template>
                        </Field>
                        <p v-else class="exp-fixed">{{ t('c_personal.exp_reach_label') }} <strong>{{ t(`c_personal.exp_r_${s.reach}`) }}</strong></p>
                        <Btn v-if="state.can_manage && s.program && s.seen === 'open'" variant="ghost" :disabled="busy" :aria-label="t('c_personal.exp_stop_of', { name: s.name })" @click="stopProgram(s)">{{ t('c_personal.exp_stop') }}</Btn>
                    </div>
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="exp-out">
            <h2 id="exp-out">{{ t('c_personal.exp_out_title') }}</h2>
            <p>{{ t('c_personal.exp_out_note') }}</p>
            <CopyValue :label="t('c_personal.exp_command')" value="sudo python3 scripts/ops/box_firewall.py open" />
            <p><a href="/node/reach">{{ t('c_personal.tun_nav') }}</a></p>
        </section>
    </NodeFrame>
</template>

<style scoped>
.exp-acts { display: flex; flex-wrap: wrap; gap: var(--space-2); margin-block: var(--space-2); }
.exp-acts :deep(.btn) { min-block-size: 2.75rem; white-space: normal; }
.exp-clock { font-size: 1.5rem; font-weight: 600; font-variant-numeric: tabular-nums; margin-block: var(--space-2); }
.exp-odd { border-color: var(--status-danger); }
.exp-list, .exp-services { display: grid; gap: var(--space-3); margin: var(--space-3) 0; padding: 0; list-style: none; }
.exp-line { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2) var(--space-3); overflow-wrap: anywhere; }
.exp-services > li { display: grid; gap: var(--space-2) var(--space-5); grid-template-columns: repeat(auto-fit, minmax(min(18rem, 100%), 1fr)); padding-block-end: var(--space-3); border-block-end: 1px solid var(--gov-border); }
.exp-services > li:last-child { border-block-end: 0; padding-block-end: 0; }
.exp-text h3 { margin: 0 0 var(--space-1); }
.exp-text p { margin: 0 0 var(--space-1); }
.exp-side { display: grid; gap: var(--space-2); justify-items: start; align-content: start; }
.exp-reach { inline-size: min(20rem, 100%); }
.exp-reach .select { min-block-size: 2.75rem; }
.exp-fixed { margin: 0; }
</style>
