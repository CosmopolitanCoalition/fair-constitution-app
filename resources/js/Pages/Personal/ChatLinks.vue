<script setup>
/**
 * W-1118 - Outside chats: a person links an own WhatsApp, Signal or Telegram account or an own Discord
 * bot to this box, sees how each link stands, links it again and takes it away.
 *
 * The page asks the box one time how the links stand. While a sign-in is open it asks every two seconds
 * if the phone did its part. The risk of each service is shown and confirmed before the first link.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import FlowStart from '@/Components/Flows/FlowStart.vue';
import ChatLinkStep from '@/Components/Outside/ChatLinkStep.vue';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Icon from '@/Components/Ui/Icon.vue';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';
import { csrfFetch } from '@/lib/csrf';
import { useAnswerInView } from '@/composables/useAnswerInView.js';

const props = defineProps({ owner: Boolean, pick: { type: String, default: null }, back: { type: String, default: null } });
const { t } = useI18n({ useScope: 'global' });

const services = ref(null); // null until the first answer
const failed = ref(false), busy = ref(false), error = ref(''), notice = ref(''), linked = ref(false);
const answers = useAnswerInView([error, notice]);
const steps = reactive({}); // the open sign-in of a service, by its id
const form = ref(null); // the link a person prepares: { service, way, agreed, account }
const starting = ref('');
const unlinking = ref(''); // the account a person was asked about
const chatsToo = ref(false); // the chats go with the account
const forgetting = ref(''); // the service whose old chats a person was asked about
const servers = ref(null), serversAnswer = ref(true);
let timer = null, gone = false;

const LOOK = { on: ['ok', 'check'], wait: ['info', 'clock'], needs: ['warn', 'alert-triangle'], ended: ['warn', 'alert-triangle'] };
const headOf = s => (s.accounts.length ? s.accounts.reduce((worst, a) => (['ended', 'needs', 'wait', 'on'].indexOf(a.state) < ['ended', 'needs', 'wait', 'on'].indexOf(worst) ? a.state : worst), 'on') : 'none');
const accountName = (s, a) => a.name || t(s.id === 'discord' ? 'c_personal.clk_bot' : 'c_personal.clk_account', { name: s.name });
const discordOn = computed(() => !!services.value?.find(s => s.id === 'discord' && s.runs && s.accounts.some(a => a.state === 'on')));

async function api(path, method = 'GET', data = null, quiet = false) {
    if (!quiet) error.value = '';
    try {
        const r = await csrfFetch(`/connections/chats${path}`, { method, headers: { Accept: 'application/json', ...(data ? { 'Content-Type': 'application/json' } : {}) }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        return j;
    } catch (e) { if (!quiet) error.value = e.message; return null; }
}
function take(list) {
    services.value = list;
    for (const s of list) { if (s.open) steps[s.id] = s.open; else delete steps[s.id]; }
    if (discordOn.value && servers.value === null) lookServers();
    plan();
}
async function load() {
    failed.value = false;
    const j = await api('/data', 'GET', null, true);
    if (j) take(j.services); else failed.value = true;
}

/* ---- Linking ---- */
function prepare(s, account = null) {
    notice.value = ''; error.value = '';
    form.value = { service: s.id, way: s.ways[0], agreed: s.accounts.length > 0, account };
    nextTick(() => document.getElementById(`clk-form-${s.id}`)?.focus());
}
async function start(s) {
    const f = form.value;
    busy.value = true; starting.value = s.id;
    const j = await api(`/${s.id}/link`, 'POST', { way: f.way, agreed: f.agreed, account: f.account });
    busy.value = false; starting.value = '';
    if (j) onStep(s, j);
}
function onStep(s, j) {
    const step = j.step;
    if (step.state === 'refused') {
        error.value = step.message;
        // A wrong form of an answer keeps the question. Every other refusal ended the sign-in in the bridge.
        if (step.closed) delete steps[s.id];
    } else if (step.state === 'none') {
        delete steps[s.id];
    } else if (step.state === 'done') {
        delete steps[s.id];
        form.value = null; linked.value = true;
        notice.value = t('c_personal.clk_done', { name: s.name });
        if (s.id === 'discord') servers.value = null;
        if (j.services) take(j.services);
        return;
    } else {
        form.value = null;
        // The same step again changes nothing, so nobody loses the text of a field.
        if (JSON.stringify(steps[s.id]) !== JSON.stringify(step)) steps[s.id] = step;
    }
    plan();
}
async function answer(s, value) {
    busy.value = true;
    const j = await api(`/${s.id}/answer`, 'POST', { value });
    busy.value = false;
    if (j) onStep(s, j);
}
async function cancel(s) {
    delete steps[s.id];
    const j = await api(`/${s.id}/link`, 'DELETE');
    if (j) take(j.services);
}

/* While a code waits for the phone, the page asks every two seconds. One question at a time. */
const waiting = () => (services.value || []).filter(s => steps[s.id] && steps[s.id].state !== 'ask');
function plan() {
    clearTimeout(timer);
    if (!gone && waiting().length) timer = setTimeout(ask, 2000);
}
let asking = false;
async function ask() {
    if (asking || gone) return;
    asking = true;
    for (const s of waiting()) {
        if (busy.value) break;
        const j = await api(`/${s.id}/wait`, 'POST', null, true);
        if (j && steps[s.id] && !gone) onStep(s, j);
    }
    asking = false;
    plan();
}
const seen = () => { if (!document.hidden && waiting().length) ask(); };

/* ---- Taking a link away ---- */
async function unlink(s, a) {
    busy.value = true;
    const j = await api(`/accounts/${a.id}`, 'DELETE', chatsToo.value ? { chats: true } : null);
    busy.value = false;
    if (j) { unlinking.value = ''; notice.value = t(chatsToo.value ? 'c_personal.clk_unlinked_all' : 'c_personal.clk_unlinked', { name: s.name }); take(j.services); }
}
/* The chats that stayed here after the last account of a service was unlinked. */
async function forget(s) {
    busy.value = true;
    const j = await api(`/${s.id}/stored`, 'DELETE');
    busy.value = false;
    if (!j) return;
    forgetting.value = ''; notice.value = t('c_personal.clk_forgotten', { name: s.name });
    take(j.services.map(x => (x.id === s.id ? { ...x, left: 0 } : x))); // the box deletes them one after another
}

/* ---- The servers of a Discord bot ---- */
async function lookServers() {
    const j = await api('/servers', 'GET', null, true);
    servers.value = j?.servers || [];
    serversAnswer.value = !!j?.answers;
}
async function bring(server) {
    busy.value = true;
    const j = await api(`/servers/${server.id}`, 'POST');
    busy.value = false;
    if (j) { servers.value = j.servers; notice.value = t('c_personal.clk_server_done'); }
}

onMounted(async () => {
    document.addEventListener('visibilitychange', seen);
    await load();
    const s = services.value?.find(x => x.id === props.pick);
    if (s) {
        if (s.runs && !s.accounts.length && !steps[s.id]) prepare(s);
        nextTick(() => document.getElementById(`clk-${s.id}`)?.scrollIntoView({ block: 'start', behavior: 'instant' }));
    }
});
onBeforeUnmount(() => { gone = true; clearTimeout(timer); document.removeEventListener('visibilitychange', seen); });
</script>

<template>
    <MePage page="settings-outside-chats" :title="t('c_personal.clk_title')">
        <template #intro>{{ t('c_personal.clk_intro') }}</template>
        <template #actions>
            <a class="btn btn--ghost btn--sm" href="/messages"><Icon name="message-square" size="sm" />{{ t('c_personal.clk_messages') }}</a>
        </template>

        <div ref="answers" class="page-answers">
            <p v-if="notice" role="status" class="frame-chip frame-chip--ok clk-note"><Icon name="check" size="sm" />{{ notice }}</p>
            <p v-if="error" role="alert" class="frame-chip frame-chip--warn clk-note"><Icon name="alert-triangle" size="sm" />{{ error }}</p>
        </div>
        <p v-if="back"><a class="btn" :class="linked ? 'btn--primary' : 'btn--ghost'" :href="back">{{ t('c_personal.clk_back_guide') }}</a></p>

        <p class="frame-chip clk-note" role="note"><Icon name="lock" size="sm" />{{ t('c_personal.clk_private') }}</p>
        <FlowStart v-if="!back" surface="connections.chats" flow="link-outside-chat" variant="secondary" :label="t('c_personal.clk_guide')" />

        <p v-if="!services && !failed" role="status" class="muted">{{ t('c_personal.clk_loading') }}</p>
        <p v-if="failed" role="alert">{{ t('c_personal.clk_load_failed') }} <Btn variant="secondary" size="sm" @click="load">{{ t('c_personal.clk_try_again') }}</Btn></p>

        <div v-if="services" class="frame-grid">
            <section v-for="s in services" :id="`clk-${s.id}`" :key="s.id" class="frame-card clk-card" :aria-labelledby="`clk-${s.id}-h`">
                <div class="frame-card-head">
                    <span class="frame-mk sp-me" aria-hidden="true"><Icon name="message-circle" size="sm" /></span>
                    <h2 :id="`clk-${s.id}-h`">{{ s.name }}</h2>
                    <span v-if="headOf(s) === 'none'" class="frame-chip frame-chip--muted"><Icon name="minus" size="sm" />{{ t('c_personal.clk_none') }}</span>
                    <span v-else class="frame-chip" :class="`frame-chip--${LOOK[headOf(s)][0]}`"><Icon :name="LOOK[headOf(s)][1]" size="sm" />{{ t(`c_personal.clk_state_${headOf(s)}`) }}</span>
                </div>

                <p v-if="!s.runs">{{ t('c_personal.clk_off', { name: s.name }) }}
                    <a v-if="owner" href="/node/bundles">{{ t('c_personal.clk_off_owner') }}</a><template v-else>{{ t('c_personal.clk_off_ask') }}</template>
                </p>
                <p v-else-if="!s.answers" class="frame-chip frame-chip--warn clk-note"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.clk_silent', { name: s.name }) }}</p>

                <ul v-if="s.accounts.length" class="frame-list">
                    <li v-for="a in s.accounts" :key="a.id" class="frame-row clk-account">
                        <span class="frame-row-main">
                            <span class="frame-row-t"><bdi>{{ accountName(s, a) }}</bdi></span>
                            <span v-if="a.state !== 'on'" class="frame-row-s">{{ t(`c_personal.clk_${a.state}_text`) }}</span>
                        </span>
                        <span v-if="unlinking !== a.id" class="frame-row-end">
                            <Btn v-if="s.runs && ['needs', 'ended'].includes(a.state) && !steps[s.id]" variant="primary" size="sm" :disabled="busy" @click="prepare(s, a.id)">{{ t('c_personal.clk_relink') }}</Btn>
                            <Btn variant="ghost" size="sm" :disabled="busy" :aria-label="t('c_personal.clk_unlink_label', { name: accountName(s, a) })" @click="unlinking = a.id; chatsToo = false">{{ t(a.state === 'ended' ? 'c_personal.clk_remove' : 'c_personal.clk_unlink') }}</Btn>
                        </span>
                        <span v-else class="clk-ask" role="group" :aria-label="t('c_personal.clk_unlink_label', { name: s.name })">
                            <span role="alert">{{ t('c_personal.clk_unlink_ask', { name: s.name }) }}</span>
                            <CheckboxField v-model="chatsToo">{{ t('c_personal.clk_unlink_chats') }}</CheckboxField>
                            <span v-if="chatsToo" class="muted">{{ t('c_personal.clk_unlink_chats_note', { name: s.name }) }}</span>
                            <span class="me-seg">
                                <Btn variant="danger" size="sm" :disabled="busy" @click="unlink(s, a)">{{ t('c_personal.clk_unlink_yes') }}</Btn>
                                <Btn variant="ghost" size="sm" @click="unlinking = ''">{{ t('c_personal.clk_unlink_no') }}</Btn>
                            </span>
                        </span>
                    </li>
                </ul>

                <div v-if="s.left" class="clk-ask" role="group" :aria-label="t('c_personal.clk_left', { name: s.name, n: s.left }, s.left)">
                    <p>{{ t('c_personal.clk_left', { name: s.name, n: s.left }, s.left) }}</p>
                    <div v-if="forgetting !== s.id"><Btn variant="ghost" size="sm" :disabled="busy" @click="forgetting = s.id">{{ t('c_personal.clk_left_delete') }}</Btn></div>
                    <template v-else>
                        <span role="alert">{{ t('c_personal.clk_unlink_chats_note', { name: s.name }) }}</span>
                        <span class="me-seg">
                            <Btn variant="danger" size="sm" :disabled="busy" @click="forget(s)">{{ t('c_personal.clk_left_yes') }}</Btn>
                            <Btn variant="ghost" size="sm" @click="forgetting = ''">{{ t('c_personal.clk_left_no') }}</Btn>
                        </span>
                    </template>
                </div>

                <template v-if="s.runs">
                    <ChatLinkStep v-if="steps[s.id]" :service="s" :step="steps[s.id]" :busy="busy" @answer="v => answer(s, v)" @cancel="cancel(s)" />
                    <form v-else-if="form?.service === s.id" :id="`clk-form-${s.id}`" tabindex="-1" class="me-form clk-form" :aria-label="t('c_personal.clk_risk', { name: s.name })" @submit.prevent="start(s)">
                        <h3>{{ t('c_personal.clk_risk', { name: s.name }) }}</h3>
                        <p>{{ s.risk }}</p>
                        <CheckboxField v-model="form.agreed" required>{{ t('c_personal.clk_risk_ok') }}</CheckboxField>
                        <div v-if="s.ways.length > 1" class="clk-ways">
                            <h4>{{ t('c_personal.clk_way') }}</h4>
                            <RadioGroup v-model="form.way" :name="`clk-way-${s.id}`" :label="t('c_personal.clk_way')" :options="s.ways.map(w => ({ value: w, label: t(`c_personal.clk_way_${w}`) }))" />
                            <p class="muted" role="status">{{ t(`c_personal.clk_way_${form.way}_note`) }}</p>
                        </div>
                        <p v-if="starting === s.id" role="status" class="muted">{{ t('c_personal.clk_starting') }}</p>
                        <div class="me-seg">
                            <Btn type="submit" variant="primary" :disabled="busy || !form.agreed">{{ t('c_personal.clk_start') }}</Btn>
                            <Btn variant="ghost" :disabled="busy" @click="form = null">{{ t('c_personal.clk_cancel') }}</Btn>
                        </div>
                    </form>
                    <!-- One Discord bot for each person: the bridge holds one. -->
                    <div v-else-if="s.id !== 'discord' || !s.accounts.length"><Btn :variant="s.accounts.length ? 'ghost' : 'secondary'" :size="s.accounts.length ? 'sm' : undefined" :disabled="busy" @click="prepare(s)">{{ t(s.accounts.length ? 'c_personal.clk_link_more' : 'c_personal.clk_link', { name: s.name }) }}</Btn></div>
                </template>

                <div v-if="s.id === 'discord' && discordOn" class="clk-servers">
                    <h3>{{ t('c_personal.clk_servers') }}</h3>
                    <p class="muted">{{ t('c_personal.clk_servers_note') }}</p>
                    <ul v-if="servers?.length" class="frame-list">
                        <li v-for="g in servers" :key="g.id" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t">{{ g.name }}</span></span>
                            <span class="frame-row-end">
                                <span v-if="g.on" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.clk_server_on') }}</span>
                                <Btn v-else variant="secondary" size="sm" :disabled="busy" :aria-label="t('c_personal.clk_server_bring_label', { name: g.name })" @click="bring(g)">{{ t('c_personal.clk_server_bring') }}</Btn>
                            </span>
                        </li>
                    </ul>
                    <p v-else-if="servers && serversAnswer">{{ t('c_personal.clk_servers_none') }}</p>
                    <p v-else-if="servers">{{ t('c_personal.clk_silent', { name: s.name }) }}</p>
                    <div><Btn variant="ghost" size="sm" @click="lookServers"><Icon name="refresh-cw" size="sm" />{{ t('c_personal.clk_servers_look') }}</Btn></div>
                </div>
            </section>
        </div>
        <p class="muted">{{ t('c_personal.clk_sms') }} <a href="/outside">{{ t('c_personal.clk_sms_link') }}</a></p>
    </MePage>
</template>

<style scoped>
.clk-note { justify-self: start; white-space: normal; }
.clk-card { display: grid; gap: var(--space-3); align-content: start; min-inline-size: 0; scroll-margin-block-start: calc(var(--frame-head-h, 4rem) + var(--space-2)); }
.clk-card > .frame-card-head { margin: 0; flex-wrap: wrap; }
.clk-card p, .clk-card h3 { margin: 0; }
.clk-card h3 { font-size: var(--text-base); }
.clk-account { flex-wrap: wrap; }
.clk-account .frame-row-main { flex: 1 1 12rem; }
.clk-ask { display: grid; gap: var(--space-2); inline-size: 100%; }
.clk-form, .clk-servers { display: grid; gap: var(--space-3); min-inline-size: 0; }
.clk-ways > * { margin: 0; }
.clk-ways { display: grid; gap: var(--space-2); min-inline-size: 0; }
</style>
