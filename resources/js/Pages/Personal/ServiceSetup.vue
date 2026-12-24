<script setup>
/* Lane setup-recipes (W-0561), lane R5 (the provider wizard): the guided setup of one service.
   One page serves every service. The steps come from setupRecipes.json, the values and the
   sign-in from the service's definition (Integrations::catalog, resources/connectors/*.json).
   No service has text of its own in this page: every word of a service is a word key
   (c_personal.srp_<id>_...) and every value it shows is read from the definition.

   family "service": a service of the connected services; the values are saved here.
   family "node": a service of the node itself; the values are entered on the page that owns them.

   The wizard: who owns it first, then the numbered steps, each with the values the provider's
   console asks for (each with a Copy button), a link to the provider's console and help page in
   a new tab, plain fields (never type=password; Show and Hide), the one sign-in button, and the
   result: connected as whom, what it may do, when the present access runs out, and Disconnect.

   Lane guide-core: a service with a guide file (resources/guides/connect) shows that guide in place of
   the steps (Components/Connect/ConnectGuide.vue). An organization as the owner always has a guide. */
import { computed, onMounted, reactive, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import WizardSteps from '@/Components/Wizard/WizardSteps.vue';
import OwnerChoice from '@/Components/Wizard/OwnerChoice.vue';
import CopyValue from '@/Components/Wizard/CopyValue.vue';
import SecretInput from '@/Components/Wizard/SecretInput.vue';
import ConnectGuide from '@/Components/Connect/ConnectGuide.vue';
import QrCode from '@/Components/Sharing/QrCode.vue';
import HELP from '@/lib/setupHelp.json';
import Icon from '@/Components/Ui/Icon.vue';
import { csrfFetch } from '@/lib/csrf';
import { RECIPES, NODE_RECIPES, COMMON_KINDS } from '@/lib/setupRecipes';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';

const props = defineProps({
    family: { type: String, default: 'service' },
    recipe: { type: String, default: '' },
    provider: { type: Object, default: null },
    secrets: { type: Array, default: () => [] },
    operator: { type: Boolean, default: false },
    mailboxes: { type: Array, default: () => [] },
    /** Lane R5: who can own the connection (ServicesController::ownerChoices). */
    owners: { type: Array, default: () => [] },
    /** Lane R5: the signed-in account: since, expires_at, scopes. Never a token. */
    account: { type: Object, default: null },
    /** Lane R5: the service copies calendar and contacts (AccountSync::PROVIDERS). */
    syncs: { type: Boolean, default: false },
    /** Lane guide-core: the guide of the service (ConnectGuideDesk), for the person or for an organization. */
    guide: { type: Object, default: null },
});
const { t } = useI18n();
const fmt = useLocaleFormat();
const page = usePage();
const isNode = props.family === 'node';
// An organization's guide carries no connection of the person, so "provider" is null there.
const id = props.provider?.id || props.recipe;
const key = props.provider?.key || id;
const recipeOf = (isNode ? NODE_RECIPES : RECIPES)[id] || {};
const recipeSteps = recipeOf.steps || [];
const name = isNode ? t(`c_personal.srp_${id}_name`) : (props.provider?.name || props.guide?.name || '');
const w = (k, args) => t(`c_personal.srp_${k}`, args || {});

const cfg = reactive(isNode ? {} : Object.fromEntries((props.provider?.fields || []).map(f => [f.key, props.provider.saved?.config?.[f.key] || ''])));
const secretId = ref(props.provider?.saved?.secret_id || '');
const secretValue = ref('');
const mailbox = ref(props.mailboxes[0]?.id || '');
const ticked = ref(JSON.parse(localStorage.getItem(`srp_${key}`) || '[]'));
const busy = ref(false), error = ref(''), notice = ref(''), found = ref(null), result = ref(null);
const keepItems = ref(true);

const saved = computed(() => !!props.provider?.saved);
const signedIn = computed(() => !!props.provider?.saved?.account_connected);
const connected = computed(() => props.provider?.saved?.last_status === 'ok');
const failed = computed(() => props.provider?.saved?.last_status === 'failed');
const oauth = computed(() => !!props.provider?.oauth);
const providerField = k => props.provider?.fields.find(f => f.key === k);
const stepId = (s, i) => s.key || `${s.kind}-${i}`;
const flash = computed(() => page.props.flash?.status || '');

/* ---- Who owns it: the first step. A saved connection belongs to whoever saved it. */
const firstOwner = props.owners.find(o => o.available && !o.href);
const owner = ref(saved.value && firstOwner ? `${firstOwner.type}:${firstOwner.id || ''}` : '');
const ownerDone = computed(() => isNode || saved.value || owner.value !== '');
const withOwner = !isNode && props.owners.length > 0;
const steps = withOwner ? [{ kind: 'owner' }, ...recipeSteps] : recipeSteps;

function done(s, i) {
    if (s.kind === 'owner') return ownerDone.value;
    if (s.kind === 'fields') return saved.value;
    if (s.kind === 'sign_in') return signedIn.value;
    if (s.kind === 'check') return isNode ? result.value?.ok === true : connected.value;
    if (s.kind === 'pick') return !!props.provider?.saved?.config?.tv_entity;
    return ticked.value.includes(stepId(s, i));
}
const firstOpen = () => Math.max(0, steps.findIndex((s, i) => !done(s, i)));
const at = ref(firstOpen());
const step = computed(() => steps[at.value]);
const title = s => s.kind === 'owner' ? t('c_boxspace.wz_owner_t') : COMMON_KINDS.includes(s.kind) ? w(`step_${s.kind}_t`) : w(`${id}_${s.key}_t`);
function body(s) {
    if (s.kind === 'owner') return t('c_boxspace.wz_owner_b', { name });
    if (s.kind === 'need') return w(`${id}_need`);
    if (s.kind === 'finish') return w(`${id}_done`);
    if (COMMON_KINDS.includes(s.kind)) return w(`step_${s.kind}_b`, { name });
    return w(`${id}_${s.key}_b`);
}
const where = f => w(`${id}_f_${f}`);
/* The provider's help page for this step, and its console (setupRecipes.json "console"). */
const helpLink = s => s.link || (s.docs ? props.provider?.docs : null) || (s.kind === 'need' ? props.provider?.docs : null);
const consoleLink = s => (['read', 'fields', 'need'].includes(s.kind) ? recipeOf.console || null : null);
/* W-0527: the help document of the service on this box, and its video when one is set. */
const helpId = isNode && id === 'public_access' ? 'tunnel' : id;
const helpDoc = HELP.services[helpId] || null;
const video = helpDoc?.video?.startsWith('https://') ? helpDoc.video : '';
const bar = computed(() => steps.map((s, i) => ({ label: title(s), done: done(s, i) })));
/* The values the provider's console asks for: the return address and the permissions. */
const scopes = computed(() => String(props.provider?.oauth?.scopes || '').split(/\s+/).filter(Boolean));
const showValues = s => oauth.value && (s.show === 'redirect' || (s.kind === 'fields' && !recipeSteps.some(x => x.show === 'redirect')));

/* ---- The result. */
const state = computed(() => {
    if (isNode || !saved.value) return 'none';
    if (props.provider.saved.enabled === false) return 'off';
    if (failed.value || (oauth.value && !signedIn.value)) return 'needs';
    if (connected.value) return 'ok';
    return 'saved';
});
const STATE_LOOK = { ok: ['check', 'ok'], needs: ['alert-triangle', 'warn'], off: ['minus', 'muted'], saved: ['info', 'info'] };
const when = v => (v ? fmt.dateTime(v, { dateStyle: 'medium', timeStyle: 'short' }) : '');
const ownerName = computed(() => props.owners.find(o => o.available && !o.href)?.label || '');
const hasCheck = recipeSteps.some(s => s.kind === 'check');

async function call(path, method, data) {
    const r = await csrfFetch(path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined }, t);
    if (!r.ok) throw new Error((await r.json().catch(() => ({}))).message || t('c_personal.failed'));
    return r.status === 204 ? null : r.json();
}
async function run(action) {
    busy.value = true; error.value = ''; notice.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const reload = () => new Promise(ok => router.reload({ only: ['provider', 'secrets', 'mailboxes', 'account', 'owners'], onFinish: ok }));
const base = `/connections/services/${key}`;
const save = () => run(async () => {
    await call(base, 'PUT', { config: { ...cfg }, secret_id: secretId.value || null, secret_value: secretValue.value || null });
    secretValue.value = ''; notice.value = w('saved'); await reload(); next();
});
const check = () => run(async () => {
    result.value = isNode
        ? await call(`/connections/setup/${id}/check`, 'POST', { secret_id: mailbox.value || null })
        : await call(`${base}/setup/check`, 'POST');
    if (!isNode) await reload();
});
const copyNow = () => run(async () => { const r = await call(`${base}/sync`, 'POST'); notice.value = r.message; });
const loadEntities = () => run(async () => { found.value = await call(`/connections/services/home_assistant/entities`, 'GET'); });
const pick = entity => run(async () => { cfg.tv_entity = entity; await call(base, 'PUT', { config: { ...cfg }, secret_id: secretId.value || null }); await reload(); next(); });
/* Disconnect: the saved values, the sign-in and (when asked) the items copied from the account go.
   The key in the vault stays; it is removed on the Connections page. A large account answers 202
   and the page calls again until it is done. */
function disconnect() {
    if (!window.confirm(t('c_boxspace.wz_disconnect_confirm', { name }))) return;
    run(async () => {
        for (let i = 0; i < 40; i++) {
            const r = await csrfFetch(`${base}?keep_items=${keepItems.value ? 1 : 0}`, { method: 'DELETE', headers: { Accept: 'application/json' } }, t);
            if (r.status === 202) continue;
            if (!r.ok) throw new Error((await r.json().catch(() => ({}))).message || t('c_personal.failed'));
            break;
        }
        localStorage.removeItem(`srp_${key}`);
        ticked.value = [];
        await reload();
        notice.value = t('c_boxspace.wz_disconnected', { name });
        go(0);
    });
}

function next() {
    const s = step.value, i = at.value;
    if (!['owner', 'fields', 'sign_in', 'check', 'pick'].includes(s.kind) && !ticked.value.includes(stepId(s, i))) {
        ticked.value.push(stepId(s, i));
        localStorage.setItem(`srp_${key}`, JSON.stringify(ticked.value));
    }
    go(at.value + 1);
}
function go(i) {
    at.value = Math.min(Math.max(i, 0), steps.length - 1);
    notice.value = ''; error.value = ''; result.value = null;
    if (step.value?.kind === 'pick' && connected.value) loadEntities();
}
/* "Done" leaves to Accounts and keys. The first start keeps its own way back (BackToFirstStart). */
/* W-0527: a guide that opened this page (?back=/flows/...) gets the person back. The sign-in at the provider
   leaves this page, so the way back is kept for this tab. */
const BACK = `srp_back_${key}`;
const wayBack = () => {
    const asked = typeof window === 'undefined' ? null : new URLSearchParams(window.location?.search || '').get('back');
    const ok = v => typeof v === 'string' && v.startsWith('/flows/');
    try {
        if (ok(asked)) sessionStorage.setItem(BACK, asked);
        const kept = sessionStorage.getItem(BACK);
        return ok(kept) ? kept : '';
    } catch { return ok(asked) ? asked : ''; }
};
const guideHref = wayBack();
const doneHref = guideHref || '/keys';
const leave = () => { try { sessionStorage.removeItem(BACK); } catch { /* nothing was kept */ } };
const ownerPickedHere = computed(() => owner.value !== '' && !props.owners.find(o => `${o.type}:${o.id || ''}` === owner.value)?.href);
const canGoOn = computed(() => step.value?.kind !== 'owner' || ownerPickedHere.value || saved.value);
onMounted(() => go(at.value));
</script>

<template>
    <MePage settings compact :title="w('title', { name })">
        <template v-if="!isNode && (provider?.does || guide?.does)" #intro>{{ provider?.does || guide.does }}</template>
        <div class="wz">
            <ConnectGuide v-if="guide" :key="guide.owner.type + guide.owner.id + guide.service" :guide="guide" :owners="owners" :back="guideHref" :secrets="isNode ? mailboxes : secrets" />
            <p v-if="guide && notice" role="status" class="wz-msg wz-msg--ok"><Icon name="check" size="sm" />{{ notice }}</p>
            <p v-if="guide && error" role="alert" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" />{{ error }}</p>
            <p v-if="!guide && !steps.length" class="wz-msg wz-msg--bad" role="alert"><Icon name="alert-triangle" size="sm" />{{ w('unknown') }}</p>
            <template v-else>
                <!-- What the provider answered after a sign-in, in its own words. -->
                <div v-if="flash && !guide" class="wz-msg" :class="signedIn ? 'wz-msg--ok' : 'wz-msg--bad'" role="status">
                    <Icon :name="signedIn ? 'check' : 'alert-triangle'" size="sm" />
                    <div class="wz-msg-body"><p>{{ flash }}</p><p v-if="!signedIn">{{ t('c_boxspace.wz_signin_failed_do') }}</p></div>
                </div>

                <!-- The result: connected as whom, what it may do, when it runs out. -->
                <section v-if="state !== 'none'" class="wz-card" aria-labelledby="wz-result">
                    <div class="frame-card-head">
                        <h2 id="wz-result">{{ t('c_boxspace.wz_result_t') }}</h2>
                        <span class="frame-chip" :class="'frame-chip--' + STATE_LOOK[state][1]"><Icon :name="STATE_LOOK[state][0]" size="sm" />{{ t('c_boxspace.wz_state_' + state) }}</span>
                    </div>
                    <dl class="wz-facts">
                        <dt>{{ t('c_boxspace.wz_owned_by') }}</dt>
                        <dd>{{ ownerName ? t('c_boxspace.wz_owned_you', { name: ownerName }) : t('c_setupconnect.owner_you') }}<template v-if="provider.saved.label"> · {{ provider.saved.label }}</template></dd>
                        <template v-if="oauth">
                            <dt>{{ t('c_boxspace.wz_signed_in') }}</dt>
                            <dd><template v-if="signedIn && account?.name">{{ account.name }}. </template>{{ signedIn ? (account?.since ? t('c_boxspace.wz_signed_in_since', { when: when(account.since) }) : t('c_boxspace.wz_yes')) : t('c_boxspace.wz_signed_in_not') }}</dd>
                        </template>
                        <dt>{{ t('c_boxspace.wz_may') }}</dt>
                        <dd>{{ provider.does }}</dd>
                        <template v-if="signedIn && account?.scopes?.length">
                            <dt>{{ t('c_boxspace.wz_permissions') }}</dt>
                            <dd>
                                <details>
                                    <summary>{{ t('c_boxspace.wz_permissions_n', { n: account.scopes.length }) }}</summary>
                                    <ul class="wz-copy-list"><li v-for="s in account.scopes" :key="s"><code>{{ s }}</code></li></ul>
                                </details>
                            </dd>
                        </template>
                        <template v-if="signedIn && account?.expires_at">
                            <dt>{{ t('c_boxspace.wz_runs_to') }}</dt>
                            <dd>{{ t('c_boxspace.wz_runs_to_b', { when: when(account.expires_at) }) }}</dd>
                        </template>
                        <template v-if="provider.saved.last_status">
                            <dt>{{ t('c_boxspace.wz_last_check') }}</dt>
                            <dd>{{ connected ? t('c_boxspace.wz_check_ok') : t('c_boxspace.wz_check_failed') }}<template v-if="provider.saved.last_checked_at"> · {{ when(provider.saved.last_checked_at) }}</template></dd>
                            <template v-if="failed && provider.saved.last_message">
                                <dt>{{ w('result_detail') }}</dt>
                                <dd>{{ provider.saved.last_message }}</dd>
                            </template>
                        </template>
                    </dl>
                    <div class="wz-actions">
                        <Btn v-if="hasCheck" variant="secondary" :disabled="busy" @click="check">{{ w('check_again') }}</Btn>
                        <a v-if="oauth" class="btn btn--secondary" :href="`${base}/oauth/start`">{{ w('sign_in_again') }}</a>
                        <span class="wz-grow"></span>
                        <CheckboxField v-if="syncs" v-model="keepItems">{{ t('c_boxspace.wz_keep_items') }}</CheckboxField>
                        <Btn variant="danger" :disabled="busy" @click="disconnect">{{ t('c_boxspace.wz_disconnect') }}</Btn>
                    </div>
                    <p class="frame-row-s">{{ t('c_boxspace.wz_disconnect_note') }}</p>
                </section>

                <div v-if="!guide" class="wz-layout">
                    <WizardSteps :steps="bar" :at="at" :label="t('c_boxspace.wz_steps', { name })" @go="go" />

                    <section class="wz-card is-now" aria-live="polite" :aria-labelledby="'wz-step-' + at">
                        <span class="wz-count">{{ t('c_boxspace.wz_count', { n: at + 1, total: steps.length }) }}</span>
                        <h2 :id="'wz-step-' + at">{{ title(step) }}</h2>
                        <p>{{ body(step) }}</p>

                        <!-- Who owns it. -->
                        <template v-if="step.kind === 'owner'">
                            <p v-if="saved" class="frame-row-s">{{ t('c_boxspace.wz_owner_fixed') }}</p>
                            <OwnerChoice v-model="owner" :owners="owners" :label="t('c_boxspace.wz_owner_t')" />
                        </template>

                        <!-- The provider's console and help page, in a new tab. -->
                        <div v-if="consoleLink(step) || helpLink(step)" class="wz-links">
                            <a v-if="consoleLink(step)" class="btn btn--secondary" :href="consoleLink(step)" target="_blank" rel="noopener noreferrer">
                                <Icon name="external-link" size="sm" />{{ t('c_boxspace.wz_console', { name }) }}
                            </a>
                            <a v-if="helpLink(step)" class="btn btn--ghost" :href="helpLink(step)" target="_blank" rel="noopener noreferrer">
                                <Icon name="book-open" size="sm" />{{ w('guide') }}
                            </a>
                        </div>
                        <!-- W-0527: the help document on this box, the video when one is set, and the sign-in page as a QR code for a phone. -->
                        <div v-if="helpDoc && ['need', 'read', 'fields'].includes(step.kind)" class="wz-links">
                            <a class="btn btn--ghost" :href="`/help/setup/${helpId}`" target="_blank" rel="noopener"><Icon name="book-open" size="sm" />{{ t('c_setuphelp.ui_help', { name: helpDoc.name }) }}</a>
                            <a v-if="video" class="btn btn--ghost" :href="video" target="_blank" rel="noopener noreferrer" data-setup-video><Icon name="play" size="sm" />{{ t('c_setuphelp.ui_video') }}</a>
                        </div>
                        <details v-if="consoleLink(step)" class="bx-more" data-setup-qr>
                            <summary>{{ t('c_setuphelp.ui_scan', { name }) }}</summary>
                            <QrCode :value="consoleLink(step)" :label="t('c_setuphelp.ui_scan', { name })" />
                        </details>

                        <!-- The exact values the provider's console asks for. -->
                        <template v-if="showValues(step)">
                            <CopyValue v-if="provider?.redirect_uri" :label="t('c_boxspace.wz_return_address')" :value="provider.redirect_uri" :hint="w('redirect')" />
                            <CopyValue v-if="scopes.length" :label="t('c_boxspace.wz_scopes')" :value="scopes.join(' ')" :hint="t('c_boxspace.wz_scopes_b')" />
                        </template>
                        <p v-if="isNode && step.operator && !operator" class="frame-row-s">{{ w('operator_note') }}</p>

                        <!-- The values, saved on this page. The note under each box says where to find it. -->
                        <form v-if="step.kind === 'fields'" class="wz-form" @submit.prevent="save">
                            <template v-for="f in step.fields" :key="f">
                                <template v-if="f === 'secret'">
                                    <SecretInput v-model="secretValue" :label="provider.secret" :hint="where('secret')" :name="`key-${key}`" :placeholder="secretId ? w('secret_kept') : w('secret_paste')" />
                                    <p class="frame-row-s">{{ w('secret_note') }}</p>
                                    <details v-if="secrets.length">
                                        <summary>{{ w('secret_pick') }}</summary>
                                        <Field :label="w('secret_pick')">
                                            <template #control="{ id: fid }"><select :id="fid" v-model="secretId" class="select">
                                                    <option value="">{{ w('secret_none') }}</option>
                                                    <option v-for="s in secrets" :key="s.id" :value="s.id">{{ s.name }}</option>
                                                </select></template>
                                        </Field>
                                    </details>
                                </template>
                                <Field v-else :label="providerField(f)?.label || f" :hint="where(f)" :required="providerField(f)?.required">
                                    <template #control="{ id: fid, describedBy }"><input :id="fid" v-model="cfg[f]" :aria-describedby="describedBy" class="field-input" :required="providerField(f)?.required" maxlength="300" autocomplete="off" autocapitalize="off" spellcheck="false" data-1p-ignore data-lpignore="true"></template>
                                </Field>
                            </template>
                            <div class="wz-actions"><Btn type="submit" variant="primary" :disabled="busy">{{ w('save') }}</Btn></div>
                        </form>

                        <!-- The values, entered on the page of the node that owns them. -->
                        <template v-if="step.kind === 'open'">
                            <ul v-if="step.fields?.length" class="wz-copy-list"><li v-for="f in step.fields" :key="f">{{ where(f) }}</li></ul>
                            <div class="wz-actions"><a class="btn btn--secondary" :href="step.href" target="_blank" rel="noopener"><Icon name="external-link" size="sm" />{{ w('open_page') }}</a></div>
                            <p class="frame-row-s">{{ w('open_note') }}</p>
                        </template>

                        <!-- The one button that starts the sign-in at the provider. -->
                        <template v-if="step.kind === 'sign_in'">
                            <p v-if="!saved" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" />{{ w('save_first') }}</p>
                            <template v-else>
                                <p v-if="signedIn" class="wz-msg wz-msg--ok"><Icon name="check" size="sm" />{{ w('signed_in') }}</p>
                                <div class="wz-actions">
                                    <a class="btn" :class="signedIn ? 'btn--secondary' : 'btn--primary'" :href="`${base}/oauth/start`">{{ signedIn ? w('sign_in_again') : w('sign_in_to', { name }) }}</a>
                                </div>
                                <p class="frame-row-s">{{ t('c_boxspace.wz_signin_note', { name }) }}</p>
                            </template>
                        </template>

                        <template v-if="step.kind === 'check'">
                            <Field v-if="isNode && (id === 'mail_imap' || id === 'mail_smtp')" :label="w('mailbox')">
                                <template #control="{ id: fid }"><select :id="fid" v-model="mailbox" class="select">
                                        <option v-for="m in mailboxes" :key="m.id" :value="m.id">{{ m.name }}</option>
                                    </select></template>
                            </Field>
                            <p v-if="isNode && (id === 'mail_imap' || id === 'mail_smtp') && !mailboxes.length" class="frame-row-s">{{ w('mailbox_none') }}</p>
                            <p v-if="!isNode && !saved" class="frame-row-s">{{ w('save_first') }}</p>
                            <div class="wz-actions"><Btn variant="primary" :disabled="busy" @click="check">{{ result ? w('check_again') : w('check') }}</Btn></div>
                            <div v-if="result" role="status" class="wz-msg" :class="result.ok ? 'wz-msg--ok' : 'wz-msg--bad'">
                                <Icon :name="result.reason === 'no_test' ? 'info' : result.ok ? 'check' : 'alert-triangle'" size="sm" />
                                <div class="wz-msg-body">
                                    <p><strong v-if="result.reason !== 'no_test'">{{ result.ok ? w('result_ok') : w('result_failed') }}</strong> {{ w(`reason_${result.reason}`) }}</p>
                                    <p v-if="result.message" class="frame-row-s">{{ w('result_detail') }}: {{ result.message }}</p>
                                </div>
                            </div>
                        </template>

                        <template v-if="step.kind === 'pick'">
                            <p v-for="f in step.fields" :key="f" class="frame-row-s">{{ where(f) }}</p>
                            <p v-if="!connected">{{ w('connect_first') }}</p>
                            <template v-else-if="found">
                                <p>{{ w('found', { n: found.switchable }) }}</p>
                                <p v-if="!found.players.length">{{ w('no_players') }}</p>
                                <div class="wz-actions">
                                    <Btn v-for="p in found.players" :key="p.id" variant="secondary" :disabled="busy" :pressed="cfg.tv_entity === p.id" @click="pick(p.id)">{{ p.name }}</Btn>
                                </div>
                            </template>
                            <div v-if="connected" class="wz-actions"><Btn variant="secondary" :disabled="busy" @click="loadEntities">{{ w('check_again') }}</Btn></div>
                        </template>

                        <div v-if="step.kind === 'sync'" class="wz-actions"><Btn variant="primary" :disabled="busy || !signedIn" @click="copyNow">{{ w('copy_now') }}</Btn></div>

                        <p v-if="notice" role="status" class="wz-msg wz-msg--ok"><Icon name="check" size="sm" />{{ notice }}</p>
                        <div v-if="error" role="alert" class="wz-msg wz-msg--bad">
                            <Icon name="alert-triangle" size="sm" />
                            <div class="wz-msg-body"><p>{{ error }}</p><p class="frame-row-s">{{ t('c_boxspace.wz_error_do') }}</p></div>
                        </div>

                        <div class="wz-actions">
                            <Btn variant="secondary" :disabled="at === 0" @click="go(at - 1)">{{ w('back') }}</Btn>
                            <span class="wz-grow"></span>
                            <Btn v-if="at < steps.length - 1" variant="primary" :disabled="!canGoOn" @click="next">{{ ['fields', 'sign_in', 'check', 'pick'].includes(step.kind) && !done(step, at) ? w('skip') : w('next') }}</Btn>
                            <a v-else class="btn btn--primary" :href="doneHref" @click="leave">{{ guideHref ? t('c_boxspace.wz_back_guide') : t('c_boxspace.wz_done') }}</a>
                        </div>
                    </section>
                </div>
            </template>
        </div>
    </MePage>
</template>
