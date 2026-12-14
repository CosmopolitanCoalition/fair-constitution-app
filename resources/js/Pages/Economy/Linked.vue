<script setup>
/**
 * Lane shared-economy (W-0704). Payments between linked nodes.
 *
 * A person gets an account address for their wallet, gives it to someone on another node, and
 * pays an account on a linked node by its address. Each payment is one entry that both nodes
 * hold. The other side of an entry is shown as its account address only, never as a person.
 * The owner of this node switches the economy on with a linked node and can give a place
 * treasury an address when this node holds the place.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';

defineOptions({ layout: AppShellV2 });
const props = defineProps({ state: { type: Object, default: () => ({}) } });
const { t, te } = useI18n();
const state = ref({ ready: true, owner: false, wallet: null, addresses: [], nodes: [], entries: [], ...props.state });
const busy = ref(false), error = ref(''), notice = ref('');
const pay = ref({ link_id: '', to: '', amount: '' });
const place = ref('');
const sides = ref({}); // entry id -> { here, there }

async function call(url, method, body, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(url, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.sec_eco_failed'));
        if (j.nodes) state.value = { ...state.value, ...j };
        if (done) notice.value = done;
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}
const openAddress = () => call('/economy/linked/addresses', 'POST', {}, t('c_personal.sec_eco_address_made'));
const openPlace = () => call('/economy/linked/addresses', 'POST', { place: place.value.trim() }, t('c_personal.sec_eco_address_made'));
const closeAddress = a => call(`/economy/linked/addresses/${a.handle}`, 'DELETE', null, t('c_personal.sec_eco_address_closed'));
const share = n => call('/economy/linked/share', 'POST', { link_id: n.link_id }, t('c_personal.sec_eco_shared'));
function send() {
    call('/economy/linked/pay', 'POST', { ...pay.value }, t('c_personal.sec_eco_sent')).then(j => { if (j) pay.value = { link_id: pay.value.link_id, to: '', amount: '' }; });
}
async function showSides(e) {
    const j = await call(`/economy/linked/entries/${e.entry}/sides`, 'GET', null, null);
    if (j) sides.value = { ...sides.value, [e.entry]: j };
}
const copy = text => { try { navigator.clipboard.writeText(text); notice.value = t('c_personal.sec_eco_copied'); } catch { /* the address stays on the page */ } };
const statusName = s => t(`c_personal.sec_eco_status_${s}`);
const reasonName = r => (te(`c_personal.sec_eco_reason_${r}`) ? t(`c_personal.sec_eco_reason_${r}`) : t('c_personal.sec_eco_reason_other'));
const payable = () => state.value.nodes.filter(n => n.on);
</script>

<template>
    <PageScaffold :title="t('c_personal.sec_eco_title')">
        <template #intro>{{ t('c_personal.sec_eco_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!state.ready" class="settings-notice">{{ t('c_personal.sec_eco_not_ready') }}</p>

        <section v-else class="settings-section">
            <h2>{{ t('c_personal.sec_eco_wallet_title') }}</h2>
            <p v-if="!state.wallet">{{ t('c_personal.sec_eco_no_wallet') }}</p>
            <template v-else>
                <p>{{ t('c_personal.sec_eco_balance', { amount: state.wallet.balance }) }}</p>
                <p class="muted">{{ t('c_personal.sec_eco_address_help') }}</p>
                <ul class="sec-eco-list">
                    <li v-for="a in state.addresses.filter(x => x.kind === 'wallet')" :key="a.handle">
                        <code>{{ a.address }}</code>
                        <span class="muted"> {{ statusName(a.status) }}</span>
                        <Btn v-if="a.status === 'open'" size="sm" variant="ghost" @click="copy(a.address)">{{ t('c_personal.sec_eco_copy') }}</Btn>
                        <Btn v-if="a.status === 'open'" size="sm" variant="ghost" :disabled="busy" @click="closeAddress(a)">{{ t('c_personal.sec_eco_close') }}</Btn>
                    </li>
                </ul>
                <Btn v-if="!state.addresses.some(x => x.kind === 'wallet' && x.status === 'open')" :disabled="busy" @click="openAddress">{{ t('c_personal.sec_eco_make_address') }}</Btn>
            </template>
        </section>

        <section v-if="state.ready && state.wallet" class="settings-section">
            <h2>{{ t('c_personal.sec_eco_pay_title') }}</h2>
            <p v-if="payable().length === 0" class="muted">{{ t('c_personal.sec_eco_no_nodes') }}</p>
            <form v-else class="stack" @submit.prevent="send">
                <Field :label="t('c_personal.sec_eco_node')">
                    <template #control="{ id }">
                        <select :id="id" v-model="pay.link_id" class="select">
                            <option value="">{{ t('c_personal.sec_eco_choose_node') }}</option>
                            <option v-for="n in payable()" :key="n.link_id" :value="n.link_id">{{ n.node }}</option>
                        </select>
                    </template>
                </Field>
                <Field :label="t('c_personal.sec_eco_to')" :hint="t('c_personal.sec_eco_to_hint')">
                    <template #control="{ id, describedBy }">
                        <input :id="id" v-model="pay.to" class="field-input" type="text" autocomplete="off" spellcheck="false" :aria-describedby="describedBy" />
                    </template>
                </Field>
                <Field :label="t('c_personal.sec_eco_amount')">
                    <template #control="{ id }">
                        <input :id="id" v-model="pay.amount" class="field-input" type="text" inputmode="decimal" autocomplete="off" />
                    </template>
                </Field>
                <p class="muted">{{ t('c_personal.sec_eco_held_help') }}</p>
                <Btn type="submit" variant="primary" :disabled="busy || !pay.link_id || !pay.to || !pay.amount">{{ t('c_personal.sec_eco_pay') }}</Btn>
            </form>
        </section>

        <section v-if="state.ready && state.wallet" class="settings-section">
            <h2>{{ t('c_personal.sec_eco_entries_title') }}</h2>
            <p v-if="state.entries.length === 0" class="muted">{{ t('c_personal.sec_eco_no_entries') }}</p>
            <ul v-else class="sec-eco-list">
                <li v-for="e in state.entries" :key="e.entry">
                    <strong>{{ e.direction === 'out' ? t('c_personal.sec_eco_paid', { amount: e.amount }) : t('c_personal.sec_eco_received', { amount: e.amount }) }}</strong>
                    <span> {{ e.direction === 'out' ? t('c_personal.sec_eco_to_short') : t('c_personal.sec_eco_from_short') }} <code>{{ e.other }}</code></span>
                    <span v-if="e.node" class="muted"> {{ t('c_personal.sec_eco_on_node', { node: e.node }) }}</span>
                    <span class="muted"> {{ e.sent_at }}</span>
                    <span> {{ statusName(e.status) }}</span>
                    <span v-if="e.reason" class="muted"> {{ reasonName(e.reason) }}</span>
                    <Btn size="sm" variant="ghost" :disabled="busy" @click="showSides(e)">{{ t('c_personal.sec_eco_sides') }}</Btn>
                    <p v-if="sides[e.entry]" class="muted">
                        {{ t('c_personal.sec_eco_here', { amount: sides[e.entry].here.balance }) }}
                        <template v-if="sides[e.entry].there">{{ t('c_personal.sec_eco_there', { amount: sides[e.entry].there.balance }) }}</template>
                        <template v-else>{{ t('c_personal.sec_eco_there_unknown') }}</template>
                    </p>
                </li>
            </ul>
        </section>

        <section v-if="state.ready && state.owner" class="settings-section">
            <h2>{{ t('c_personal.sec_eco_owner_title') }}</h2>
            <p class="muted">{{ t('c_personal.sec_eco_owner_help') }}</p>
            <ul class="sec-eco-list">
                <li v-for="n in state.nodes" :key="n.link_id">
                    <strong>{{ n.node }}</strong>
                    <span v-if="n.on"> {{ t('c_personal.sec_eco_node_on') }}</span>
                    <span v-else-if="!n.scoped" class="muted"> {{ t('c_personal.sec_eco_node_no_scope') }}</span>
                    <Btn v-else size="sm" :disabled="busy" @click="share(n)">{{ t('c_personal.sec_eco_switch_on') }}</Btn>
                </li>
            </ul>
            <h3>{{ t('c_personal.sec_eco_treasury_title') }}</h3>
            <p class="muted">{{ t('c_personal.sec_eco_treasury_help') }}</p>
            <ul class="sec-eco-list">
                <li v-for="a in state.addresses.filter(x => x.kind === 'treasury')" :key="a.handle">
                    <span>{{ a.place }}</span> <code>{{ a.address }}</code> <span class="muted">{{ statusName(a.status) }}</span>
                    <Btn v-if="a.status === 'open'" size="sm" variant="ghost" :disabled="busy" @click="closeAddress(a)">{{ t('c_personal.sec_eco_close') }}</Btn>
                </li>
            </ul>
            <form class="stack" @submit.prevent="openPlace">
                <Field :label="t('c_personal.sec_eco_place')" :hint="t('c_personal.sec_eco_place_hint')">
                    <template #control="{ id, describedBy }">
                        <input :id="id" v-model="place" class="field-input" type="text" autocomplete="off" :aria-describedby="describedBy" />
                    </template>
                </Field>
                <Btn type="submit" :disabled="busy || !place.trim()">{{ t('c_personal.sec_eco_make_treasury') }}</Btn>
            </form>
        </section>
    </PageScaffold>
</template>

<style scoped>
.sec-eco-list { list-style: none; padding: 0; display: grid; gap: var(--space-2, 0.5rem); }
.sec-eco-list code { overflow-wrap: anywhere; }
</style>
