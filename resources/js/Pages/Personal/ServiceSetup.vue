<script setup>
/* Lane setup-recipes (W-0561): the guided setup of one service. The steps come from setupRecipes.json.
   family "service": a service of the connected services page; the values are saved here.
   family "node": a service of the node itself; the values are entered on the page that owns them. */
import { computed, onMounted, reactive, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import Stepper from '@/Components/Ui/Stepper.vue';
import { csrfFetch } from '@/lib/csrf';
import { RECIPES, NODE_RECIPES, COMMON_KINDS } from '@/lib/setupRecipes';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';

const props = defineProps({
    family: { type: String, default: 'service' },
    recipe: { type: String, default: '' },
    provider: { type: Object, default: null },
    secrets: { type: Array, default: () => [] },
    operator: { type: Boolean, default: false },
    mailboxes: { type: Array, default: () => [] },
});
const { t } = useI18n();
const isNode = props.family === 'node';
const id = isNode ? props.recipe : props.provider.id;
const key = isNode ? props.recipe : (props.provider.key || props.provider.id);
const steps = ((isNode ? NODE_RECIPES : RECIPES)[id] || {}).steps || [];
const name = isNode ? t(`c_personal.srp_${id}_name`) : props.provider.name;
const w = (k, args) => t(`c_personal.srp_${k}`, args || {});

const cfg = reactive(isNode ? {} : Object.fromEntries(props.provider.fields.map(f => [f.key, props.provider.saved?.config?.[f.key] || ''])));
const secretId = ref(props.provider?.saved?.secret_id || '');
const secretValue = ref('');
const mailbox = ref(props.mailboxes[0]?.id || '');
const ticked = ref(JSON.parse(localStorage.getItem(`srp_${key}`) || '[]'));
const busy = ref(false), error = ref(''), notice = ref(''), found = ref(null), result = ref(null);

const saved = computed(() => !!props.provider?.saved);
const signedIn = computed(() => !!props.provider?.saved?.account_connected);
const connected = computed(() => props.provider?.saved?.last_status === 'ok');
const providerField = k => props.provider?.fields.find(f => f.key === k);
const stepId = (s, i) => s.key || `${s.kind}-${i}`;

function done(s, i) {
    if (s.kind === 'fields') return saved.value;
    if (s.kind === 'sign_in') return signedIn.value;
    if (s.kind === 'check') return isNode ? result.value?.ok === true : connected.value;
    if (s.kind === 'pick') return !!props.provider?.saved?.config?.tv_entity;
    return ticked.value.includes(stepId(s, i));
}
const firstOpen = () => Math.max(0, steps.findIndex((s, i) => !done(s, i)));
const at = ref(firstOpen());
const step = computed(() => steps[at.value]);
const title = s => COMMON_KINDS.includes(s.kind) ? w(`step_${s.kind}_t`) : w(`${id}_${s.key}_t`);
function body(s) {
    if (s.kind === 'need') return w(`${id}_need`);
    if (s.kind === 'finish') return w(`${id}_done`);
    if (COMMON_KINDS.includes(s.kind)) return w(`step_${s.kind}_b`, { name });
    return w(`${id}_${s.key}_b`);
}
const where = f => w(`${id}_f_${f}`);
const link = s => s.link || (s.docs ? props.provider?.docs : null);
const bar = computed(() => steps.map((s, i) => ({ label: title(s), state: i === at.value ? 'active' : done(s, i) ? 'done' : 'pending' })));

async function call(path, method, data) {
    const r = await csrfFetch(path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
    if (!r.ok) throw new Error((await r.json().catch(() => ({}))).message || t('c_personal.failed'));
    return r.status === 204 ? null : r.json();
}
async function run(action) {
    busy.value = true; error.value = ''; notice.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const reload = () => new Promise(ok => router.reload({ only: ['provider', 'secrets', 'mailboxes'], onFinish: ok }));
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
const copyText = text => run(async () => { await navigator.clipboard.writeText(text); notice.value = w('copied'); });
const loadEntities = () => run(async () => { found.value = await call(`/connections/services/home_assistant/entities`, 'GET'); });
const pick = entity => run(async () => { cfg.tv_entity = entity; await call(base, 'PUT', { config: { ...cfg }, secret_id: secretId.value || null }); await reload(); next(); });

function next() {
    const s = step.value, i = at.value;
    if (!['fields', 'sign_in', 'check', 'pick'].includes(s.kind) && !ticked.value.includes(stepId(s, i))) {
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
onMounted(() => go(at.value));
</script>

<template>
    <PageScaffold :title="w('title', { name })">
        <p v-if="!steps.length" role="alert">{{ w('unknown') }}</p>
        <template v-else>
            <Stepper :steps="bar" />
            <!-- Setup flow wave V2 (W-0778): a saved connection belongs to the person who saved it. -->
            <p v-if="saved" class="muted">{{ t('c_setupconnect.owner_you') }}</p>
            <section class="app-setting-card" aria-live="polite">
                <h2>{{ at + 1 }}. {{ title(step) }}</h2>
                <p>{{ body(step) }}</p>
                <p v-if="link(step)"><a :href="link(step)" target="_blank" rel="noopener noreferrer">{{ w('guide') }}</a></p>
                <template v-if="step.show === 'redirect' && provider?.redirect_uri">
                    <p>{{ w('redirect') }}</p>
                    <div class="settings-copy"><code>{{ provider.redirect_uri }}</code><Btn variant="secondary" @click="copyText(provider.redirect_uri)">{{ w('copy') }}</Btn></div>
                </template>
                <p v-if="isNode && step.operator && !operator" class="muted">{{ w('operator_note') }}</p>

                <!-- The values, saved on this page. The note under each box says where to find it. -->
                <form v-if="step.kind === 'fields'" @submit.prevent="save">
                    <template v-for="f in step.fields" :key="f">
                        <template v-if="f === 'secret'">
                            <Field :label="provider.secret" :hint="where('secret')">
                                <template #control="{ id: fid, describedBy }"><input :id="fid" v-model="secretValue" :aria-describedby="describedBy" type="text" class="field-input settings-secret" maxlength="8000" autocomplete="off" autocapitalize="off" spellcheck="false" data-1p-ignore data-lpignore="true" :name="`key-${key}`" :placeholder="secretId ? w('secret_kept') : w('secret_paste')"></template>
                            </Field>
                            <p class="muted">{{ w('secret_note') }}</p>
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
                        <Field v-else :label="providerField(f)?.label || f" :hint="where(f)">
                            <template #control="{ id: fid, describedBy }"><input :id="fid" v-model="cfg[f]" :aria-describedby="describedBy" class="field-input" :required="providerField(f)?.required" maxlength="300" autocomplete="off" autocapitalize="off" spellcheck="false" data-1p-ignore data-lpignore="true"></template>
                        </Field>
                    </template>
                    <Btn type="submit" variant="primary" :disabled="busy">{{ w('save') }}</Btn>
                </form>

                <!-- The values, entered on the page of the node that owns them. -->
                <template v-if="step.kind === 'open'">
                    <ul v-if="step.fields?.length"><li v-for="f in step.fields" :key="f">{{ where(f) }}</li></ul>
                    <p><a class="btn btn--secondary" :href="step.href" target="_blank" rel="noopener">{{ w('open_page') }}</a></p>
                    <p class="muted">{{ w('open_note') }}</p>
                </template>

                <template v-if="step.kind === 'sign_in'">
                    <p v-if="!saved" class="muted">{{ w('save_first') }}</p>
                    <template v-else>
                        <p v-if="signedIn">{{ w('signed_in') }}</p>
                        <a class="btn" :class="signedIn ? 'btn--secondary' : 'btn--primary'" :href="`${base}/oauth/start`">{{ signedIn ? w('sign_in_again') : w('sign_in_to', { name }) }}</a>
                    </template>
                </template>

                <template v-if="step.kind === 'check'">
                    <Field v-if="isNode && (id === 'mail_imap' || id === 'mail_smtp')" :label="w('mailbox')">
                        <template #control="{ id: fid }"><select :id="fid" v-model="mailbox" class="select">
                                <option v-for="m in mailboxes" :key="m.id" :value="m.id">{{ m.name }}</option>
                            </select></template>
                    </Field>
                    <p v-if="isNode && (id === 'mail_imap' || id === 'mail_smtp') && !mailboxes.length" class="muted">{{ w('mailbox_none') }}</p>
                    <p v-if="!isNode && !saved" class="muted">{{ w('save_first') }}</p>
                    <Btn variant="primary" :disabled="busy" @click="check">{{ result ? w('check_again') : w('check') }}</Btn>
                    <div v-if="result" role="status" class="settings-notice" :class="{ 'settings-notice--error': !result.ok }">
                        <p><strong>{{ result.ok ? w('result_ok') : w('result_failed') }}</strong> {{ w(`reason_${result.reason}`) }}</p>
                        <p v-if="result.message" class="muted">{{ w('result_detail') }}: {{ result.message }}</p>
                    </div>
                </template>

                <template v-if="step.kind === 'pick'">
                    <p v-for="f in step.fields" :key="f" class="muted">{{ where(f) }}</p>
                    <p v-if="!connected">{{ w('connect_first') }}</p>
                    <template v-else-if="found">
                        <p>{{ w('found', { n: found.switchable }) }}</p>
                        <p v-if="!found.players.length">{{ w('no_players') }}</p>
                        <Btn v-for="p in found.players" :key="p.id" variant="secondary" :disabled="busy" :pressed="cfg.tv_entity === p.id" @click="pick(p.id)">{{ p.name }}</Btn>
                    </template>
                    <Btn v-if="connected" variant="secondary" :disabled="busy" @click="loadEntities">{{ w('check_again') }}</Btn>
                </template>

                <p v-if="step.kind === 'sync'"><Btn variant="primary" :disabled="busy || !signedIn" @click="copyNow">{{ w('copy_now') }}</Btn></p>

                <div class="app-setting-actions">
                    <Btn variant="secondary" :disabled="at === 0" @click="go(at - 1)">{{ w('back') }}</Btn>
                    <Btn v-if="at < steps.length - 1" variant="primary" @click="next">{{ ['fields', 'sign_in', 'check', 'pick'].includes(step.kind) && !done(step, at) ? w('skip') : w('next') }}</Btn>
                    <a v-else class="btn btn--primary" href="/connections/services">{{ w('finish') }}</a>
                </div>
                <p v-if="notice" role="status">{{ notice }}</p>
                <p v-if="error" role="alert" class="field-error">{{ error }}</p>
            </section>
        </template>
    </PageScaffold>
</template>
