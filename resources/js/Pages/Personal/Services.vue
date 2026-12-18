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

/* The state of one card in a word: connected, needs a sign-in, saved, or not set up. */
function state(p) {
    if (!p.saved) return { word: t('c_personal.svc_state_none'), cls: '' };
    if (p.saved.last_status && p.saved.last_status !== 'ok') return { word: t('c_personal.svc_state_problem'), cls: 'settings-pill--warn' };
    if (p.oauth && !p.saved.account_connected) return { word: t('c_personal.svc_state_sign_in'), cls: 'settings-pill--warn' };
    if (p.oauth || p.saved.last_status === 'ok') return { word: t('c_personal.svc_state_connected'), cls: 'settings-pill--ok' };
    return { word: t('c_personal.svc_saved'), cls: 'settings-pill--ok' };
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
const save = p => run(p.key, async () => {
    const f = form(p);
    await call(`/${p.key}`, 'PUT', { config: f.config, secret_id: f.secret_id || null, secret_value: f.secret_value || null, label: f.label || null });
    f.secret_value = '';
    notice.value = p.oauth ? t('c_personal.svc_saved_next_sign_in') : t('c_personal.svc_saved_next_test');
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
const copy = text => run('', async () => { await navigator.clipboard.writeText(text); notice.value = t('c_personal.copied'); });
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
    <MePage settings :title="inStep ? t(`c_setupconnect.part_${part}_t`) : t('c_personal.set_nav_services')">
        <template #intro>{{ inStep ? t(`c_setupconnect.part_${part}_b`) : t('c_personal.svc_intro') }}</template>
        <template v-if="inStep">
            <p v-if="rehearsal" class="muted" role="note">{{ t('c_setupconnect.rehearsal_note') }}</p>
            <p v-if="tiles.length" class="muted">{{ t('c_setupconnect.tiles_order') }}</p>
            <!-- Page 1: the cards that need no outside account. Install and notifications need a secure address. -->
            <div v-if="part === 'no_account'" class="settings-tiles">
                <article v-for="c in extra.cards || []" :key="c.id" class="settings-tile" :aria-labelledby="`cnx-${c.id}`" :aria-disabled="c.secure && !secure ? 'true' : null">
                    <h3 :id="`cnx-${c.id}`">{{ t(`c_setupconnect.card_${c.id}_t`) }}</h3>
                    <p>{{ t(`c_setupconnect.card_${c.id}_b`) }}</p>
                    <template v-if="c.secure && !secure">
                        <p class="muted">{{ t('c_setupconnect.needs_secure') }}</p>
                        <p><a class="btn btn--secondary" :href="extra.reach_href">{{ t('c_setupconnect.needs_secure_link') }}</a></p>
                    </template>
                    <template v-else-if="c.id === 'install'">
                        <p v-if="appInstalled" class="muted">{{ t('c_setupconnect.card_install_done') }}</p>
                        <Btn v-else-if="installAvailable" variant="primary" @click="installApp">{{ t('c_setupconnect.card_install_go') }}</Btn>
                        <p v-else class="muted">{{ t('c_setupconnect.card_install_wait') }}</p>
                    </template>
                    <p v-else-if="c.href"><a class="btn btn--secondary" :href="c.href">{{ t('c_setupconnect.card_open') }}</a></p>
                </article>
            </div>
            <p v-if="part === 'token' && extra.assistant_shared" class="settings-notice">{{ t('c_setupconnect.assistant_shared') }}</p>
            <p v-if="part === 'provider_app' && !extra.reach_saved" class="settings-notice">{{ t('c_setupconnect.reach_first') }} <a :href="extra.reach_href">{{ t('c_setupconnect.needs_secure_link') }}</a></p>
            <!-- S7.2: an opt-in look at the home network, and a device added by its address. -->
            <section v-if="part === 'devices' && extra.discovery" class="app-setting-card" aria-labelledby="cnx-scan">
                <template v-if="extra.discovery.scan_url">
                    <h2 id="cnx-scan">{{ t('c_setupconnect.scan_ask') }}</h2>
                    <p class="muted">{{ t('c_setupconnect.scan_note') }}</p>
                    <Btn variant="primary" :disabled="busy === 'scan'" @click="scan">{{ t('c_setupconnect.scan_yes') }}</Btn>
                    <p v-if="scanning" role="status">{{ t('c_setupconnect.scan_running') }}</p>
                </template>
                <h2 v-else id="cnx-scan">{{ t('c_setupconnect.manual_t') }}</h2>
                <template v-if="found">
                    <p role="status">{{ found.length ? t('c_setupconnect.scan_found', { n: found.length }) : t('c_setupconnect.scan_none') }}</p>
                    <ul>
                        <li v-for="d in found" :key="d.kind + d.address" class="cluster">
                            <span><strong>{{ d.service }}</strong> {{ d.name || '' }} <span class="muted">{{ d.address }}{{ d.port ? ':' + d.port : '' }}</span></span>
                            <Btn variant="secondary" @click="useFound(d)">{{ t('c_setupconnect.scan_connect') }}</Btn>
                        </li>
                    </ul>
                </template>
                <h3 v-if="extra.discovery.scan_url">{{ t('c_setupconnect.manual_t') }}</h3>
                <form class="cluster" @submit.prevent="addByAddress">
                    <Field :label="t('c_setupconnect.manual_kind')">
                        <template #control="{ id }"><select :id="id" v-model="manual.kind" class="select">
                                <option v-for="k in extra.discovery.kinds" :key="k" :value="k">{{ t(`c_setupconnect.kind_${k}`) }}</option>
                            </select></template>
                    </Field>
                    <Field :label="t('c_setupconnect.manual_address')" :hint="t('c_setupconnect.manual_address_hint')">
                        <template #control="{ id, describedBy }"><input :id="id" v-model="manual.address" :aria-describedby="describedBy" class="field-input" maxlength="260" required autocomplete="off" autocapitalize="off" spellcheck="false"></template>
                    </Field>
                    <Btn type="submit" variant="secondary" :disabled="busy === 'manual'">{{ t('c_setupconnect.manual_go') }}</Btn>
                </form>
                <p class="muted">{{ t('c_setupconnect.owner_device_note') }}</p>
            </section>
        </template>
        <template v-else>
        <p><Link class="btn btn--secondary" href="/broadcasts/send">{{ t('c_personal.pbr_link') }}</Link> <span class="muted">{{ t('c_personal.pbr_link_note') }}</span></p>
        <!-- Lane pay-connections (W-0750): the Payments section of the connections area. -->
        <p><Link class="btn btn--secondary" href="/connections/payments">{{ t('c_personal.pay_link') }}</Link> <span class="muted">{{ t('c_personal.pay_link_note') }}</span></p>
        </template>

        <Field :label="t('c_personal.svc_find')">
            <template #control="{ id }"><input :id="id" class="field-input" v-model="find" type="search" maxlength="60" :placeholder="t('c_personal.svc_find_hint')"></template>
        </Field>

        <!-- Open: the steps, in order, in plain words. -->
        <section v-for="p in opened" :key="p.key" ref="openCard" class="app-setting-card settings-tile--open" :aria-labelledby="`svc-${p.key}`">
            <div class="cluster" style="justify-content: space-between">
                <h3 :id="`svc-${p.key}`">{{ p.name }}<span v-if="p.label" class="muted"> · {{ p.label }}</span> <span class="settings-pill" :class="state(p).cls">{{ state(p).word }}</span></h3>
                <Btn variant="ghost" @click="toggle(p)">{{ t('c_personal.svc_close') }}</Btn>
            </div>
            <p>{{ p.does }}</p>
            <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
            <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
            <p v-if="p.saved?.last_status && p.saved.last_status !== 'ok'" class="settings-notice settings-notice--error">{{ p.saved.last_message }}</p>
            <p v-if="RECIPES[p.id] && !rehearsal"><a class="btn btn--secondary" :href="`/connections/services/${p.key}/setup`">{{ t('c_personal.srp_start') }}</a></p>

            <ol class="settings-steps">
                <li v-if="p.oauth">
                    <h4>{{ t('c_personal.svc_step_app', { name: p.name }) }}</h4>
                    <p>{{ t('c_personal.svc_step_app_body') }}</p>
                    <p v-if="p.docs"><a class="btn btn--secondary" :href="p.docs" target="_blank" rel="noopener noreferrer">{{ t('c_personal.svc_open_docs', { name: p.name }) }}</a></p>
                    <p>{{ t('c_personal.svc_oauth_redirect') }}</p>
                    <div class="settings-copy"><code>{{ p.redirect_uri }}</code><Btn variant="secondary" @click="copy(p.redirect_uri)">{{ t('c_personal.copy') }}</Btn></div>
                </li>
                <li v-else-if="p.secret && p.docs">
                    <h4>{{ t('c_personal.svc_step_key', { name: p.name }) }}</h4>
                    <p>{{ t('c_personal.svc_step_key_body') }}</p>
                    <p><a class="btn btn--secondary" :href="p.docs" target="_blank" rel="noopener noreferrer">{{ t('c_personal.svc_open_docs', { name: p.name }) }}</a></p>
                </li>
                <li>
                    <h4>{{ t('c_personal.svc_step_enter') }}</h4>
                    <form @submit.prevent="save(p)">
                        <!-- Lane many-accounts: the name the person gives this account. The lists of mail, events and contacts show it. -->
                        <Field :label="t('c_personal.mac_name')" :hint="t('c_personal.mac_name_hint')">
                            <template #control="{ id, describedBy }"><input :id="id" :aria-describedby="describedBy" class="field-input" v-model="form(p).label" :name="`${p.key}-account-name`" maxlength="60" autocomplete="off"></template>
                        </Field>
                        <Field v-for="f in p.fields" :key="f.key" :label="f.label">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="form(p).config[f.key]" :name="`${p.key}-${f.key}`" :required="f.required" maxlength="300" autocomplete="off" autocapitalize="off" spellcheck="false" data-1p-ignore data-lpignore="true"></template>
                        </Field>
                        <template v-if="p.secret">
                            <Field :label="p.secret">
                                <template #control="{ id }"><input :id="id" v-model="form(p).secret_value" type="text" class="field-input settings-secret" maxlength="8000" autocomplete="off" autocapitalize="off" spellcheck="false" data-1p-ignore data-lpignore="true" :name="`key-${p.key}`" :required="!p.secret_optional && !form(p).secret_id" :placeholder="form(p).secret_id ? t('c_personal.svc_secret_kept') : t('c_personal.svc_secret_paste')"></template>
                            </Field>
                            <p class="muted">{{ t('c_personal.svc_secret_note') }}</p>
                            <details v-if="secrets.length">
                                <summary>{{ t('c_personal.svc_secret_pick') }}</summary>
                                <Field :label="t('c_personal.svc_pick_secret')">
                                    <template #control="{ id }"><select :id="id" class="select" v-model="form(p).secret_id">
                                            <option value="">{{ t('c_personal.svc_secret_none') }}</option>
                                            <option v-for="sec in secrets" :key="sec.id" :value="sec.id">{{ sec.name }}{{ sec.hint ? ' …' + sec.hint : '' }}</option>
                                        </select></template>
                                </Field>
                            </details>
                        </template>
                        <p v-if="p.stream?.how" class="muted">{{ p.stream.how }}</p>
                        <Btn type="submit" variant="primary" :disabled="busy === p.key">{{ t('c_personal.svc_save') }}</Btn>
                    </form>
                </li>
                <li v-if="p.oauth">
                    <h4>{{ t('c_personal.svc_step_sign_in', { name: p.name }) }}</h4>
                    <p v-if="!p.saved" class="muted">{{ t('c_personal.svc_oauth_save_first') }}</p>
                    <p v-else-if="rehearsal" class="muted">{{ t('c_setupconnect.rehearsal_note') }}</p>
                    <template v-else>
                        <p>{{ p.saved.account_connected ? t('c_personal.svc_oauth_connected') : t('c_personal.svc_step_sign_in_body', { name: p.name }) }}</p>
                        <a class="btn" :class="p.saved.account_connected ? 'btn--secondary' : 'btn--primary'" :href="`/connections/services/${p.key}/oauth/start`">{{ p.saved.account_connected ? t('c_personal.svc_oauth_again') : t('c_personal.svc_sign_in_to', { name: p.name }) }}</a>
                    </template>
                </li>
                <li v-if="!p.reach">
                    <h4>{{ t('c_personal.svc_step_check') }}</h4>
                    <p v-if="!p.saved" class="muted">{{ t('c_personal.svc_check_later') }}</p>
                    <template v-else>
                        <div class="app-setting-actions">
                            <Btn variant="secondary" :disabled="busy === p.key" @click="test(p)">{{ t('c_personal.svc_test') }}</Btn>
                            <Btn v-if="['microsoft', 'google'].includes(p.id) && p.saved.account_connected" variant="secondary" :disabled="busy === p.key" @click="sync(p)">{{ t('c_personal.svc_oauth_sync') }}</Btn>
                        </div>
                        <details v-if="p.actions?.length">
                            <summary>{{ t('c_personal.svc_actions') }}</summary>
                            <form v-for="a in p.actions" :key="a.id" @submit.prevent="act(p, a)">
                                <Field v-for="pa in a.params" :key="pa.key" :label="pa.label">
                                    <template #control="{ id }"><input :id="id" class="field-input" v-model="params(p, a)[pa.key]" :required="pa.required" maxlength="4000"></template>
                                </Field>
                                <Btn type="submit" variant="secondary" :disabled="busy === p.key">{{ a.name }}</Btn>
                                <span v-if="a.method !== 'GET'" class="muted">{{ t('c_personal.svc_action_writes') }}</span>
                            </form>
                            <div v-if="answers[p.key]" role="status">
                                <p><strong>{{ answers[p.key].name }}</strong>
                                    <span class="frame-chip" :class="answers[p.key].ok ? 'frame-chip--ok' : 'frame-chip--warn'"><Icon :name="answers[p.key].ok ? 'check' : 'alert-triangle'" size="sm" />{{ answers[p.key].ok ? t('c_me.svc_answer_ok') : t('c_me.svc_answer_bad') }}</span></p>
                                <details><summary>{{ t('c_me.svc_answer_full') }}</summary><pre class="svc-answer">{{ answers[p.key].text }}</pre></details>
                            </div>
                        </details>
                    </template>
                </li>
            </ol>

            <template v-if="p.saved">
                <!-- Lane many-accounts (W-0606): the person's accounts of this service by name, with add and remove. -->
                <h4>{{ t('c_personal.mac_accounts_title', { name: p.name }) }}</h4>
                <ul class="mac-accounts">
                    <li v-for="a in accountsOf(p)" :key="a.key" class="cluster">
                        <span><strong>{{ a.label || a.name }}</strong> <span class="settings-pill" :class="state(a).cls">{{ state(a).word }}</span></span>
                        <span v-if="a.key === p.key" class="muted">{{ t('c_personal.mac_this_one') }}</span>
                        <Btn v-else variant="secondary" @click="toggle(a)">{{ t('c_personal.svc_manage') }}</Btn>
                    </li>
                </ul>
                <form class="cluster" @submit.prevent="addAnother(p)">
                    <Field :label="t('c_personal.mac_add_name')" :hint="t('c_personal.mac_add_note')">
                        <template #control="{ id, describedBy }"><input :id="id" :aria-describedby="describedBy" class="field-input" v-model="another[p.id]" maxlength="60" required></template>
                    </Field>
                    <Btn type="submit" variant="secondary" :disabled="busy === p.key">{{ t('c_personal.mac_add_go') }}</Btn>
                </form>
                <template v-if="copies(p)">
                    <p class="muted">{{ t('c_personal.mac_remove_what') }}</p>
                    <CheckboxField v-model="keepItems[p.key]">{{ t('c_personal.mac_keep') }}</CheckboxField>
                </template>
                <p><Btn variant="danger" :disabled="busy === p.key" @click="remove(p)">{{ copies(p) ? t('c_personal.mac_remove') : t('c_personal.svc_remove') }}</Btn></p>
            </template>
        </section>

        <template v-for="s in sections" :key="s.id">
            <h2 class="settings-group-title">{{ s.name }}</h2>
            <div class="settings-tiles">
                <template v-for="p in s.items" :key="p.key">
                    <!-- Closed: a tile with the name, what it does, its state and one button. -->
                    <article class="settings-tile" :aria-labelledby="`svc-${p.key}`">
                        <span class="settings-mark" :class="{ 'settings-mark--ok': p.saved }" aria-hidden="true">{{ p.name.charAt(0) }}</span>
                        <h3 :id="`svc-${p.key}`">{{ p.name }}<span v-if="p.label" class="muted"> · {{ p.label }}</span></h3>
                        <p>{{ p.does }}</p>
                        <p><span class="settings-pill" :class="state(p).cls">{{ state(p).word }}</span></p>
                        <p v-if="p.saved" class="muted">{{ ownerText(p) }}</p>
                        <p v-if="part === 'token' && extra.assistant_shared && ['model', 'local_model'].includes(p.id)" class="muted">{{ t('c_setupconnect.assistant_shared') }}</p>
                        <Btn :variant="p.saved ? 'secondary' : 'primary'" @click="toggle(p)">{{ p.saved ? t('c_personal.svc_manage') : t('c_personal.svc_connect') }}</Btn>
                    </article>

                </template>
            </div>
        </template>
        <!-- Setup flow: the cards that match no chosen help tile, folded under More. -->
        <details v-if="moreItems.length">
            <summary>{{ t('c_setupconnect.more') }}</summary>
            <p class="muted">{{ t('c_setupconnect.more_note') }}</p>
            <div class="settings-tiles">
                <article v-for="p in moreItems" :key="p.key" class="settings-tile" :aria-labelledby="`svc-more-${p.key}`">
                    <h3 :id="`svc-more-${p.key}`">{{ p.name }}<span v-if="p.label" class="muted"> · {{ p.label }}</span></h3>
                    <p>{{ p.does }}</p>
                    <p><span class="settings-pill" :class="state(p).cls">{{ state(p).word }}</span></p>
                    <p v-if="p.saved" class="muted">{{ ownerText(p) }}</p>
                    <Btn :variant="p.saved ? 'secondary' : 'primary'" @click="toggle(p)">{{ p.saved ? t('c_personal.svc_manage') : t('c_personal.svc_connect') }}</Btn>
                </article>
            </div>
        </details>
        <p v-if="!sections.length && !moreItems.length" class="muted">{{ t('c_personal.svc_find_none') }}</p>
        <!-- Lane setup-recipes (W-0561): the guided setups of the services of the node itself. -->
        <template v-if="nodeCards.length">
            <h2 class="settings-group-title">{{ inStep ? t('c_setupconnect.node_cards_t') : t('c_personal.srp_node_list_t') }}</h2>
            <p class="muted">{{ t('c_personal.srp_node_list_b') }}</p>
            <ul class="srp-node-list">
                <li v-for="rid in nodeCards" :key="rid"><a :href="`/connections/setup/${rid}`">{{ t(`c_personal.srp_${rid}_name`) }}</a></li>
            </ul>
        </template>
        <!-- Setup flow: the step goes on. The cards save on their own forms. -->
        <div v-if="inStep && setup" class="app-setting-actions">
            <a v-if="setup.back_url" class="btn btn--secondary" :href="setup.back_url">{{ t('c_setupconnect.back') }}</a>
            <Btn variant="primary" :disabled="stepBusy" @click="finishStep">{{ t('c_setupconnect.continue') }}</Btn>
            <p v-if="stepError" role="alert" class="field-error">{{ stepError }}</p>
        </div>
    </MePage>
</template>

.svc-answer { max-block-size: 20rem; overflow: auto; }
<style scoped>
/* Lane many-accounts: the list of a person's accounts of one service. */
.mac-accounts { list-style: none; padding: 0; }
.mac-accounts li { margin-block: 0.5rem; justify-content: space-between; overflow-wrap: anywhere; }
</style>
