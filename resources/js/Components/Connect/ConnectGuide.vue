<script setup>
/**
 * Connect/ConnectGuide (lane guide-core, wave S): the one guided setup of an outside service, for a
 * person and for an organization. One thing on each step, in large type, on a phone first.
 *
 * The guide comes from the server (App\Services\Integrations\ConnectGuideDesk): the texts of
 * resources/guides/connect/<service>.json in the language of the reader, and what is saved now. No key
 * is in it. The order of the steps and the place to come back to are in lib/connectGuide.js.
 */
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import WizardSteps from '@/Components/Wizard/WizardSteps.vue';
import OwnerChoice from '@/Components/Wizard/OwnerChoice.vue';
import CopyValue from '@/Components/Wizard/CopyValue.vue';
import SecretInput from '@/Components/Wizard/SecretInput.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { csrfFetch } from '@/lib/csrf';
import { answered, choiceBody, choicesUrl, forgetPlace, guideSteps, guideUrls, keepDraft, keepPlace, keptDraft, keptPlace, missing, openChoices, resumeAt, saveBody, stepDone, stepWaits } from '@/lib/connectGuide.js';
import '../../../css/cga/box-space.css';

const props = defineProps({
    guide: { type: Object, required: true },
    /** Who can own it (ServicesController::ownerChoices). Only the ones that can are shown. */
    owners: { type: Array, default: () => [] },
    /** The guide that opened this page, when one did (?back=/flows/...). */
    back: { type: String, default: '' },
});
const { t, te } = useI18n({ useScope: 'global' });
const page = usePage();
const kept = keptPlace(props.guide);
const picks = reactive({ ...kept.picks }); // the choices a later list needs (the server of a channel), and an answer that is not saved yet
const pickNames = {}; // their names, for the name of the thing that is saved
/** The guide for the answer the person gave to its first question. */
const g = computed(() => answered(props.guide, picks));
const name = computed(() => g.value.name);
const isOrg = g.value.owner.type === 'organization';

const able = computed(() => props.owners.filter((o) => o.available));
const owner = ref('');
const steps = computed(() => guideSteps(g.value, able.value.length));
const ticks = ref(kept.ticks);
const asked = typeof window === 'undefined' ? '' : new URLSearchParams(window.location?.search || '').get('at') || '';
const signInFix = g.value.sign_in_fix || '';
const refused = ref(!!g.value.sign_in_failed); // the sign-in the person just came back from did not work
const at = ref(resumeAt(steps.value, g.value, { asked: refused.value ? 'sign_in' : asked, kept: kept.step, ticks: ticks.value }));
const step = computed(() => steps.value[Math.min(at.value, steps.value.length - 1)]);
const waits = computed(() => stepWaits(step.value, g.value));
const bar = computed(() => steps.value.map((s) => ({ label: s.kind === 'choose' ? s.choice.prompt : t(`c_connectguide.s_${s.kind}`, { name: name.value }), done: stepDone(s, g.value, ticks.value) })));
const title = computed(() => {
    if (step.value.kind === 'choose') return step.value.choice.prompt;
    if (step.value.kind === 'ask') return g.value.ask.prompt;
    if (step.value.kind === 'done' && waits.value) return t('c_connectguide.h_done_not', { name: name.value });
    return t(`c_connectguide.h_${step.value.kind}`, { name: name.value });
});

const busy = ref(false), error = ref(''), notice = ref('');
const flash = ref(page.props.flash?.status || '');
const heading = ref(null);

/* ---- Moving. The heading of the new step gets the focus, so a screen reader and the keyboard follow. */
async function go(i) {
    at.value = Math.min(Math.max(i, 0), steps.value.length - 1);
    error.value = ''; notice.value = ''; flash.value = '';
    remember();
    enter();
    await nextTick();
    heading.value?.closest?.('.cg')?.querySelector('[aria-current="step"]')?.scrollIntoView({ block: 'nearest', inline: 'nearest' }); // the row of numbers on a phone
    heading.value?.focus?.();
}
const goTo = (id) => go(steps.value.findIndex((s) => s.id === id || s.kind === id));
const remember = () => keepPlace(g.value, step.value.id, ticks.value, picks);
function tick(id = step.value.id) { if (!ticks.value.includes(id)) ticks.value = [...ticks.value, id]; }
function next() { tick(); go(at.value + 1); }

/* ---- The first question. Another answer than the saved one needs another app, so the values start empty. */
const answerTo = ref(picks[props.guide.ask?.field] || (props.guide.saved ? props.guide.ask?.value : '') || '');
function useAnswer() {
    const before = g.value;
    picks[props.guide.ask.field] = answerTo.value;
    if (g.value.ask.answer !== before.ask.answer) {
        // The steps at the provider are other steps. Back at the saved answer, the saved values stand there again.
        ticks.value = ticks.value.filter((id) => id === 'owner');
        for (const f of g.value.fields) values[f.key] = f.secret ? '' : (f.value ?? '');
    }
    next();
}

/* ---- Calls. */
async function call(path, method, data) {
    const r = await csrfFetch(path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined }, t);
    const j = r.status === 204 ? {} : await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}
async function run(action) {
    busy.value = true; error.value = ''; notice.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const reload = () => new Promise((ok) => router.reload({ only: ['guide', 'provider', 'secrets', 'account', 'owners'], onFinish: ok }));
/** A new account of an organization has an id now. The address of the page names it, so a reload finds it. */
const openAccount = (id) => new Promise((ok) => router.visit(`/connections/services/${g.value.service}/setup?owner=organization&id=${g.value.owner.id}&account=${id}`,
    { replace: true, preserveState: true, preserveScroll: true, onFinish: ok }));

/* ---- The values. */
const draft = keptDraft(g.value);
const values = reactive(Object.fromEntries(g.value.fields.map((f) => [f.key, f.secret ? '' : (draft[f.key] ?? f.value ?? '')])));
const accountName = ref(draft._name ?? g.value.account?.name ?? (isOrg ? name.value : ''));
const lacks = ref([]);
watch([values, accountName], () => keepDraft(g.value, { ...values, _name: accountName.value }));
const hint = (f) => f.where || (te(`c_personal.srp_${g.value.service}_f_${f.key}`) ? t(`c_personal.srp_${g.value.service}_f_${f.key}`) : t('c_connectguide.where_none', { name: name.value }));
const nameLacks = computed(() => lacks.value.includes('_name'));
const save = () => {
    lacks.value = [...(isOrg && !accountName.value.trim() ? ['_name'] : []), ...missing(g.value, values)];
    if (lacks.value.length) { nextTick(() => heading.value?.closest?.('.cg-step')?.querySelector('[aria-invalid="true"]')?.focus()); return; }
    run(async () => {
        const urls = guideUrls(g.value), before = g.value;
        const j = await call(urls.save, urls.method, saveBody(g.value, values, accountName.value));
        if ('secret' in values) values.secret = '';
        await nextTick(); // the box is empty and its draft is written; now the draft goes
        forgetPlace(before);
        await (isOrg && !before.account ? openAccount(j.id) : reload());
        if (before.ask) delete picks[before.ask.field]; // it is saved now
        tick('need'); tick('provider');
        await go(steps.value.findIndex((s) => s.id === 'values') + 1);
        notice.value = j.sign_in ? t('c_connectguide.saved_sign_in') : t('c_connectguide.saved');
    });
};

/* ---- What an organization allows. */
const uses = ref([...(g.value.uses?.on || [])]);
const saveUses = () => run(async () => { await call(guideUrls(g.value).save, 'PATCH', { uses: uses.value }); await reload(); next(); });

/* ---- One choice from a list the provider gives. */
const list = reactive({ state: '', items: [], message: '', said: '', fix: '', find: '', other: false });
const picked = ref(''), typed = ref('');
async function readList() {
    const c = step.value.choice;
    Object.assign(list, { state: 'loading', items: [], message: '', said: '', fix: '', find: '', other: false });
    picked.value = c.value || picks[c.field] || ''; typed.value = '';
    try {
        const j = await call(choicesUrl(g.value, c, picks), 'GET');
        if (step.value.choice !== c) return;
        Object.assign(list, { state: j.ok ? 'ready' : 'failed', items: j.items || [], message: j.message || '', said: j.said || '', fix: j.fix || '' });
        if (!picked.value && list.items.length === 1) picked.value = list.items[0].id;
    } catch (e) {
        if (step.value.choice !== c) return;
        Object.assign(list, { state: 'failed', message: e.message });
    }
    // A saved id that the list does not hold stands in the box, so the person sees what is set.
    if (picked.value && !list.items.some((i) => i.id === picked.value)) { typed.value = picked.value; picked.value = ''; }
    list.other = list.state === 'failed' || !list.items.length || typed.value !== '';
}
const shownItems = computed(() => { const w = list.find.trim().toLowerCase(); return w ? list.items.filter((i) => i.name.toLowerCase().includes(w)) : list.items; });
const answer = computed(() => typed.value.trim() || picked.value);
const useChoice = () => run(async () => {
    const c = step.value.choice;
    picks[c.field] = answer.value;
    pickNames[c.field] = list.items.find((i) => i.id === answer.value)?.name || '';
    // The channel "news" of the server "Choir" is kept as "Choir, news".
    const label = pickNames[c.field] && [...(c.needs || []).map((k) => pickNames[k]), pickNames[c.field]].filter(Boolean).join(', ');
    if (c.saves) { await call(guideUrls(g.value).save, isOrg ? 'PATCH' : 'PUT', choiceBody(g.value, c.field, answer.value, label)); await reload(); }
    next();
});

/* ---- The test. */
const result = ref(null);
const test = () => run(async () => {
    result.value = null;
    result.value = await call(guideUrls(g.value).test, 'POST', {});
    if (result.value.ok) { tick('test'); remember(); }
    if (!isOrg) await reload();
});
const notChosen = computed(() => openChoices(g.value));

function enter() {
    result.value = null;
    if (step.value.kind === 'choose' && !waits.value) readList();
}
const ownerHere = computed(() => able.value.find((o) => `${o.type}:${o.id || ''}` === owner.value && !o.href));
const signInFailed = computed(() => flash.value !== '' && (refused.value || !g.value.signed_in));
onMounted(enter);
</script>

<template>
    <div class="cg">
        <p v-if="isOrg" class="cg-owner"><Icon name="building" size="sm" />{{ t('c_connectguide.for_owner', { name: g.owner.label }) }}</p>
        <div v-if="flash" class="wz-msg" :class="signInFailed ? 'wz-msg--bad' : 'wz-msg--ok'" role="status">
            <Icon :name="signInFailed ? 'alert-triangle' : 'check'" size="sm" />
            <div class="wz-msg-body"><p>{{ flash }}</p><p v-if="signInFailed && g.saved"><strong>{{ t('c_connectguide.fix') }}</strong> {{ signInFix || t('c_connectguide.sign_in_failed_do') }}</p></div>
        </div>
        <div class="wz-layout">
            <WizardSteps :steps="bar" :at="at" :label="t('c_connectguide.steps_label', { name })" @go="go" />

            <section class="wz-card is-now cg-step" :aria-labelledby="'cg-h'">
                <span class="wz-count">{{ t('c_connectguide.count', { n: at + 1, total: steps.length }) }}</span>
                <h2 id="cg-h" ref="heading" tabindex="-1">{{ title }}</h2>

                <!-- A step that needs an earlier one says which, and goes there. -->
                <template v-if="waits">
                    <p>{{ step.kind === 'done' ? t('c_connectguide.done_not_b') : t(`c_connectguide.wait_${waits}`) }}</p>
                    <div class="wz-actions"><Btn variant="primary" @click="goTo(waits === 'save' ? 'values' : 'sign_in')">{{ t('c_connectguide.go_step') }}</Btn></div>
                </template>

                <template v-else-if="step.kind === 'owner'">
                    <OwnerChoice v-model="owner" :owners="able" :label="title" />
                    <div class="wz-actions"><Btn variant="primary" :disabled="!ownerHere" @click="next">{{ t('c_connectguide.next') }}</Btn></div>
                </template>

                <!-- One question first: its answer decides every step after it. -->
                <form v-else-if="step.kind === 'ask'" class="wz-form" @submit.prevent="useAnswer">
                    <fieldset class="cg-choices" aria-labelledby="cg-h">
                        <label v-for="o in g.ask.options" :key="o.value" class="cg-choice"><input v-model="answerTo" type="radio" name="cg-ask" :value="o.value"><span class="cg-option"><strong>{{ o.label }}</strong><span v-if="o.text">{{ o.text }}</span></span></label>
                    </fieldset>
                    <p v-if="props.guide.saved && answerTo && answerTo !== props.guide.ask.value" class="cg-note"><Icon name="info" size="sm" /><span>{{ t('c_connectguide.ask_moved', { name }) }}</span></p>
                    <div class="wz-actions"><Btn type="submit" variant="primary" :disabled="!answerTo">{{ t('c_connectguide.next') }}</Btn></div>
                </form>

                <template v-else-if="step.kind === 'need'">
                    <ul v-if="g.need.length" class="cg-list"><li v-for="(n, i) in g.need" :key="i">{{ n }}</li></ul>
                    <p v-else>{{ t('c_connectguide.need_none', { name }) }}</p>
                    <p v-if="g.note" class="cg-note"><Icon name="info" size="sm" /><span>{{ g.note }}</span></p>
                    <div class="wz-actions"><Btn variant="primary" @click="next">{{ t('c_connectguide.next') }}</Btn></div>
                </template>

                <template v-else-if="step.kind === 'provider'">
                    <p>{{ t('c_connectguide.provider_b') }}</p>
                    <ol class="wz-steps-plain cg-provider">
                        <li v-for="(s, i) in g.provider_steps" :key="i">
                            <p>{{ s.text }}</p>
                            <a v-if="s.link" class="btn btn--secondary" :href="s.link" target="_blank" rel="noopener noreferrer">{{ s.link_label }}<Icon name="external-link" size="sm" /><span class="visually-hidden">{{ t('c_connectguide.new_tab') }}</span></a>
                            <CopyValue v-if="s.copy" :label="t('c_connectguide.copy_label')" :value="s.copy" />
                            <p v-else-if="s.copies" class="frame-row-s">{{ t('c_connectguide.no_address') }}</p>
                        </li>
                    </ol>
                    <div class="wz-actions"><Btn variant="primary" @click="next">{{ t('c_connectguide.next_provider') }}</Btn></div>
                </template>

                <!-- One field on each line: its name, its box, and where to find it. -->
                <form v-else-if="step.kind === 'values'" class="wz-form" novalidate @submit.prevent="save">
                    <p>{{ t('c_connectguide.values_b', { name }) }}</p>
                    <Field v-if="isOrg" :label="t('c_connectguide.account_name')" :hint="t('c_connectguide.account_name_where')" :error="nameLacks ? t('c_connectguide.missing') : null" required>
                        <template #control="{ id, invalid, describedBy }"><input :id="id" v-model="accountName" class="field-input" type="text" maxlength="60" autocomplete="off" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></template>
                    </Field>
                    <div v-for="f in g.fields" :key="f.key" class="cg-field">
                        <SecretInput v-if="f.secret" v-model="values.secret" :label="f.label" :required="f.required && !f.kept" :placeholder="f.kept ? t('c_connectguide.key_kept') : ''"
                                     :hint="t('c_connectguide.key_hidden')" :error="lacks.includes(f.key) ? t('c_connectguide.missing') : null" />
                        <Field v-else :label="f.label" :hint="f.required ? null : t('c_connectguide.optional')" :error="lacks.includes(f.key) ? t('c_connectguide.missing') : null" :required="f.required">
                            <template #control="{ id, invalid, describedBy }"><input :id="id" v-model="values[f.key]" class="field-input" type="text" maxlength="300" autocomplete="off" autocapitalize="off" spellcheck="false" :placeholder="f.placeholder || undefined" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></template>
                        </Field>
                        <div class="cg-where">
                            <p><strong>{{ t('c_connectguide.where_find') }}</strong> {{ hint(f) }}</p>
                            <a v-if="f.link" class="btn btn--ghost" :href="f.link" target="_blank" rel="noopener noreferrer">{{ t('c_connectguide.where_open', { label: f.label }) }}<Icon name="external-link" size="sm" /><span class="visually-hidden">{{ t('c_connectguide.new_tab') }}</span></a>
                        </div>
                    </div>
                    <div class="wz-actions"><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_connectguide.save') }}</Btn></div>
                </form>

                <form v-else-if="step.kind === 'uses'" class="wz-form" @submit.prevent="saveUses">
                    <fieldset class="cg-choices" aria-labelledby="cg-h">
                        <CheckboxField v-for="u in g.uses.offered" :key="u.key" :model-value="uses.includes(u.key)" @update:model-value="(on) => (uses = on ? [...uses, u.key] : uses.filter((x) => x !== u.key))">{{ u.label }}</CheckboxField>
                    </fieldset>
                    <div class="wz-actions"><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_connectguide.save') }}</Btn></div>
                </form>

                <template v-else-if="step.kind === 'sign_in'">
                    <p v-if="g.signed_in" class="cg-note"><Icon name="check" size="sm" /><span>{{ t('c_connectguide.signed_in') }}</span></p>
                    <p>{{ t('c_connectguide.sign_in_b', { name }) }}</p>
                    <p class="cg-note"><Icon name="info" size="sm" /><span>{{ t('c_connectguide.sign_in_error', { name }) }}</span></p>
                    <div class="wz-actions">
                        <a class="btn" :class="g.signed_in ? 'btn--secondary' : 'btn--primary'" :href="guideUrls(g).signIn">{{ t('c_connectguide.sign_in_do', { name }) }}</a>
                        <Btn v-if="g.signed_in" variant="primary" @click="next">{{ t('c_connectguide.next') }}</Btn>
                        <Btn variant="ghost" @click="goTo('values')">{{ t('c_connectguide.go_values') }}</Btn>
                    </div>
                </template>

                <!-- The person picks a name. An id is typed only when the list does not help. -->
                <form v-else-if="step.kind === 'choose'" class="wz-form" @submit.prevent="useChoice">
                    <p v-if="list.state === 'loading'" role="status">{{ t('c_connectguide.loading', { name }) }}</p>
                    <div v-else-if="list.state === 'failed'" class="wz-msg wz-msg--bad" role="alert">
                        <Icon name="alert-triangle" size="sm" />
                        <div class="wz-msg-body">
                            <p>{{ t('c_connectguide.list_failed') }} {{ list.message }}</p>
                            <p v-if="list.said">{{ t('c_connectguide.said', { name, said: list.said }) }}</p>
                            <p v-if="list.fix"><strong>{{ t('c_connectguide.fix') }}</strong> {{ list.fix }}</p>
                        </div>
                    </div>
                    <p v-else-if="!list.items.length" role="status">{{ t('c_connectguide.list_empty', { name }) }} {{ t(g.sign_in ? 'c_connectguide.list_empty_sign_in' : 'c_connectguide.list_empty_type') }}</p>
                    <template v-else>
                        <Field v-if="list.items.length > 10" :label="t('c_connectguide.find')"><template #control="{ id }"><input :id="id" v-model="list.find" class="field-input" type="search" autocomplete="off"></template></Field>
                        <fieldset class="cg-choices" aria-labelledby="cg-h">
                            <label v-for="i in shownItems" :key="i.id" class="cg-choice"><input v-model="picked" type="radio" name="cg-choice" :value="i.id" @change="typed = ''"><span>{{ i.name }}</span></label>
                        </fieldset>
                    </template>
                    <details v-if="list.state !== 'loading'" class="cg-other" :open="list.other">
                        <summary>{{ t('c_connectguide.other') }}</summary>
                        <div class="wz-form">
                            <p><strong>{{ t('c_connectguide.where_find') }}</strong> {{ step.choice.fallback_where }}</p>
                            <a v-if="step.choice.fallback_link" class="btn btn--ghost" :href="step.choice.fallback_link" target="_blank" rel="noopener noreferrer">{{ t('c_connectguide.fallback_open') }}<Icon name="external-link" size="sm" /><span class="visually-hidden">{{ t('c_connectguide.new_tab') }}</span></a>
                            <Field :label="t('c_connectguide.other_label')"><template #control="{ id }"><input :id="id" v-model="typed" class="field-input" type="text" maxlength="300" autocomplete="off" spellcheck="false" :placeholder="step.choice.value || undefined"></template></Field>
                        </div>
                    </details>
                    <div class="wz-actions">
                        <Btn type="submit" variant="primary" :disabled="busy || !answer">{{ t('c_connectguide.use_choice') }}</Btn>
                        <Btn v-if="list.state !== 'loading'" variant="secondary" :disabled="busy" @click="readList">{{ t('c_connectguide.read_again') }}</Btn>
                        <Btn v-if="g.sign_in && list.state !== 'loading' && !list.items.length" variant="secondary" :disabled="busy" @click="goTo('sign_in')">{{ t('c_connectguide.go_sign_in') }}</Btn>
                        <Btn variant="ghost" :disabled="busy" @click="next">{{ t('c_connectguide.choose_later') }}</Btn>
                    </div>
                </form>

                <template v-else-if="step.kind === 'test'">
                    <p>{{ t('c_connectguide.test_b', { name }) }}</p>
                    <div v-for="c in notChosen" :key="c.at" class="wz-msg wz-msg--bad">
                        <Icon name="alert-triangle" size="sm" />
                        <div class="wz-msg-body"><p>{{ t('c_connectguide.open_choice', { what: c.prompt }) }}</p><Btn variant="secondary" size="sm" @click="goTo(`choose-${c.at}`)">{{ t('c_connectguide.go_choose') }}</Btn></div>
                    </div>
                    <div role="status" aria-live="polite">
                        <p v-if="busy">{{ t('c_connectguide.testing') }}</p>
                        <div v-else-if="result" class="wz-msg" :class="result.ok ? 'wz-msg--ok' : 'wz-msg--bad'">
                            <Icon :name="result.ok ? 'check' : 'alert-triangle'" size="sm" />
                            <div v-if="result.ok" class="wz-msg-body"><p>{{ result.reason === 'no_test' ? result.message : g.test_ok || t('c_connectguide.test_ok', { name }) }}</p></div>
                            <div v-else class="wz-msg-body">
                                <p>{{ t('c_connectguide.test_failed') }} {{ result.message }}</p>
                                <p v-if="result.said">{{ t('c_connectguide.said', { name, said: result.said }) }}</p>
                                <p v-if="result.fix"><strong>{{ t('c_connectguide.fix') }}</strong> {{ result.fix }}</p>
                            </div>
                        </div>
                    </div>
                    <div class="wz-actions">
                        <Btn :variant="result?.ok ? 'secondary' : 'primary'" :disabled="busy" @click="test">{{ t('c_connectguide.test_do') }}</Btn>
                        <Btn v-if="result && !result.ok && g.sign_in" variant="secondary" :disabled="busy" @click="goTo('sign_in')">{{ t('c_connectguide.go_sign_in') }}</Btn>
                        <Btn v-if="result && !result.ok" variant="secondary" :disabled="busy" @click="goTo('values')">{{ t('c_connectguide.go_values') }}</Btn>
                        <Btn :variant="result?.ok ? 'primary' : 'ghost'" :disabled="busy" @click="go(at + 1)">{{ t('c_connectguide.next') }}</Btn>
                    </div>
                </template>

                <template v-else>
                    <div v-for="c in notChosen" :key="c.at" class="wz-msg wz-msg--bad">
                        <Icon name="alert-triangle" size="sm" />
                        <div class="wz-msg-body"><p>{{ t('c_connectguide.open_choice', { what: c.prompt }) }}</p><Btn variant="secondary" size="sm" @click="goTo(`choose-${c.at}`)">{{ t('c_connectguide.go_choose') }}</Btn></div>
                    </div>
                    <template v-if="g.done.length">
                        <p>{{ t('c_connectguide.done_b') }}</p>
                        <ul class="cg-list"><li v-for="(d, i) in g.done" :key="i">{{ d }}</li></ul>
                    </template>
                    <p v-else>{{ g.does }}</p>
                    <div class="wz-actions">
                        <a v-if="back" class="btn btn--primary" :href="back">{{ t('c_connectguide.back_guide') }}</a>
                        <a v-for="l in g.done_links" :key="l.href" class="btn btn--secondary" :href="l.href">{{ l.text }}</a>
                        <a v-if="isOrg" class="btn btn--secondary" :href="`/organizations/${g.owner.id}?section=accounts`">{{ t('c_connectguide.to_accounts') }}</a>
                        <a v-else class="btn btn--secondary" href="/keys">{{ t('c_connectguide.to_keys') }}</a>
                    </div>
                </template>

                <p v-if="notice" role="status" class="cg-note"><Icon name="check" size="sm" /><span>{{ notice }}</span></p>
                <p v-if="error" role="alert" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><span>{{ error }}</span></p>
                <div v-if="at > 0" class="wz-actions"><Btn variant="ghost" :disabled="busy" @click="go(at - 1)">{{ t('c_connectguide.back') }}</Btn></div>
            </section>
        </div>
    </div>
</template>

<style scoped>
/* One thing on each step, in large type. Everything wraps, so the page fits 320 px. */
.cg { display: flex; flex-direction: column; gap: var(--space-4); min-inline-size: 0; }
.cg-owner, .cg-note { display: flex; gap: var(--space-2); align-items: flex-start; margin: 0; min-inline-size: 0; }
.cg-owner { font-weight: 700; }
.cg-step { font-size: var(--text-lg); gap: var(--space-4); min-inline-size: 0; }
.cg-step h2 { font-size: var(--text-2xl); overflow-wrap: anywhere; }
.cg-list { margin: 0; padding: 0; list-style: none; display: grid; gap: var(--space-2); }
.cg-provider > li > .btn { justify-self: start; max-inline-size: 100%; white-space: normal; }
.cg-field { display: grid; gap: var(--space-2); padding-block-end: var(--space-4); border-block-end: 1px solid var(--gov-border); min-inline-size: 0; }
.cg-where { display: grid; gap: var(--space-1); justify-items: start; font-size: var(--text-base); }
.cg-where .btn, .cg-other .btn { max-inline-size: 100%; white-space: normal; text-align: start; }
.cg-choices { border: 0; margin: 0; padding: 0; min-inline-size: 0; display: grid; gap: var(--space-2); }
.cg-choice { display: flex; gap: var(--space-3); align-items: center; min-block-size: var(--frame-target, 2.75rem); padding: var(--space-2) var(--space-3); border: 1px solid var(--gov-border-strong); border-radius: var(--radius-lg); cursor: pointer; overflow-wrap: anywhere; }
.cg-choice:has(input:checked) { border-color: var(--gov-gold); box-shadow: inset 0 0 0 1px var(--gov-gold); }
.cg-option { display: grid; gap: var(--space-1); min-inline-size: 0; }
.cg-other > summary { cursor: pointer; min-block-size: var(--frame-target, 2.75rem); display: flex; align-items: center; }
:deep(.btn), :deep(.field-input) { min-block-size: var(--frame-target, 2.75rem); }
:deep(.field-input) { inline-size: 100%; font-size: var(--text-lg); }
:deep(.field-label) { display: block; }
</style>
