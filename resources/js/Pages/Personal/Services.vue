<script setup>
/* The connected services page. Setup flow wave V2 (W-0781, W-0778): the same page is the Connect
   step of the setup flow when the server gives a part (no_account, token, provider_app, devices,
   monitoring) and the prop setup. In a part the page shows the cards of that part in the order the
   server arranged (the help tiles of S1.5 first, the rest under More), the fixed cards of page 1,
   the device look of S7.2, and Continue. Operator-only cards are left out for every other person.
   A saved card says who owns it. Facts of the step come from props.setup.context only. */
import { computed, nextTick, onMounted, onUnmounted, reactive, ref } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import { csrfFetch } from '@/lib/csrf';
import { RECIPES, NODE_RECIPES } from '@/lib/setupRecipes';
import { visibleTo } from '@/lib/connectCards';
import { appInstalled, installApp, installAvailable, secureAddress, setSecureAddressOverride } from '@/lib/installedApp';
import { useSetupSubmit } from '@/composables/useSetupSubmit';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FollowerLine from '@/Components/Followers/FollowerLine.vue'; // lane follower-counts
import ReachSection from '@/Components/Followers/ReachSection.vue'; // lane follower-counts
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue'; // lane GF11: the box guide of this page
import SecretInput from '@/Components/Wizard/SecretInput.vue';
import CopyValue from '@/Components/Wizard/CopyValue.vue';
import '../../../css/cga/box-space.css';

const props = defineProps({
    providers: Array, groups: Object, secrets: Array,
    // Setup flow wave V2: the part of the Connect step and what the step handler adds.
    part: { type: String, default: '' }, arranged: { type: Object, default: null }, node_cards: { type: Array, default: null },
    tiles: { type: Array, default: () => [] }, is_owner: { type: Boolean, default: null }, me: { type: Object, default: null },
    extra: { type: Object, default: () => ({}) }, setup: { type: Object, default: null },
});
const { t } = useI18n();
const inStep = computed(() => !!props.part);
// A rehearsal saves nothing: every write of this page stops here with the rehearsal note.
const rehearsal = computed(() => props.setup?.mode === 'rehearsal');
const refuseInRehearsal = () => { if (rehearsal.value) throw new Error(t('c_setupconnect.rehearsal_note')); };
// The owner: the step handler says it; on the plain page the signed-in operator.
const owner = computed(() => props.is_owner ?? !!usePage().props.auth?.user?.is_operator);
// A secure address: the step context first (the rehearsal sets it), else the browser.
const secure = computed(() => (props.setup?.context ? !!props.setup.context.secure : secureAddress()));
onMounted(() => { if (props.setup?.mode === 'rehearsal') setSecureAddressOverride(!!props.setup.context?.secure); });
onUnmounted(() => { if (props.setup?.mode === 'rehearsal') setSecureAddressOverride(null); });
const { busy: stepBusy, error: stepError, send } = useSetupSubmit(() => props.setup, t);
const finishStep = () => send({});
/* 'Owner: you' on a saved card. A connection belongs to the person who saved it. */
const ownerText = p => {
    const o = p.saved?.owner;
    if (o && props.me && o.id !== props.me.id) return t('c_setupconnect.owner_named', { name: o.name });
    return t('c_setupconnect.owner_you');
};
const busy = ref(''), error = ref(''), notice = ref(usePage().props.flash?.status || '');
const blank = p => ({
    config: Object.fromEntries(p.fields.map(f => [f.key, p.saved?.config?.[f.key] || ''])),
    secret_id: p.saved?.secret_id || '', secret_value: '', label: p.label || '',
});
const forms = reactive({});
const form = p => forms[p.key] || (forms[p.key] = blank(p));
const find = ref('');
const openKey = ref(new URLSearchParams(window.location.search).get('open') || '');
const answers = reactive({});
const actionForms = reactive({});
const another = reactive({});

/* The state of one card in a word and a mark: connected, needs a sign-in, saved, or not set up. Never a colour alone. */
function state(p) {
    if (!p.saved) return { word: t('c_personal.svc_state_none'), cls: 'frame-chip--muted', icon: 'minus' };
    if (p.saved.last_status && p.saved.last_status !== 'ok') return { word: t('c_personal.svc_state_problem'), cls: 'frame-chip--warn', icon: 'alert-triangle' };
    if (p.oauth && !p.saved.account_connected) return { word: t('c_personal.svc_state_sign_in'), cls: 'frame-chip--warn', icon: 'user' };
    if (p.oauth || p.saved.last_status === 'ok') return { word: t('c_personal.svc_state_connected'), cls: 'frame-chip--ok', icon: 'check' };
    return { word: t('c_personal.svc_saved'), cls: 'frame-chip--ok', icon: 'check' };
}
const shown = computed(() => {
    const q = find.value.trim().toLowerCase();
    return props.providers
        // Operator-only services are for the owner of the box (W-0778). A saved one stays visible to the person who saved it.
        .filter(p => p.saved || visibleTo(RECIPES[p.id] || {}, { owner: owner.value, setup: false }))
        .filter(p => p.key !== openKey.value).filter(p => !q || `${p.name} ${p.does} ${p.label || ''}`.toLowerCase().includes(q));
});
const mine = computed(() => shown.value.filter(p => p.saved));
/* In a part: the cards in the order the server arranged, every account of a service beside it. */
const inOrder = ids => {
    const at = new Map(ids.map((id, i) => [id, i]));
    return shown.value.filter(p => at.has(p.id)).sort((a, b) => at.get(a.id) - at.get(b.id));
};
const sections = computed(() => inStep.value
    ? [{ id: 'step', name: t(`c_setupconnect.part_${props.part}_t`), items: inOrder(props.arranged?.shown || []) }].filter(s => s.items.length)
    : [
        ...(mine.value.length ? [{ id: 'mine', name: t('c_personal.svc_group_mine'), items: mine.value }] : []),
        ...Object.entries(props.groups || {}).map(([id, name]) => ({ id, name, items: shown.value.filter(p => p.group === id && !p.saved) })).filter(s => s.items.length),
    ]);
const moreItems = computed(() => (inStep.value ? inOrder(props.arranged?.more || []) : []));
const nodeCards = computed(() => props.node_cards ?? Object.keys(NODE_RECIPES).filter(id => visibleTo(NODE_RECIPES[id], { owner: owner.value, setup: false })));

/* S7.2: the look at the home network, and a device added by its address. Nothing is saved until the person saves a card. */
const found = ref(null), scanning = ref(false);
const manual = reactive({ kind: 'home_assistant', address: '' });
async function postJson(url, body) {
    const r = await csrfFetch(url, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body || {}) });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}
const scan = () => run('scan', async () => {
    if (rehearsal.value) { found.value = []; return; }
    scanning.value = true;
    try { found.value = (await postJson(props.extra.discovery.scan_url)).found || []; } finally { scanning.value = false; }
});
const addByAddress = () => run('manual', async () => {
    if (rehearsal.value) return;
    const j = await postJson(props.extra.discovery.manual_url, { address: manual.address, kind: manual.kind });
    found.value = [j.card, ...(found.value || [])];
});
/* Opens the card of the device with the address filled in. */
function useFound(card) {
    const p = props.providers.find(x => x.id === card.kind && !x.saved) || props.providers.find(x => x.id === card.kind);
    if (!p) return;
    Object.assign(form(p).config, card.fields || {});
    openKey.value = p.key;
    nextTick(() => openCard.value?.[0]?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
}
const opened = computed(() => props.providers.filter(p => p.key === openKey.value));
const openCard = ref(null);
/* The open service sits at the top of the page, so it is in view on any screen size. */
const toggle = p => {
    openKey.value = openKey.value === p.key ? '' : p.key; error.value = ''; notice.value = '';
    nextTick(() => openCard.value?.[0]?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
};

async function call(path, method, data) {
    refuseInRehearsal();
    const r = await csrfFetch(`/connections/services${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
    if (!r.ok) throw new Error((await r.json().catch(() => ({}))).message || t('c_personal.failed'));
    return r.status === 204 ? null : r.json();
}
async function run(id, action) {
    busy.value = id; error.value = ''; notice.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = ''; }
}
const refresh = () => router.reload({ only: ['providers', 'secrets'] });
/* What comes after a save. A stream key has no test: the first broadcast tests it. A thing the browser or the box reads by itself has no check step here. */
const afterSave = p => (p.oauth ? 'svc_saved_next_sign_in' : p.reach === 'stream' ? 'svc_saved_stream' : p.reach ? 'cns_svc_saved' : 'svc_saved_next_test');
const save = p => run(p.key, async () => {
    const f = form(p);
    await call(`/${p.key}`, 'PUT', { config: f.config, secret_id: f.secret_id || null, secret_value: f.secret_value || null, label: f.label || null });
    f.secret_value = '';
    notice.value = t(`c_personal.${afterSave(p)}`);
    router.reload({ only: ['providers', 'secrets'], onSuccess: () => { const fresh = props.providers.find(x => x.key === p.key); if (fresh) forms[p.key] = blank(fresh); } });
});
const test = p => run(p.key, async () => { const r = await call(`/${p.key}/test`, 'POST'); notice.value = `${p.name}: ${r.message}`; refresh(); });
const sync = p => run(p.key, async () => { const r = await call(`/${p.key}/sync`, 'POST'); notice.value = `${p.name}: ${r.message}`; refresh(); });
// Lane many-accounts (W-0606): removing one account takes its copied items with it, or leaves them as the person's own.
// A large account is removed in parts: the server answers 202 until its items are gone.
const keepItems = reactive({});
const copies = p => ['microsoft', 'google'].includes(p.id);
const remove = p => run(p.key, async () => {
    let done = false;
    for (let i = 0; i < 50 && !done; i++) {
        const r = await call(`/${p.key}`, 'DELETE', { keep_items: Boolean(keepItems[p.key]) });
        done = !r || r.done !== false;
    }
    // The account is still there when its items are not all gone. The person presses the button again.
    if (!done) throw new Error(t('c_personal.failed'));
    delete forms[p.key]; openKey.value = ''; notice.value = t('c_personal.mac_removed'); refresh();
});
const act = (p, a) => run(p.key, async () => {
    const r = await call(`/${p.key}/run/${a.id}`, 'POST', { params: actionForms[`${p.key}:${a.id}`] || {} });
    answers[p.key] = { name: a.name, ok: r.ok, status: r.status, text: typeof r.answer === 'string' ? r.answer : JSON.stringify(r.answer, null, 2) };
});
const params = (p, a) => actionForms[`${p.key}:${a.id}`] || (actionForms[`${p.key}:${a.id}`] = {});
/* Lane many-accounts (W-0606): a further account of the same service. The person gives its name. The node picks
   a free key and copies the service settings of the open account, so the person only signs in with the other account. */
const accountsOf = p => props.providers.filter(x => x.id === p.id && x.saved);
function addAnother(p) {
    const name = (another[p.id] || '').trim();
    if (!name) return;
    run(p.key, async () => {
        refuseInRehearsal();
        const r = await csrfFetch('/connections/accounts', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ service: p.id, name, copy_from: p.key }) });
        if (!r.ok) throw new Error((await r.json().catch(() => ({}))).message || t('c_personal.failed'));
        const made = await r.json();
        another[p.id] = ''; openKey.value = made.key; refresh();
    });
}
</script>
<template>
    <MePage :title="inStep ? t(`c_setupconnect.part_${part}_t`) : t('c_personal.set_nav_services')">
        <template #intro>{{ inStep ? t(`c_setupconnect.part_${part}_b`) : t('c_personal.svc_intro') }}</template>
        <template v-if="!inStep" #actions>
            <Link class="btn btn--ghost btn--sm" href="/connections/payments"><Icon name="briefcase" size="sm" />{{ t('c_personal.pay_link') }}</Link>
            <Link class="btn btn--ghost btn--sm" href="/connections/chats"><Icon name="message-square" size="sm" />{{ t('c_personal.clk_svc_link') }}</Link>
            <Link class="btn btn--ghost btn--sm" href="/broadcasts/send"><Icon name="play" size="sm" />{{ t('c_personal.pbr_link') }}</Link>
            <Link class="btn btn--ghost btn--sm" href="/settings"><Icon name="sliders" size="sm" />{{ t('c_me.all_settings') }}</Link>
        </template>
        <template #tabs>
            <Field :label="t('c_personal.svc_find')">
                <template #control="{ id }"><input :id="id" class="field-input" v-model="find" type="search" maxlength="60" :placeholder="t('c_personal.svc_find_hint')"></template>
            </Field>
        </template>

        <FlowLaunchCards v-if="!inStep" surface="connections.services" :level="2" />
        <template v-if="inStep">
            <p v-if="rehearsal" class="frame-chip frame-chip--info svc-note" role="note"><Icon name="info" size="sm" />{{ t('c_setupconnect.rehearsal_note') }}</p>
            <p v-if="tiles.length" class="frame-row-s">{{ t('c_setupconnect.tiles_order') }}</p>
            <!-- Page 1: the cards that need no outside account. Install and notifications need a secure address. -->
            <div v-if="part === 'no_account'" class="frame-grid">
                <section v-for="c in extra.cards || []" :key="c.id" class="frame-card" :aria-labelledby="`cnx-${c.id}`" :aria-disabled="c.secure && !secure ? 'true' : null">
                    <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="box" size="sm" /></span><h2 :id="`cnx-${c.id}`">{{ t(`c_setupconnect.card_${c.id}_t`) }}</h2></div>
                    <p>{{ t(`c_setupconnect.card_${c.id}_b`) }}</p>
                    <template v-if="c.secure && !secure">
                        <p class="frame-chip frame-chip--warn svc-note"><Icon name="lock" size="sm" />{{ t('c_setupconnect.needs_secure') }}</p>
                        <div class="frame-card-foot"><a class="btn btn--secondary" :href="extra.reach_href">{{ t('c_setupconnect.needs_secure_link') }}</a></div>
                    </template>
                    <template v-else-if="c.id === 'install'">
                        <p v-if="appInstalled" class="frame-chip frame-chip--ok svc-note"><Icon name="check" size="sm" />{{ t('c_setupconnect.card_install_done') }}</p>
                        <div v-else-if="installAvailable" class="frame-card-foot"><Btn variant="primary" @click="installApp">{{ t('c_setupconnect.card_install_go') }}</Btn></div>
                        <p v-else class="frame-row-s">{{ t('c_setupconnect.card_install_wait') }}</p>
                    </template>
                    <div v-else-if="c.href" class="frame-card-foot"><a class="btn btn--secondary" :href="c.href">{{ t('c_setupconnect.card_open') }}</a></div>
                </section>
            </div>
            <p v-if="part === 'token' && extra.assistant_shared" class="frame-chip frame-chip--info svc-note"><Icon name="info" size="sm" />{{ t('c_setupconnect.assistant_shared') }}</p>
            <p v-if="part === 'provider_app' && !extra.reach_saved" class="frame-row-s">{{ t('c_setupconnect.reach_first') }} <a :href="extra.reach_href">{{ t('c_setupconnect.needs_secure_link') }}</a></p>
            <!-- S7.2: an opt-in look at the home network, and a device added by its address. -->
            <section v-if="part === 'devices' && extra.discovery" class="frame-card" aria-labelledby="cnx-scan">
                <template v-if="extra.discovery.scan_url">
                    <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="search" size="sm" /></span><h2 id="cnx-scan">{{ t('c_setupconnect.scan_ask') }}</h2></div>
                    <p class="frame-row-s">{{ t('c_setupconnect.scan_note') }}</p>
                    <div class="frame-card-foot"><Btn variant="primary" :disabled="busy === 'scan'" @click="scan">{{ t('c_setupconnect.scan_yes') }}</Btn></div>
                    <p v-if="scanning" role="status" class="frame-row-s">{{ t('c_setupconnect.scan_running') }}</p>
                </template>
                <div v-else class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="cnx-scan">{{ t('c_setupconnect.manual_t') }}</h2></div>
                <template v-if="found">
                    <p role="status">{{ found.length ? t('c_setupconnect.scan_found', { n: found.length }) : t('c_setupconnect.scan_none') }}</p>
                    <ul v-if="found.length" class="frame-list">
                        <li v-for="d in found" :key="d.kind + d.address" class="frame-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ d.service }}<template v-if="d.name"> · {{ d.name }}</template></span>
                                <span class="frame-row-s">{{ d.address }}{{ d.port ? ':' + d.port : '' }}</span>
                            </span>
                            <span class="frame-row-end"><Btn variant="secondary" size="sm" @click="useFound(d)">{{ t('c_setupconnect.scan_connect') }}</Btn></span>
                        </li>
                    </ul>
                </template>
                <h3 v-if="extra.discovery.scan_url">{{ t('c_setupconnect.manual_t') }}</h3>
                <form class="me-form" @submit.prevent="addByAddress">
                    <div class="me-form-pair">
                        <Field :label="t('c_setupconnect.manual_kind')">
                            <template #control="{ id }"><select :id="id" v-model="manual.kind" class="select">
                                    <option v-for="k in extra.discovery.kinds" :key="k" :value="k">{{ t(`c_setupconnect.kind_${k}`) }}</option>
                                </select></template>
                        </Field>
                        <Field :label="t('c_setupconnect.manual_address')" :hint="t('c_setupconnect.manual_address_hint')">
                            <template #control="{ id, describedBy }"><input :id="id" v-model="manual.address" :aria-describedby="describedBy" class="field-input" maxlength="260" required autocomplete="off" autocapitalize="off" spellcheck="false"></template>
                        </Field>
                    </div>
                    <div><Btn type="submit" variant="secondary" :disabled="busy === 'manual'">{{ t('c_setupconnect.manual_go') }}</Btn></div>
                </form>
                <p class="frame-row-s">{{ t('c_setupconnect.owner_device_note') }}</p>
            </section>
        </template>

        <!-- Open: the steps, in order, in plain words. -->
        <section v-for="p in opened" :key="p.key" ref="openCard" class="frame-card svc-open" :aria-labelledby="`svc-${p.key}`">
            <div class="frame-card-head">
                <span class="frame-mk sp-me" aria-hidden="true">{{ p.name.charAt(0) }}</span>
                <h2 :id="`svc-${p.key}`">{{ p.name }}<span v-if="p.label" class="frame-row-s"> · {{ p.label }}</span></h2>
                <span class="frame-chip" :class="state(p).cls"><Icon :name="state(p).icon" size="sm" />{{ state(p).word }}</span>
                <Btn variant="ghost" size="sm" @click="toggle(p)"><Icon name="x" size="sm" />{{ t('c_personal.svc_close') }}</Btn>
            </div>
            <p>{{ p.does }}</p>
            <p v-if="notice" role="status" class="frame-chip frame-chip--ok svc-note"><Icon name="check" size="sm" />{{ notice }}</p>
            <p v-if="error" role="alert" class="field-error"><Icon name="alert-triangle" size="sm" /> {{ error }}</p>
            <p v-if="p.saved?.last_status && p.saved.last_status !== 'ok'" class="frame-chip frame-chip--warn svc-note"><Icon name="alert-triangle" size="sm" />{{ p.saved.last_message || t('c_personal.svc_state_problem') }}</p>
            <FollowerLine v-if="p.followers" :row="p.followers" />
            <div v-if="RECIPES[p.id] && !rehearsal" class="frame-card-foot"><a class="btn btn--primary" :href="`/connections/services/${p.key}/setup`"><Icon name="list-checks" size="sm" />{{ t('c_personal.srp_start') }}</a></div>

            <ol class="svc-steps">
                <li v-if="p.oauth">
                    <h3>{{ t('c_personal.svc_step_app', { name: p.name }) }}</h3>
                    <p>{{ t('c_personal.svc_step_app_body') }}</p>
                    <div v-if="p.docs" class="frame-card-foot"><a class="btn btn--secondary" :href="p.docs" target="_blank" rel="noopener noreferrer"><Icon name="external-link" size="sm" />{{ t('c_personal.svc_open_docs', { name: p.name }) }}</a></div>
                    <CopyValue :label="t('c_me.svc_redirect')" :value="p.redirect_uri" />
                </li>
                <li v-else-if="p.secret && p.docs">
                    <h3>{{ t('c_personal.svc_step_key', { name: p.name }) }}</h3>
                    <p>{{ t('c_personal.svc_step_key_body') }}</p>
                    <div class="frame-card-foot"><a class="btn btn--secondary" :href="p.docs" target="_blank" rel="noopener noreferrer"><Icon name="external-link" size="sm" />{{ t('c_personal.svc_open_docs', { name: p.name }) }}</a></div>
                </li>
                <li>
                    <h3>{{ t('c_personal.svc_step_enter') }}</h3>
                    <form class="me-form" @submit.prevent="save(p)">
                        <!-- Lane many-accounts: the name the person gives this account. The lists of mail, events and contacts show it. -->
                        <Field :label="t('c_personal.mac_name')" :hint="t('c_personal.mac_name_hint')">
                            <template #control="{ id, describedBy }"><input :id="id" :aria-describedby="describedBy" class="field-input" v-model="form(p).label" :name="`${p.key}-account-name`" maxlength="60" autocomplete="off"></template>
                        </Field>
                        <Field v-for="f in p.fields" :key="f.key" :label="f.label">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="form(p).config[f.key]" :name="`${p.key}-${f.key}`" :required="f.required" maxlength="300" autocomplete="off" autocapitalize="off" spellcheck="false" data-1p-ignore data-lpignore="true"></template>
                        </Field>
                        <template v-if="p.secret">
                            <SecretInput v-model="form(p).secret_value" :label="p.secret" :name="`key-${p.key}`" :hint="t('c_personal.svc_secret_note')"
                                         :placeholder="form(p).secret_id ? t('c_personal.svc_secret_kept') : t('c_personal.svc_secret_paste')" />
                            <details v-if="secrets.length" class="svc-more">
                                <summary>{{ t('c_personal.svc_secret_pick') }}</summary>
                                <Field :label="t('c_personal.svc_pick_secret')">
                                    <template #control="{ id }"><select :id="id" class="select" v-model="form(p).secret_id">
                                            <option value="">{{ t('c_personal.svc_secret_none') }}</option>
                                            <option v-for="sec in secrets" :key="sec.id" :value="sec.id">{{ sec.name }}{{ sec.hint ? ' …' + sec.hint : '' }}</option>
                                        </select></template>
                                </Field>
                            </details>
                        </template>
                        <p v-if="p.stream?.how" class="frame-row-s">{{ p.stream.how }}</p>
                        <div><Btn type="submit" variant="primary" :disabled="busy === p.key || (p.secret && !p.secret_optional && !form(p).secret_id && !form(p).secret_value)">{{ t('c_personal.svc_save') }}</Btn></div>
                    </form>
                </li>
                <li v-if="p.oauth">
                    <h3>{{ t('c_personal.svc_step_sign_in', { name: p.name }) }}</h3>
                    <p v-if="!p.saved" class="frame-row-s">{{ t('c_personal.svc_oauth_save_first') }}</p>
                    <p v-else-if="rehearsal" class="frame-row-s">{{ t('c_setupconnect.rehearsal_note') }}</p>
                    <template v-else>
                        <p>{{ p.saved.account_connected ? t('c_personal.svc_oauth_connected') : t('c_personal.svc_step_sign_in_body', { name: p.name }) }}</p>
                        <div class="frame-card-foot"><a class="btn" :class="p.saved.account_connected ? 'btn--secondary' : 'btn--primary'" :href="`/connections/services/${p.key}/oauth/start`">{{ p.saved.account_connected ? t('c_personal.svc_oauth_again') : t('c_personal.svc_sign_in_to', { name: p.name }) }}</a></div>
                    </template>
                </li>
                <li v-if="!p.reach">
                    <h3>{{ t('c_personal.svc_step_check') }}</h3>
                    <p v-if="!p.saved" class="frame-row-s">{{ t('c_personal.svc_check_later') }}</p>
                    <template v-else>
                        <div class="frame-card-foot">
                            <Btn variant="secondary" :disabled="busy === p.key" @click="test(p)"><Icon name="check" size="sm" />{{ t('c_personal.svc_test') }}</Btn>
                            <Btn v-if="['microsoft', 'google'].includes(p.id) && p.saved.account_connected" variant="secondary" :disabled="busy === p.key" @click="sync(p)"><Icon name="refresh-cw" size="sm" />{{ t('c_personal.svc_oauth_sync') }}</Btn>
                        </div>
                        <details v-if="p.actions?.length" class="svc-more">
                            <summary>{{ t('c_personal.svc_actions') }}</summary>
                            <form v-for="a in p.actions" :key="a.id" class="me-form svc-action" @submit.prevent="act(p, a)">
                                <Field v-for="pa in a.params" :key="pa.key" :label="pa.label">
                                    <template #control="{ id }"><input :id="id" class="field-input" v-model="params(p, a)[pa.key]" :required="pa.required" maxlength="4000"></template>
                                </Field>
                                <div class="frame-card-foot">
                                    <Btn type="submit" variant="secondary" :disabled="busy === p.key">{{ a.name }}</Btn>
                                    <span v-if="a.method !== 'GET'" class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.svc_action_writes') }}</span>
                                </div>
                            </form>
                            <div v-if="answers[p.key]" role="status">
                                <p><strong>{{ answers[p.key].name }}</strong>
                                    <span class="frame-chip" :class="answers[p.key].ok ? 'frame-chip--ok' : 'frame-chip--warn'"><Icon :name="answers[p.key].ok ? 'check' : 'alert-triangle'" size="sm" />{{ answers[p.key].ok ? t('c_me.svc_answer_ok') : t('c_me.svc_answer_bad') }}</span></p>
                                <details><summary>{{ t('c_me.svc_answer_full') }}</summary><pre tabindex="0" role="region" :aria-label="t('c_frame.scroll_box')" class="svc-answer">{{ answers[p.key].text }}</pre></details>
                            </div>
                        </details>
                    </template>
                </li>
            </ol>

            <template v-if="p.saved">
                <!-- Lane many-accounts (W-0606): the person's accounts of this service by name, with add and remove. -->
                <h3>{{ t('c_personal.mac_accounts_title', { name: p.name }) }}</h3>
                <ul class="frame-list">
                    <li v-for="a in accountsOf(p)" :key="a.key" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ a.label || a.name }}</span></span>
                        <span class="frame-row-end">
                            <span class="frame-chip" :class="state(a).cls"><Icon :name="state(a).icon" size="sm" />{{ state(a).word }}</span>
                            <span v-if="a.key === p.key" class="frame-chip frame-chip--info"><Icon name="check" size="sm" />{{ t('c_me.svc_open_now') }}</span>
                            <Btn v-else variant="secondary" size="sm" @click="toggle(a)">{{ t('c_personal.svc_manage') }}</Btn>
                        </span>
                    </li>
                </ul>
                <form class="me-form" @submit.prevent="addAnother(p)">
                    <Field :label="t('c_personal.mac_add_name')" :hint="t('c_personal.mac_add_note')">
                        <template #control="{ id, describedBy }"><input :id="id" :aria-describedby="describedBy" class="field-input" v-model="another[p.id]" maxlength="60" required></template>
                    </Field>
                    <div><Btn type="submit" variant="secondary" :disabled="busy === p.key"><Icon name="plus" size="sm" />{{ t('c_personal.mac_add_go') }}</Btn></div>
                </form>
                <template v-if="copies(p)">
                    <p class="frame-row-s">{{ t('c_personal.mac_remove_what') }}</p>
                    <CheckboxField v-model="keepItems[p.key]">{{ t('c_personal.mac_keep') }}</CheckboxField>
                </template>
                <div class="frame-card-foot"><Btn variant="danger" :disabled="busy === p.key" @click="remove(p)">{{ copies(p) ? t('c_personal.mac_remove') : t('c_personal.svc_remove') }}</Btn></div>
            </template>
        </section>

        <!-- Closed: one row per service with its name, what it does, its state and one button. -->
        <section v-for="s in sections" :key="s.id" class="frame-card" :aria-labelledby="`svc-group-${s.id}`">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon :name="s.id === 'mine' ? 'check' : 'box'" size="sm" /></span><h2 :id="`svc-group-${s.id}`">{{ s.name }}</h2></div>
            <ul class="frame-list">
                <li v-for="p in s.items" :key="p.key" class="frame-row">
                    <span class="frame-row-main">
                        <span :id="`svc-${p.key}`" class="frame-row-t">{{ p.name }}<template v-if="p.label"> · {{ p.label }}</template></span>
                        <span class="frame-row-s">{{ p.does }}</span>
                        <span v-if="p.saved" class="frame-row-s">{{ ownerText(p) }}</span>
                        <span v-if="part === 'token' && extra.assistant_shared && ['model', 'local_model'].includes(p.id)" class="frame-row-s">{{ t('c_setupconnect.assistant_shared') }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span class="frame-chip" :class="state(p).cls"><Icon :name="state(p).icon" size="sm" />{{ state(p).word }}</span>
                        <Btn :variant="p.saved ? 'secondary' : 'primary'" size="sm" :aria-describedby="`svc-${p.key}`" @click="toggle(p)">{{ p.saved ? t('c_personal.svc_manage') : t('c_personal.svc_connect') }}</Btn>
                    </span>
                </li>
            </ul>
        </section>
        <!-- Setup flow: the cards that match no chosen help tile, folded under More. -->
        <details v-if="moreItems.length" class="frame-card svc-more">
            <summary>{{ t('c_setupconnect.more') }}</summary>
            <p class="frame-row-s">{{ t('c_setupconnect.more_note') }}</p>
            <ul class="frame-list">
                <li v-for="p in moreItems" :key="p.key" class="frame-row">
                    <span class="frame-row-main">
                        <span :id="`svc-more-${p.key}`" class="frame-row-t">{{ p.name }}<template v-if="p.label"> · {{ p.label }}</template></span>
                        <span class="frame-row-s">{{ p.does }}</span>
                        <span v-if="p.saved" class="frame-row-s">{{ ownerText(p) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span class="frame-chip" :class="state(p).cls"><Icon :name="state(p).icon" size="sm" />{{ state(p).word }}</span>
                        <Btn :variant="p.saved ? 'secondary' : 'primary'" size="sm" :aria-describedby="`svc-more-${p.key}`" @click="toggle(p)">{{ p.saved ? t('c_personal.svc_manage') : t('c_personal.svc_connect') }}</Btn>
                    </span>
                </li>
            </ul>
        </details>
        <EmptyState v-if="!sections.length && !moreItems.length && !opened.length" icon="search" :title="t('c_personal.svc_find_none')" :body="t('c_me.svc_find_none_body')">
            <Btn v-if="find" variant="ghost" size="sm" @click="find = ''">{{ t('c_me.svc_find_clear') }}</Btn>
        </EmptyState>
        <!-- Lane setup-recipes (W-0561): the guided setups of the services of the node itself. -->
        <section v-if="nodeCards.length" class="frame-card" aria-labelledby="svc-node">
            <div class="frame-card-head"><span class="frame-mk sp-box" aria-hidden="true"><Icon name="box" size="sm" /></span><h2 id="svc-node">{{ inStep ? t('c_setupconnect.node_cards_t') : t('c_personal.srp_node_list_t') }}</h2></div>
            <p class="frame-row-s">{{ t('c_personal.srp_node_list_b') }}</p>
            <ul class="frame-list">
                <li v-for="rid in nodeCards" :key="rid"><a class="frame-row" :href="`/connections/setup/${rid}`">
                    <span class="frame-row-main"><span class="frame-row-t">{{ t(`c_personal.srp_${rid}_name`) }}</span></span>
                    <span class="frame-row-end"><Icon name="chevron-right" size="sm" /></span>
                </a></li>
            </ul>
        </section>
        <!-- Lane follower-counts: the person's own numbers, when an account that counts followers is connected. -->
        <ReachSection v-if="!inStep && (providers || []).some((p) => p.followers)" />
        <!-- Setup flow: the step goes on. The cards save on their own forms. -->
        <div v-if="inStep && setup" class="frame-card-foot">
            <a v-if="setup.back_url" class="btn btn--secondary" :href="setup.back_url"><Icon name="arrow-left" size="sm" />{{ t('c_setupconnect.back') }}</a>
            <Btn variant="primary" :disabled="stepBusy" @click="finishStep">{{ t('c_setupconnect.continue') }}<Icon name="arrow-right" size="sm" /></Btn>
            <p v-if="stepError" role="alert" class="field-error">{{ stepError }}</p>
        </div>
    </MePage>
</template>

<style scoped>
/* A row wraps on a narrow screen, so its actions go under the text. */
.svc-note { white-space: normal; justify-self: start; }
.svc-open { border-color: var(--gov-primary); }
.svc-open .frame-card-head { flex-wrap: wrap; }
.svc-open .frame-mk { font-weight: 700; }
/* The numbered steps of an open service. */
.svc-steps { counter-reset: step; list-style: none; padding: 0; margin: var(--space-3) 0; display: grid; gap: var(--space-3); }
.svc-steps > li { counter-increment: step; display: grid; grid-template-columns: auto minmax(0, 1fr); gap: var(--space-2) var(--space-3); align-items: start;
  padding: var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); background: var(--gov-surface-2, var(--gov-surface)); }
.svc-steps > li::before { content: counter(step); inline-size: 2rem; block-size: 2rem; border-radius: var(--radius-full); display: grid; place-items: center;
  font-weight: 700; border: 2px solid var(--gov-fg-muted); color: var(--gov-fg); }
.svc-steps > li > * { grid-column: 2; min-inline-size: 0; }
.svc-steps h3 { margin: 0; font-size: var(--text-base); }
.svc-more > summary { cursor: pointer; font-weight: 600; min-block-size: var(--frame-target); display: flex; align-items: center; }
.svc-action { margin-block: var(--space-3); }
.svc-answer { max-block-size: 20rem; overflow: auto; }
@media (max-width: 40rem) {
  .svc-steps > li { grid-template-columns: minmax(0, 1fr); }
  .svc-steps > li > * { grid-column: 1; }
}
</style>
