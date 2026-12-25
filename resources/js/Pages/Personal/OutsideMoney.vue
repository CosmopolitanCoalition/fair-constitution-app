<script setup>
/**
 * Personal/OutsideMoney (work row W-1117): the balances and the transactions this box reads from the
 * banks and exchanges of one owner: the person, a household, an organization or the community.
 *
 * The page reads and shows. It has no act that moves money, and no key comes to it. The key is entered in the
 * guided setup of the provider. A provider that needs an approval at the bank gets it here: the person picks
 * the bank, signs in on the page of the bank and comes back.
 */
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { Link } from '@inertiajs/vue3';
import MePage from '@/Components/Me/MePage.vue';
import OwnerChoice from '@/Components/Wizard/OwnerChoice.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import SortedRows from '@/Components/Ui/SortedRows.vue';
import SortTh from '@/Components/Ui/SortTh.vue';
import { vStackTable } from '@/lib/stackTable.js';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { banksLike, countryList, moneyText, nextStep, readEnded } from '@/lib/outsideMoney.js';
import '../../../css/cga/box-space.css';
import '../../../css/cga/outside-money.css';

const props = defineProps({
    holders: { type: Array, default: () => [] },
    view: { type: Object, required: true },
    /** How the approval at the bank ended, when the person just came back: { ok, message }. */
    back: { type: Object, default: null },
});
const { t, locale } = useI18n();
const fmt = useLocaleFormat();
const state = ref(props.view);
const busy = ref(false);
const error = ref(props.back && !props.back.ok ? props.back.message : '');
const notice = ref(props.back?.ok ? props.back.message : '');
const day = (iso) => (iso ? fmt.date(iso) : '');
const time = (iso) => (iso ? fmt.dateTime(iso, { dateStyle: 'medium', timeStyle: 'short' }) : '');
const money = (row) => moneyText(row.amount, row.currency, locale.value);

/* ---- The owner. */
const OWNER_TYPE = { user: 'me', household: 'household', organization: 'organization', community: 'box' };
const keyOf = (h) => `${OWNER_TYPE[h.type]}:${h.id}`;
const ownerCards = computed(() => props.holders.map((h) => ({ type: OWNER_TYPE[h.type], id: h.id, label: h.label, available: true, href: null, note: `money_${h.type}` })));
const owner = ref(keyOf(props.view.holder));
const holder = computed(() => state.value.holder);

/* ---- Calls. Each answer is the whole page of the owner. */
const only = ref('');
const show = ref(props.view.show);
const asked = () => ({ owner_type: holder.value.type, owner_id: holder.value.id, show: show.value, ...(only.value ? { only: only.value } : {}) });
async function send(path, method, data) {
    const query = method === 'GET' ? `?${new URLSearchParams(data)}` : '';
    const r = await csrfFetch(`/connections/outside-money${path}${query}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: method === 'GET' ? undefined : JSON.stringify(data) }, t);
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_outsidemoney.failed'));
    return j;
}
async function run(action) {
    busy.value = true; error.value = ''; notice.value = '';
    try { return await action(); } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}
const load = async (who = {}) => { state.value = await send('/data', 'GET', { ...asked(), ...who }); };
watch(owner, (k) => {
    const h = props.holders.find((x) => keyOf(x) === k);
    if (!h || h.id === holder.value.id) return;
    stopWatch(); only.value = ''; show.value = 100; ending.value = ''; bankFor.value = '';
    run(() => send('/data', 'GET', { owner_type: h.type, owner_id: h.id }).then((j) => { state.value = j; }));
});
watch(only, () => { show.value = 100; run(() => load()); });
const older = () => { show.value = Math.min(1000, show.value + 100); return run(() => load()); };

/* ---- Read now. The read runs apart from the page, so the page asks until it ended. */
let timer = null;
const waiting = ref('');
function stopWatch() { clearTimeout(timer); timer = null; waiting.value = ''; }
onBeforeUnmount(stopWatch);
function watchRead(id, before, left = 40) {
    waiting.value = id;
    timer = setTimeout(async () => {
        try { await load(); } catch { /* the next question tries again */ }
        if (waiting.value !== id) return;
        const c = state.value.connections.find((x) => x.id === id);
        if (!c || readEnded(c, before)) { stopWatch(); notice.value = c?.problem ? t('c_outsidemoney.read_problem') : t('c_outsidemoney.read_done'); return; }
        if (left <= 1) { stopWatch(); notice.value = t('c_outsidemoney.read_slow'); return; }
        watchRead(id, before, left - 1);
    }, 3000);
}
const readNow = (c) => run(async () => {
    const before = c.tried_at;
    state.value = await send(`/${c.id}/read`, 'POST', asked());
    const now = state.value.connections.find((x) => x.id === c.id);
    if (readEnded(now, before)) notice.value = now.problem ? t('c_outsidemoney.read_problem') : t('c_outsidemoney.read_done');
    else watchRead(c.id, before);
});

/* ---- The state of a connection, in words and with a mark. */
const look = (c) => (c.problem ? ['alert-triangle', 'warn', 'state_problem'] : c.read_at ? ['check', 'ok', 'state_ok'] : ['clock', 'info', 'state_new']);
/* The words a bank or a provider gave about the problem. For an approval it is the name of the bank. */
const noteOf = (c) => (c.note ? t(nextStep(c.problem) === 'provider' ? 'c_outsidemoney.said' : 'c_outsidemoney.at_place', { name: c.name, note: c.note }) : '');

/* ---- The bank of an approval. */
const bankFor = ref('');
const country = ref(''), find = ref(''), bank = ref(''), banks = ref([]);
const countries = computed(() => countryList(state.value.connections.find((c) => c.id === bankFor.value)?.countries, locale.value));
const shownBanks = computed(() => banksLike(banks.value, find.value));
function openBanks(c) { bankFor.value = bankFor.value === c.id ? '' : c.id; country.value = ''; find.value = ''; bank.value = ''; banks.value = []; }
async function pickCountry() {
    banks.value = []; bank.value = ''; find.value = '';
    const at = country.value;
    if (at) await run(async () => { const j = await send(`/${bankFor.value}/banks`, 'GET', { country: at }); if (country.value === at) banks.value = j.banks; });
}
watch(shownBanks, (list) => { if (!list.includes(bank.value)) bank.value = list.length === 1 ? list[0] : ''; });
const goToBank = (id, c, b) => run(async () => { const j = await send(`/${id}/approve`, 'POST', { country: c, bank: b }); window.location.assign(j.url); });

/* ---- The end of a connection. The person says what happens with the copies. */
const ending = ref(''), forget = ref('');
const askEnd = (c) => { ending.value = ending.value === c.id ? '' : c.id; forget.value = ''; };
const disconnect = (c) => run(async () => {
    state.value = await send(`/${c.id}`, 'DELETE', { ...asked(), forget: forget.value === 'yes' });
    ending.value = ''; notice.value = t('c_outsidemoney.disconnected', { name: c.name });
});
const dropLeft = (l) => { if (window.confirm(t('c_outsidemoney.left_confirm', { name: l.name }))) run(async () => { state.value = await send(`/copies/${l.provider}`, 'DELETE', asked()); notice.value = t('c_outsidemoney.left_done'); }); };
</script>

<template>
    <MePage settings page="workspace-outside-money" :title="t('c_outsidemoney.title')">
        <template #intro>{{ t('c_outsidemoney.intro') }}</template>
        <p class="settings-notice"><Icon name="lock" size="sm" /> {{ t('c_outsidemoney.rule') }}</p>
        <p v-if="!state.ready" class="settings-notice"><Icon name="info" size="sm" /> {{ t('c_outsidemoney.not_ready') }}</p>
        <div role="status"><p v-if="notice || waiting" class="settings-notice">{{ waiting ? t('c_outsidemoney.reading') : notice }}</p></div>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section v-if="holders.length > 1" class="wz-card" aria-labelledby="om-owner">
            <h2 id="om-owner">{{ t('c_outsidemoney.owner') }}</h2>
            <OwnerChoice v-model="owner" :owners="ownerCards" :label="t('c_outsidemoney.owner')" />
        </section>

        <template v-if="state.ready">
            <section class="wz-card" aria-labelledby="om-accounts">
                <h2 id="om-accounts">{{ t('c_outsidemoney.accounts') }}</h2>
                <ul v-if="state.accounts.length" class="om-accounts" role="list">
                    <li v-for="a in state.accounts" :key="a.id" class="om-account">
                        <span class="om-name"><strong>{{ a.name }}</strong><small>{{ [a.place !== a.name ? a.place : null, a.provider_name].filter(Boolean).join(' · ') }}</small></span>
                        <bdi class="om-amount">{{ money(a) }}</bdi>
                        <small class="om-when">{{ a.at ? t('c_outsidemoney.balance_at', { when: day(a.at) }) : t('c_outsidemoney.read_at', { when: day(a.read_at) }) }}<template v-if="!a.connected"> · {{ t('c_outsidemoney.not_connected') }}</template></small>
                    </li>
                </ul>
                <template v-else><p>{{ t('c_outsidemoney.accounts_none') }}</p><p v-if="!state.connections.length" class="muted">{{ t('c_outsidemoney.accounts_first') }}</p></template>
            </section>

            <section class="wz" aria-labelledby="om-connections">
                <h2 id="om-connections" class="settings-tiles-title">{{ t('c_outsidemoney.connections') }}</h2>
                <p v-if="!state.connections.length" class="muted">{{ t('c_outsidemoney.connections_none') }}</p>
                <section v-for="c in state.connections" :key="c.id" class="wz-card" :aria-labelledby="'om-c-' + c.id">
                    <div class="frame-card-head">
                        <h3 :id="'om-c-' + c.id">{{ c.name }}</h3>
                        <span class="frame-chip" :class="'frame-chip--' + look(c)[1]"><Icon :name="look(c)[0]" size="sm" />{{ t(`c_outsidemoney.${look(c)[2]}`) }}</span>
                    </div>
                    <div v-if="c.problem" class="wz-msg wz-msg--bad">
                        <Icon name="alert-triangle" size="sm" />
                        <div class="wz-msg-body">
                            <p>{{ t(`c_outsidemoney.problem_${c.problem}`, { name: c.name }) }} <bdi v-if="noteOf(c)">{{ noteOf(c) }}</bdi></p>
                            <p><strong>{{ t('c_outsidemoney.what_now') }}</strong> {{ t(`c_outsidemoney.do_${nextStep(c.problem)}`, { name: c.name }) }}</p>
                            <Link v-if="nextStep(c.problem) === 'guide'" class="btn btn--primary" :href="c.href">{{ t('c_outsidemoney.open_guide') }}<span class="visually-hidden"> {{ c.name }}</span></Link>
                            <a v-else-if="nextStep(c.problem) === 'provider' && c.console" class="btn btn--primary" :href="c.console" target="_blank" rel="noopener noreferrer">{{ t('c_outsidemoney.open_provider', { name: c.name }) }}<Icon name="external-link" size="sm" /><span class="visually-hidden">{{ t('c_outsidemoney.new_tab') }}</span></a>
                        </div>
                    </div>
                    <dl class="wz-facts">
                        <dt>{{ t('c_outsidemoney.last_read') }}</dt><dd>{{ c.read_at ? time(c.read_at) : t('c_outsidemoney.never') }}</dd>
                        <template v-if="c.key_set"><dt>{{ t('c_outsidemoney.next_read') }}</dt><dd>{{ c.next_at ? time(c.next_at) : t('c_outsidemoney.next_soon') }}</dd></template>
                    </dl>

                    <template v-if="c.countries.length && c.key_set">
                        <h4 v-if="c.approvals.length" class="om-sub">{{ t('c_outsidemoney.banks') }}</h4>
                        <ul v-if="c.approvals.length" class="om-banks" role="list">
                            <li v-for="a in c.approvals" :key="a.country + a.bank">
                                <span><strong>{{ a.bank }}</strong> {{ t(`c_outsidemoney.bank_${{ good: 'ends', soon: 'soon', over: 'over' }[a.state]}`, { when: day(a.ends_at) }) }}</span>
                                <Btn v-if="a.state !== 'good'" variant="primary" :disabled="busy" @click="goToBank(c.id, a.country, a.bank)">{{ t('c_outsidemoney.bank_again') }}<span class="visually-hidden"> {{ a.bank }}</span></Btn>
                            </li>
                        </ul>
                        <div><Btn :variant="c.approvals.length ? 'secondary' : 'primary'" :aria-expanded="bankFor === c.id ? 'true' : 'false'" @click="openBanks(c)">{{ t('c_outsidemoney.bank_add') }}</Btn></div>
                        <form v-if="bankFor === c.id" class="wz-form" @submit.prevent="goToBank(c.id, country, bank)">
                            <Field :label="t('c_outsidemoney.country')">
                                <template #control="{ id }"><select :id="id" v-model="country" class="select" @change="pickCountry">
                                    <option value="">{{ t('c_outsidemoney.country_pick') }}</option>
                                    <option v-for="o in countries" :key="o.code" :value="o.code">{{ o.name }}</option>
                                </select></template>
                            </Field>
                            <p v-if="country && busy" role="status">{{ t('c_outsidemoney.banks_loading') }}</p>
                            <template v-if="banks.length">
                                <Field v-if="banks.length > 12" :label="t('c_outsidemoney.bank_find')">
                                    <template #control="{ id }"><input :id="id" v-model="find" class="field-input" type="search" maxlength="80" autocomplete="off"></template>
                                </Field>
                                <p role="status" class="muted">{{ t('c_outsidemoney.banks_count', { n: shownBanks.length }, shownBanks.length) }}</p>
                                <Field :label="t('c_outsidemoney.bank_pick')">
                                    <template #control="{ id }"><select :id="id" v-model="bank" class="select">
                                        <option value="">{{ t('c_outsidemoney.bank_choose') }}</option>
                                        <option v-for="b in shownBanks" :key="b" :value="b">{{ b }}</option>
                                    </select></template>
                                </Field>
                                <p class="om-note"><Icon name="info" size="sm" /><span>{{ t('c_outsidemoney.bank_note') }}</span></p>
                                <div class="wz-actions"><Btn type="submit" variant="primary" :disabled="busy || !bank">{{ t('c_outsidemoney.bank_go') }}</Btn></div>
                            </template>
                        </form>
                    </template>

                    <div class="wz-actions">
                        <Btn v-if="c.key_set && c.problem !== 'approve'" variant="secondary" :disabled="busy || !!waiting" @click="readNow(c)">{{ t('c_outsidemoney.read_now') }}<span class="visually-hidden"> {{ c.name }}</span></Btn>
                        <Link v-if="nextStep(c.problem) !== 'guide'" class="btn btn--ghost" :href="c.href">{{ t('c_outsidemoney.open_guide') }}<span class="visually-hidden"> {{ c.name }}</span></Link>
                        <span class="wz-grow"></span>
                        <Btn variant="danger" :disabled="busy" :aria-expanded="ending === c.id ? 'true' : 'false'" @click="askEnd(c)">{{ t('c_outsidemoney.disconnect') }}<span class="visually-hidden"> {{ c.name }}</span></Btn>
                    </div>
                    <form v-if="ending === c.id" class="wz-form om-end" :aria-label="t('c_outsidemoney.disconnect_q', { name: c.name })" @submit.prevent="disconnect(c)">
                        <h4 class="om-sub">{{ t('c_outsidemoney.disconnect_q', { name: c.name }) }}</h4>
                        <p>{{ t('c_outsidemoney.disconnect_b') }}</p>
                        <p v-if="!c.ends_there">{{ t('c_outsidemoney.disconnect_there', { name: c.name }) }} <a v-if="c.console" :href="c.console" target="_blank" rel="noopener noreferrer">{{ t('c_outsidemoney.open_provider', { name: c.name }) }} <span class="visually-hidden">{{ t('c_outsidemoney.new_tab') }}</span></a></p>
                        <fieldset class="om-choices">
                            <legend>{{ t('c_outsidemoney.copies_q') }}</legend>
                            <label><input v-model="forget" type="radio" :name="'om-forget-' + c.id" value="yes" required> {{ t('c_outsidemoney.copies_delete') }}</label>
                            <label><input v-model="forget" type="radio" :name="'om-forget-' + c.id" value="no" required> {{ t('c_outsidemoney.copies_keep') }}</label>
                        </fieldset>
                        <div class="wz-actions"><Btn type="submit" variant="danger" :disabled="busy || !forget">{{ t('c_outsidemoney.disconnect') }}</Btn><Btn variant="ghost" @click="askEnd(c)">{{ t('c_outsidemoney.cancel') }}</Btn></div>
                    </form>
                </section>
            </section>

            <section v-if="state.left.length" class="wz-card" aria-labelledby="om-left">
                <h2 id="om-left">{{ t('c_outsidemoney.left') }}</h2>
                <p>{{ t('c_outsidemoney.left_b') }}</p>
                <ul class="om-banks" role="list">
                    <li v-for="l in state.left" :key="l.provider">
                        <span><strong>{{ l.name }}</strong> {{ t('c_outsidemoney.left_accounts', { n: l.accounts }, l.accounts) }}</span>
                        <Btn variant="danger" :disabled="busy" @click="dropLeft(l)">{{ t('c_outsidemoney.left_delete') }}<span class="visually-hidden"> {{ l.name }}</span></Btn>
                    </li>
                </ul>
            </section>

            <section class="wz-card" aria-labelledby="om-offers">
                <h2 id="om-offers">{{ t('c_outsidemoney.offers') }}</h2>
                <ul v-if="state.offers.length" class="om-banks" role="list">
                    <li v-for="o in state.offers" :key="o.id">
                        <span><strong>{{ o.name }}</strong> {{ o.does }}</span>
                        <Link class="btn btn--primary" :href="o.href">{{ t('c_outsidemoney.connect', { name: o.name }) }}</Link>
                    </li>
                </ul>
                <p v-else class="muted">{{ t('c_outsidemoney.offers_none') }}</p>
            </section>

            <section class="wz-card" aria-labelledby="om-transactions">
                <h2 id="om-transactions">{{ t('c_outsidemoney.transactions') }}</h2>
                <Field v-if="state.accounts.length > 1" :label="t('c_outsidemoney.filter')">
                    <template #control="{ id }"><select :id="id" v-model="only" class="select">
                        <option value="">{{ t('c_outsidemoney.filter_all') }}</option>
                        <option v-for="a in state.accounts" :key="a.id" :value="a.id">{{ a.place && a.place !== a.name ? `${a.place}, ${a.name}` : a.name }}</option>
                    </select></template>
                </Field>
                <SortedRows v-if="state.transactions.length" :rows="state.transactions" v-slot="{ rows, sort }"><table v-stack-table class="data-table me-table" tabindex="0" aria-labelledby="om-transactions">
                    <thead>
                        <tr>
                            <SortTh :sort="sort" col="at" scope="col">{{ t('c_outsidemoney.col_when') }}</SortTh>
                            <SortTh :sort="sort" col="account" scope="col">{{ t('c_outsidemoney.col_account') }}</SortTh>
                            <SortTh :sort="sort" col="text" scope="col">{{ t('c_outsidemoney.col_text') }}</SortTh>
                            <SortTh :sort="sort" col="amount" :value="(r) => Number(r.amount)" scope="col">{{ t('c_outsidemoney.col_amount') }}</SortTh>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in rows" :key="r.id">
                            <td :data-label="t('c_outsidemoney.col_when')">{{ day(r.at) }}</td>
                            <td :data-label="t('c_outsidemoney.col_account')">{{ r.account }}</td>
                            <td :data-label="t('c_outsidemoney.col_text')"><bdi>{{ r.text || '' }}</bdi> <span v-if="r.pending" class="frame-chip frame-chip--info">{{ t('c_outsidemoney.pending') }}</span></td>
                            <td :data-label="t('c_outsidemoney.col_amount')" class="om-cell"><bdi>{{ money(r) }}</bdi></td>
                        </tr>
                    </tbody>
                </table></SortedRows>
                <p v-else class="muted">{{ t('c_outsidemoney.transactions_none') }}</p>
                <div v-if="state.more"><Btn variant="secondary" :disabled="busy" @click="older">{{ t('c_outsidemoney.more') }}</Btn></div>
            </section>
            <p><Link href="/connections/payments">{{ t('c_outsidemoney.payments_link') }}</Link></p>
        </template>
    </MePage>
</template>
