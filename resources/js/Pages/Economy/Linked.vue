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
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import TradeTabs from '@/Components/Economy/TradeTabs.vue';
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
/* The tone and icon of a payment or address state; the word is statusName(). */
const STATUS_LOOK = { open: ['ok', 'check'], settled: ['ok', 'check'], held: ['warn', 'clock'], refused: ['warn', 'alert-triangle'], reversed: ['muted', 'arrow-left'], closed: ['muted', 'minus'] };
const look = s => STATUS_LOOK[s] ?? ['muted', 'minus'];
</script>

<template>
    <div class="frame-page">
        <SpaceHead space="organizations" :title="t('c_personal.sec_eco_title')" :intro="t('c_personal.sec_eco_intro')" />
        <TradeTabs active="linked" />
        <p v-if="notice" role="status" class="lk-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="lk-notice lk-notice--error"><Icon name="alert-triangle" size="sm" aria-hidden="true" /> {{ error }}</p>

        <EmptyState v-if="!state.ready" icon="info" :title="t('c_personal.sec_eco_not_ready')" />

        <div v-else class="frame-grid">
            <FrameCard :title="t('c_personal.sec_eco_wallet_title')">
                <EmptyState v-if="!state.wallet" icon="key" :title="t('c_personal.sec_eco_no_wallet')">
                    <Link href="/economy/wallet" class="btn btn--primary btn--sm">{{ t('c_economy.home.walletAction', 'Open my wallet') }}</Link>
                </EmptyState>
                <template v-else>
                    <p class="frame-big lk-balance">{{ t('c_personal.sec_eco_balance', { amount: state.wallet.balance }) }}</p>
                    <p class="lk-muted">{{ t('c_personal.sec_eco_address_help') }}</p>
                    <ul class="frame-list">
                        <li v-for="a in state.addresses.filter(x => x.kind === 'wallet')" :key="a.handle" class="frame-row">
                            <span class="frame-row-main"><code class="lk-code">{{ a.address }}</code></span>
                            <span class="frame-row-end">
                                <span class="frame-chip" :class="'frame-chip--' + look(a.status)[0]"><Icon :name="look(a.status)[1]" size="sm" aria-hidden="true" />{{ statusName(a.status) }}</span>
                                <Btn v-if="a.status === 'open'" size="sm" variant="ghost" @click="copy(a.address)">{{ t('c_personal.sec_eco_copy') }}</Btn>
                                <Btn v-if="a.status === 'open'" size="sm" variant="ghost" :disabled="busy" @click="closeAddress(a)">{{ t('c_personal.sec_eco_close') }}</Btn>
                            </span>
                        </li>
                    </ul>
                    <div v-if="!state.addresses.some(x => x.kind === 'wallet' && x.status === 'open')" class="frame-card-foot">
                        <Btn :disabled="busy" @click="openAddress">{{ t('c_personal.sec_eco_make_address') }}</Btn>
                    </div>
                </template>
            </FrameCard>

            <FrameCard v-if="state.wallet" :title="t('c_personal.sec_eco_pay_title')">
                <EmptyState v-if="payable().length === 0" icon="globe" :title="t('c_personal.sec_eco_no_nodes')" />
                <form v-else class="lk-form" @submit.prevent="send">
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
                    <p class="lk-muted">{{ t('c_personal.sec_eco_held_help') }}</p>
                    <div class="frame-card-foot"><Btn type="submit" variant="primary" :disabled="busy || !pay.link_id || !pay.to || !pay.amount">{{ t('c_personal.sec_eco_pay') }}</Btn></div>
                </form>
            </FrameCard>
        </div>

        <FrameCard v-if="state.ready && state.wallet" :title="t('c_personal.sec_eco_entries_title')">
            <p v-if="state.entries.length === 0" class="lk-muted">{{ t('c_personal.sec_eco_no_entries') }}</p>
            <ul v-else class="frame-list">
                <li v-for="e in state.entries" :key="e.entry" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ e.direction === 'out' ? t('c_personal.sec_eco_paid', { amount: e.amount }) : t('c_personal.sec_eco_received', { amount: e.amount }) }}</span>
                        <span class="frame-row-s">{{ e.direction === 'out' ? t('c_personal.sec_eco_to_short') : t('c_personal.sec_eco_from_short') }} <code class="lk-code">{{ e.other }}</code><template v-if="e.node"> {{ t('c_personal.sec_eco_on_node', { node: e.node }) }}</template> · {{ e.sent_at }}</span>
                        <span v-if="e.reason" class="frame-row-s">{{ reasonName(e.reason) }}</span>
                        <span v-if="sides[e.entry]" class="frame-row-s">
                            {{ t('c_personal.sec_eco_here', { amount: sides[e.entry].here.balance }) }}
                            <template v-if="sides[e.entry].there">{{ t('c_personal.sec_eco_there', { amount: sides[e.entry].there.balance }) }}</template>
                            <template v-else>{{ t('c_personal.sec_eco_there_unknown') }}</template>
                        </span>
                    </span>
                    <span class="frame-row-end">
                        <span class="frame-chip" :class="'frame-chip--' + look(e.status)[0]"><Icon :name="look(e.status)[1]" size="sm" aria-hidden="true" />{{ statusName(e.status) }}</span>
                        <Btn size="sm" variant="ghost" :disabled="busy" @click="showSides(e)">{{ t('c_personal.sec_eco_sides') }}</Btn>
                    </span>
                </li>
            </ul>
        </FrameCard>

        <FrameCard v-if="state.ready && state.owner" :title="t('c_personal.sec_eco_owner_title')">
            <p class="lk-muted">{{ t('c_personal.sec_eco_owner_help') }}</p>
            <ul class="frame-list">
                <li v-for="n in state.nodes" :key="n.link_id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ n.node }}</span>
                        <span v-if="!n.on && !n.scoped" class="frame-row-s">{{ t('c_personal.sec_eco_node_no_scope') }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span v-if="n.on" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" aria-hidden="true" />{{ t('c_personal.sec_eco_node_on') }}</span>
                        <Btn v-else-if="n.scoped" size="sm" :disabled="busy" @click="share(n)">{{ t('c_personal.sec_eco_switch_on') }}</Btn>
                    </span>
                </li>
            </ul>
            <h3 class="lk-h3">{{ t('c_personal.sec_eco_treasury_title') }}</h3>
            <p class="lk-muted">{{ t('c_personal.sec_eco_treasury_help') }}</p>
            <ul class="frame-list">
                <li v-for="a in state.addresses.filter(x => x.kind === 'treasury')" :key="a.handle" class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-t">{{ a.place }}</span><code class="lk-code frame-row-s">{{ a.address }}</code></span>
                    <span class="frame-row-end">
                        <span class="frame-chip" :class="'frame-chip--' + look(a.status)[0]"><Icon :name="look(a.status)[1]" size="sm" aria-hidden="true" />{{ statusName(a.status) }}</span>
                        <Btn v-if="a.status === 'open'" size="sm" variant="ghost" :disabled="busy" @click="closeAddress(a)">{{ t('c_personal.sec_eco_close') }}</Btn>
                    </span>
                </li>
            </ul>
            <form class="lk-form" @submit.prevent="openPlace">
                <Field :label="t('c_personal.sec_eco_place')" :hint="t('c_personal.sec_eco_place_hint')">
                    <template #control="{ id, describedBy }">
                        <input :id="id" v-model="place" class="field-input" type="text" autocomplete="off" :aria-describedby="describedBy" />
                    </template>
                </Field>
                <div class="frame-card-foot"><Btn type="submit" :disabled="busy || !place.trim()">{{ t('c_personal.sec_eco_make_treasury') }}</Btn></div>
            </form>
        </FrameCard>
    </div>
</template>

<style scoped>
.lk-notice { margin: 0; padding: var(--space-2) var(--space-3); border: 1px solid var(--status-info); border-radius: var(--radius-md); color: var(--status-info-fg); background: color-mix(in oklch, var(--status-info) 12%, var(--gov-surface)); }
.lk-notice--error { border-color: var(--status-danger, var(--gov-danger)); color: var(--status-danger-fg, var(--gov-danger)); background: color-mix(in oklch, var(--status-danger, var(--gov-danger)) 12%, var(--gov-surface)); }
.lk-balance { margin: 0 0 var(--space-2); overflow-wrap: anywhere; }
.lk-muted { margin: 0 0 var(--space-2); color: var(--gov-fg-muted); font-size: var(--text-sm); overflow-wrap: anywhere; }
.lk-code { overflow-wrap: anywhere; word-break: break-all; }
.lk-form { display: flex; flex-direction: column; gap: var(--space-3); margin-block-start: var(--space-3); }
.lk-h3 { margin: var(--space-4) 0 var(--space-1); font-size: var(--text-base); }
</style>
