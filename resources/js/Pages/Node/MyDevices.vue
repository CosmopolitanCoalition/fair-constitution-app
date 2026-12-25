<script setup>
/**
 * My phones and computers (W-1112). A person of the household brings their phone or computer onto the private
 * network with a code that works once, and opens the box from everywhere. The page lists the devices, and a lost
 * one is removed here. The owner of the box also has the switches: the way out to the internet, and the devices
 * of linked boxes of the household.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import DeviceJoin from '@/Components/Node/DeviceJoin.vue';
import FlowStart from '@/Components/Flows/FlowStart.vue';
import CopyValue from '@/Components/Wizard/CopyValue.vue';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({
    ready: Boolean, may: Boolean, on: Boolean, can_manage: Boolean, shared_screen: Boolean, exits: Boolean,
    server: { type: String, default: null }, address: { type: String, default: null }, record: { type: Object, default: null },
    devices: { type: Array, default: () => [] }, through: { type: Array, default: () => [] }, houses: { type: Array, default: () => [] }, links: { type: Array, default: () => [] },
});
const KINDS = ['android', 'iphone', 'windows', 'mac', 'linux'];
const { t } = useI18n();
const lf = useLocaleFormat();
const state = ref({ ...props });
const name = ref(''), kind = ref('android');
const busy = ref(false), error = ref(''), notice = ref(''), asking = ref(''), turn = ref(0);
// The code stays in this variable only, and goes when the device is there.
const code = ref(null);
let clock = null;

async function act(what, data = {}, done = '') {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch('/node/my-devices/act', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ act: what, ...data }) });
        const { code: made, ...j } = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = j; notice.value = done; asking.value = '';
        if (made) code.value = made;
        return true;
    } catch (e) { error.value = e.message; return false; } finally { busy.value = false; }
}
const add = async () => { if (await act('add', { name: name.value, kind: kind.value }, t('c_personal.pdv_done_code'))) name.value = ''; };
const again = d => act('again', { device: d.id }, t('c_personal.pdv_done_code'));
async function remove(d) {
    if (code.value?.id === d.id) code.value = null;
    await act('remove', { device: d.id }, t('c_personal.pdv_done_remove', { name: d.name }));
    reread();
}
async function turnTo(what, on, data, done) {
    // After a refusal the switch is drawn again, so it shows what holds.
    if (!await act(what, { on, ...data }, done)) turn.value++;
}
const exit = on => turnTo('exit', on, {}, t(on ? 'c_personal.pdv_done_exit' : 'c_personal.pdv_done_exit_stop'));
const letIn = (l, on) => turnTo('let_in', on, { node: l.id }, t(on ? 'c_personal.pdv_done_let' : 'c_personal.pdv_done_let_stop', { name: l.name }));

async function reread() {
    try {
        const r = await fetch('/node/my-devices/data', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!r.ok || busy.value) return;
        state.value = await r.json();
        const mine = state.value.devices.find(d => d.id === code.value?.id);
        if (code.value && mine?.state === 'on') { code.value = null; notice.value = t('c_personal.pdv_done_here', { name: mine.name }); }
    } catch { /* the next turn reads again */ }
}
onMounted(() => { clock = setInterval(() => { if (typeof document === 'undefined' || document.visibilityState !== 'hidden') reread(); }, 15000); });
onBeforeUnmount(() => clearInterval(clock));

/* A state is a mark, a tone and words, never a colour alone. */
const LOOKS = { on: ['check', 'ok'], off: ['minus', 'muted'], waiting: ['clock', 'info'], again: ['alert-triangle', 'warn'] };
const look = d => LOOKS[d.state] || LOOKS.off;
const codeDevice = computed(() => state.value.devices.find(d => d.id === code.value?.id) || null);
const mayAdd = computed(() => state.value.ready && state.value.may && state.value.on && !state.value.shared_screen);
const mark = d => (d.kind === 'android' || d.kind === 'iphone' ? 'phone' : 'monitor');
</script>

<template>
    <NodeFrame page="node-my-devices" :title="t('c_personal.pdv_title')">
        <template #intro>{{ t('c_personal.pdv_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="pdv-list" data-first-screen>
            <h2 id="pdv-list">{{ t('c_personal.pdv_list_title') }}</h2>
            <p v-if="!state.ready">{{ t('c_personal.pvn_not_ready') }}</p>
            <p v-else-if="!state.may">{{ t('c_personal.pdv_not_you') }}</p>
            <template v-else>
                <template v-if="!state.on">
                    <p data-off>{{ t(state.can_manage ? 'c_personal.pdv_no_network_owner' : 'c_personal.pdv_no_network') }}</p>
                    <p v-if="state.can_manage"><a href="/node/network">{{ t('c_personal.pvn_link') }}</a></p>
                </template>
                <p v-if="!state.devices.length">{{ t('c_personal.pdv_none') }}</p>
                <ul v-else class="pdv-list">
                    <li v-for="d in state.devices" :key="d.id" :data-device="d.state">
                        <span class="pdv-name"><Icon :name="mark(d)" size="sm" /><strong>{{ d.name }}</strong></span>
                        <span v-if="!d.mine" class="muted">{{ t('c_personal.pdv_of', { name: d.person }) }}</span>
                        <span class="frame-chip" :class="'frame-chip--' + look(d)[1]"><Icon :name="look(d)[0]" size="sm" />{{ t(`c_personal.pdv_state_${LOOKS[d.state] ? d.state : 'off'}`) }}</span>
                        <span v-if="d.state === 'off' && d.seen" class="muted">{{ t('c_personal.pdv_seen', { when: lf.dateTime(d.seen) }) }}</span>
                        <span class="pdv-acts">
                            <Btn v-if="mayAdd && (d.state === 'again' || d.state === 'waiting')" variant="secondary" :disabled="busy" :aria-label="t('c_personal.pdv_again_of', { name: d.name })" @click="again(d)">{{ t('c_personal.pdv_again') }}</Btn>
                            <Btn v-if="asking !== d.id" variant="ghost" :disabled="busy" :aria-label="t('c_personal.pdv_remove_of', { name: d.name })" @click="asking = d.id">{{ t('c_personal.pdv_remove') }}</Btn>
                        </span>
                        <div v-if="asking === d.id" class="pdv-ask" role="group" :aria-label="t('c_personal.pdv_remove_of', { name: d.name })">
                            <p>{{ t('c_personal.pdv_remove_ask') }}</p>
                            <div class="pdv-acts">
                                <Btn variant="danger" :disabled="busy" @click="remove(d)">{{ t('c_personal.pdv_remove') }}</Btn>
                                <Btn variant="ghost" @click="asking = ''">{{ t('c_personal.pdv_keep') }}</Btn>
                            </div>
                        </div>
                    </li>
                </ul>
            </template>
            <FlowStart surface="node.my-devices" flow="own-device" :may="mayAdd" :label="t('c_personal.pdv_start')" />
        </section>

        <section v-if="code && codeDevice" class="app-setting-card" aria-labelledby="pdv-code" aria-live="polite" data-code>
            <h2 id="pdv-code">{{ t('c_personal.pdv_code_title', { name: codeDevice.name }) }}</h2>
            <DeviceJoin :kind="codeDevice.kind" :code="code" />
            <div class="pdv-acts"><Btn variant="ghost" @click="code = null">{{ t('c_personal.pdv_code_close') }}</Btn></div>
        </section>

        <section v-if="state.ready && state.may && state.on" class="app-setting-card" aria-labelledby="pdv-add">
            <h2 id="pdv-add">{{ t('c_personal.pdv_add_title') }}</h2>
            <p v-if="state.shared_screen">{{ t('c_personal.pdv_shared') }}</p>
            <form v-else class="pdv-form" @submit.prevent="add">
                <Field :label="t('c_personal.pdv_name')" :hint="t('c_personal.pdv_name_hint')">
                    <template #control="{ id, describedBy }"><input :id="id" v-model="name" class="field-input" type="text" maxlength="80" autocomplete="off" required :aria-describedby="describedBy" /></template>
                </Field>
                <Field :label="t('c_personal.pdv_kind')">
                    <template #control="{ id }"><select :id="id" v-model="kind" class="select"><option v-for="k in KINDS" :key="k" :value="k">{{ t(`c_personal.pdv_kind_${k}`) }}</option></select></template>
                </Field>
                <div class="pdv-acts"><Btn type="submit" variant="primary" :disabled="busy || !name.trim()">{{ t('c_personal.pdv_add') }}</Btn></div>
            </form>
        </section>

        <section v-if="state.may && state.address" class="app-setting-card" aria-labelledby="pdv-open">
            <h2 id="pdv-open">{{ t('c_personal.pdv_open_title') }}</h2>
            <p>{{ t('c_personal.pdv_open_note') }}</p>
            <CopyValue :label="t('c_personal.pdv_open_address')" :value="state.address" />
            <p v-if="state.address.startsWith('http://')" data-plain>{{ t('c_personal.pdv_open_plain') }}</p>
            <template v-if="state.record && state.can_manage">
                <h3>{{ t('c_personal.pdv_record_title') }}</h3>
                <p>{{ t('c_personal.pdv_record_note') }}</p>
                <CopyValue :label="t('c_personal.pvn_way_record_name', { type: state.record.type })" :value="state.record.host" />
                <CopyValue :label="t('c_personal.pvn_way_record_value')" :value="state.record.value" />
            </template>
            <template v-if="state.houses.length">
                <h3>{{ t('c_personal.pdv_houses_title') }}</h3>
                <ul class="pdv-list"><li v-for="h in state.houses" :key="h.name" data-house><strong>{{ h.name }}</strong> <a v-if="h.url" :href="h.url" data-no-i18n dir="ltr">{{ h.url }}</a></li></ul>
            </template>
        </section>

        <section v-if="state.ready && state.may && (state.can_manage || state.through.length)" class="app-setting-card" aria-labelledby="pdv-exit">
            <h2 id="pdv-exit">{{ t('c_personal.pdv_exit_title') }}</h2>
            <p>{{ t('c_personal.pdv_exit_note') }}</p>
            <div v-if="state.can_manage" class="pdv-switch" data-exit><CheckboxField :key="turn" :model-value="state.exits" :disabled="busy" @update:model-value="exit">{{ t('c_personal.pdv_exit') }}</CheckboxField></div>
            <template v-if="state.through.length">
                <h3>{{ t('c_personal.pdv_exit_use') }}</h3>
                <p>{{ t('c_personal.pdv_exit_how') }}</p>
                <ul class="pdv-list"><li v-for="x in state.through" :key="x.app" data-through><strong>{{ x.name }}</strong> <span>{{ t('c_personal.pdv_exit_app', { name: x.app }) }}</span></li></ul>
            </template>
        </section>

        <section v-if="state.can_manage && state.ready && state.links.length" class="app-setting-card" aria-labelledby="pdv-let">
            <h2 id="pdv-let">{{ t('c_personal.pdv_let_title') }}</h2>
            <p>{{ t('c_personal.pdv_let_note') }}</p>
            <div v-for="l in state.links" :key="l.id + turn" class="pdv-switch" data-let><CheckboxField :model-value="l.on" :disabled="busy" @update:model-value="on => letIn(l, on)">{{ t('c_personal.pdv_let', { name: l.name }) }}</CheckboxField></div>
        </section>

        <section class="app-setting-card" aria-labelledby="pdv-what">
            <h2 id="pdv-what">{{ t('c_personal.pvn_what_title') }}</h2>
            <ul>
                <li>{{ t('c_personal.pdv_what_reach') }}</li>
                <li>{{ t('c_personal.pdv_what_back') }}</li>
                <li>{{ t('c_personal.pdv_what_company') }}</li>
                <li>{{ t('c_personal.pdv_what_move') }}</li>
                <li>{{ t('c_personal.pdv_what_lost') }}</li>
            </ul>
        </section>
    </NodeFrame>
</template>

<style scoped>
.pdv-acts { display: flex; flex-wrap: wrap; gap: var(--space-2); margin-block: var(--space-2); }
.pdv-acts :deep(.btn) { min-block-size: 2.75rem; white-space: normal; }
.pdv-list { display: grid; gap: var(--space-3); margin: var(--space-3) 0; padding: 0; list-style: none; }
.pdv-list > li { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2) var(--space-3); overflow-wrap: anywhere; }
.pdv-name { display: inline-flex; align-items: center; gap: var(--space-2); }
.pdv-ask { flex-basis: 100%; border-inline-start: 3px solid var(--gov-border); padding-inline-start: var(--space-3); }
.pdv-form { display: grid; gap: var(--space-3); inline-size: min(28rem, 100%); }
.pdv-form .field-input, .pdv-form .select { inline-size: 100%; min-block-size: 2.75rem; }
.pdv-switch :deep(.checkbox) { min-block-size: 2.75rem; }
</style>
