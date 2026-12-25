<script setup>
/**
 * Phone numbers, a part of the page People outside the mesh (lane twilio-calls, W-0622).
 * A person's Twilio numbers: the stored credential each one uses, the devices it rings, the rules
 * for an incoming call, the addresses to paste into Twilio, and the recent incoming calls with
 * their voicemail. Each number has a phone assistant (PhoneAssistant, W-0622); a call it answered shows
 * its summary, the message and, for the owner, the words. A credential is chosen by its name. Its secret is never here. A cost is never
 * shown here: Twilio shows it in the account. It tells the page when a number changed.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';

import Icon from '@/Components/Ui/Icon.vue';
import PhoneAssistant from '@/Components/Outside/PhoneAssistant.vue';
import FlowStart from '@/Components/Flows/FlowStart.vue';
import { listText } from '@/lib/listText.js';

const props = defineProps({ phone: { type: Object, default: () => ({}) } });
const emit = defineEmits(['changed']);
const actions = props.phone.actions || [];
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const state = ref({ numbers: props.phone.numbers || [], calls: props.phone.calls || [], credentials: props.phone.credentials || [] });
const busy = ref(false), error = ref(''), notice = ref('');
const blank = () => ({ id: null, label: '', secret_id: '', from_number: '', account_sid: '', ring: [''], greeting: '' });
const form = ref(blank());
const rulesFor = ref(null); // the number whose rules are open
const rules = ref([]);
const dayNames = [0, 1, 2, 3, 4, 5, 6];

async function send(path, method, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/outside/phone${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        if (j.numbers) state.value.numbers = j.numbers;
        if (j.calls) state.value.calls = j.calls;
        if (j.credentials) state.value.credentials = j.credentials;
        if (done) notice.value = done;
        if (method !== 'GET') emit('changed');
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}
const save = () => send('/numbers', 'POST', { ...form.value, ring: form.value.ring.filter(x => x.trim() !== '') }, t('c_personal.twl_saved')).then(j => { if (j) form.value = blank(); });
const edit = n => { form.value = { id: n.id, label: n.label, secret_id: n.secret_id || '', from_number: n.number, account_sid: '', ring: n.ring.length ? [...n.ring] : [''], greeting: n.greeting || '' }; };
const remove = n => send(`/numbers/${n.id}`, 'DELETE', null, t('c_personal.twl_removed'));
// W-0622: what Twilio said about a number, by its id. "connect" writes the addresses of this box at Twilio.
const provider = ref({});
const ask = (n, act) => send(`/numbers/${n.id}/${act}`, 'POST', null).then(j => { if (j?.provider) provider.value = { ...provider.value, [n.id]: j.provider }; });
const PARTS = ['sms', 'voice', 'status'];
const addRing = () => { if (form.value.ring.length < 5) form.value.ring.push(''); };
const blankRule = () => ({ action: 'devices', target: '', days: [], starts: '', ends: '', ring_seconds: 20, voicemail_after: true, enabled: true });
const openRules = n => { assistantFor.value = null; rulesFor.value = n; rules.value = (n.rules || []).map(r => ({ ...r, target: r.target || '', starts: r.starts || '', ends: r.ends || '', days: [...r.days] })); };
const addRule = () => { if (rules.value.length < 10) rules.value.push(blankRule()); };
const dropRule = i => rules.value.splice(i, 1);
const moveRule = (i, by) => { const j = i + by; if (j < 0 || j >= rules.value.length) return; const r = rules.value.splice(i, 1)[0]; rules.value.splice(j, 0, r); };
const toggleDay = (r, d) => { r.days = r.days.includes(d) ? r.days.filter(x => x !== d) : [...r.days, d].sort(); };
const saveRules = () => send(`/numbers/${rulesFor.value.id}/routes`, 'POST', { rules: rules.value }, t('c_personal.twl_rules_saved')).then(j => {
    if (j) rulesFor.value = (j.numbers || []).find(n => n.id === rulesFor.value.id) || null;
});
// W-0622: the phone assistant of one number, and the words of one call it answered.
const assistantFor = ref(null);
const openAssistant = n => { assistantFor.value = n; rulesFor.value = null; };
const fresh = j => { if (j && assistantFor.value) assistantFor.value = (j.numbers || []).find(n => n.id === assistantFor.value.id) || null; };
const saveAssistant = data => send(`/numbers/${assistantFor.value.id}/assistant`, 'POST', data, t('c_personal.pha_saved')).then(fresh);
// Puts the rule "the phone assistant answers" before the other rules of the number. The rule for the owner's own
// call stays first: it names one caller. With ten rules already, the box says so and drops none.
const addAssistantRule = () => {
    const n = assistantFor.value;
    const first = { action: 'attendant', target: '', days: [], starts: '', ends: '', ring_seconds: 20, voicemail_after: true, enabled: true };
    const others = (n.rules || []).filter(r => r.action !== 'attendant');
    return send(`/numbers/${n.id}/routes`, 'POST', { rules: [...others.filter(r => r.action === 'assistant'), first, ...others.filter(r => r.action !== 'assistant')] }, t('c_personal.pha_rule_added')).then(fresh);
};
const words = ref({}); // call id => the lines of the call
const readWords = async k => {
    if (words.value[k.id]) { const rest = { ...words.value }; delete rest[k.id]; words.value = rest; return; }
    const j = await send(`/calls/${k.id}/words`, 'GET', null);
    if (j?.lines) words.value = { ...words.value, [k.id]: j.lines };
};
const when = iso => { const d = new Date(iso); return iso && !Number.isNaN(d.getTime()) ? localeFmt.dateTime(d) : ''; };
const numberOf = id => state.value.numbers.find(n => n.id === id)?.number || '';
</script>

<template>
    <div id="twl-phone">
        <p class="muted">{{ t('c_personal.twl_intro') }}</p>
        <p v-if="state.numbers.length" class="muted">{{ t('c_personal.twl_say') }}</p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <FlowStart v-if="state.numbers.length" surface="outside.phone" flow="phone-assistant" variant="secondary" :label="t('c_flow_keys.pha_launch')" />

        <section class="twl-part" aria-labelledby="twl-numbers">
            <h3 id="twl-numbers">{{ t('c_personal.twl_numbers') }}</h3>
            <p v-if="!state.numbers.length" class="muted">{{ t('c_personal.twl_none') }}</p>
            <ul class="settings-list">
                <li v-for="n in state.numbers" :key="n.id">
                    <div class="cluster" style="justify-content: space-between">
                        <span>
                            <strong>{{ n.label }}</strong> {{ n.number }}
                            <span class="settings-pill">{{ n.ready ? t('c_personal.twl_ready') : t('c_personal.twl_not_ready') }}</span>
                            <span v-if="!n.enabled" class="settings-pill">{{ t('c_personal.twl_off') }}</span>
                        </span>
                        <span class="cluster">
                            <Btn variant="secondary" :disabled="busy" @click="openAssistant(n)">{{ t('c_personal.pha_open') }}</Btn>
                            <Btn variant="secondary" :disabled="busy" @click="openRules(n)">{{ t('c_personal.twl_rules') }}</Btn>
                            <Btn variant="secondary" :disabled="busy" @click="edit(n)">{{ t('c_personal.twl_change') }}</Btn>
                            <Btn variant="ghost" :disabled="busy" @click="remove(n)">{{ t('c_personal.twl_remove') }}</Btn>
                        </span>
                    </div>
                    <p v-if="n.assistant?.enabled" class="muted">{{ n.assistant.route ? t('c_personal.pha_state_on') : t('c_personal.pha_state_no_rule') }}</p>
                    <p v-if="n.credential" class="muted">{{ t('c_personal.twl_uses', { name: n.credential, account: n.account }) }}</p>
                    <p class="muted">{{ n.ring.length ? t('c_personal.twl_rings', { list: listText(n.ring) }) : t('c_personal.twl_rings_none') }}</p>
                    <div class="cluster">
                        <Btn variant="secondary" :disabled="busy || !n.ready" @click="ask(n, 'check')">{{ t('c_personal.twl_check') }}</Btn>
                        <Btn variant="primary" :disabled="busy || !n.ready || !n.reachable" @click="ask(n, 'connect')">{{ t('c_personal.twl_connect') }}</Btn>
                    </div>
                    <p v-if="!n.reachable" class="muted">{{ t('c_personal.twl_not_reachable') }} <a href="/flows/reach-box">{{ t('c_personal.twl_reach') }}</a></p>
                    <p v-else class="muted">{{ t('c_personal.twl_connect_note') }}</p>
                    <div v-if="provider[n.id]" role="status">
                        <p>{{ provider[n.id].message }}</p>
                        <ul v-if="provider[n.id].set" class="settings-list">
                            <li v-for="p in PARTS" :key="p"><Icon :name="provider[n.id].set[p] ? 'check' : 'alert-triangle'" size="sm" /> {{ t(`c_personal.twl_part_${p}`) }}: {{ provider[n.id].set[p] ? t('c_personal.twl_part_set') : t('c_personal.twl_part_unset') }}</li>
                        </ul>
                    </div>
                    <details v-if="n.hooks">
                        <summary>{{ t('c_personal.twl_by_hand') }}</summary>
                        <p class="muted">{{ t('c_personal.twl_hooks_note') }}</p>
                        <Field :label="t('c_personal.twl_hook_sms')">
                            <template #control="{ id }"><input :id="id" class="field-input" type="text" readonly :value="n.hooks.sms" @focus="$event.target.select()"></template>
                        </Field>
                        <Field :label="t('c_personal.twl_hook_voice')">
                            <template #control="{ id }"><input :id="id" class="field-input" type="text" readonly :value="n.hooks.voice" @focus="$event.target.select()"></template>
                        </Field>
                        <Field :label="t('c_personal.twl_hook_status')">
                            <template #control="{ id }"><input :id="id" class="field-input" type="text" readonly :value="n.hooks.status" @focus="$event.target.select()"></template>
                        </Field>
                    </details>
                </li>
            </ul>
        </section>

        <PhoneAssistant v-if="assistantFor" :number="assistantFor" :busy="busy" @save="saveAssistant" @rule="addAssistantRule" @close="assistantFor = null" />

        <section v-if="rulesFor" class="twl-part" aria-labelledby="twl-rules">
            <h3 id="twl-rules">{{ t('c_personal.twl_rules_for', { number: rulesFor.number }) }}</h3>
            <p class="muted">{{ t('c_personal.twl_rules_note') }}</p>
            <p v-if="!rules.length" class="muted">{{ t('c_personal.twl_rules_none') }}</p>
            <ol class="settings-list">
                <li v-for="(r, i) in rules" :key="i">
                    <Field :label="t('c_personal.twl_f_action')">
                        <template #control="{ id }"><select :id="id" class="select" v-model="r.action"><option v-for="a in actions || []" :key="a" :value="a">{{ t(`c_personal.twl_action_${a}`) }}</option></select></template>
                    </Field>
                    <Field v-if="r.action === 'forward'" :label="t('c_personal.twl_f_forward')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="r.target" type="tel" required maxlength="30" placeholder="+15555550100" autocomplete="off"></template>
                    </Field>
                    <Field v-if="r.action === 'assistant'" :label="t('c_personal.twl_f_assistant')" :hint="t('c_personal.twl_assistant_note')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="r.target" type="tel" required maxlength="30" placeholder="+15555550100" autocomplete="off"></template>
                    </Field>
                    <Field v-if="r.action === 'pbx'" :label="t('c_personal.twl_f_pbx')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="r.target" type="text" required maxlength="200" autocomplete="off" autocapitalize="none" spellcheck="false"></template>
                    </Field>
                    <fieldset class="cluster">
                        <legend>{{ t('c_personal.twl_f_days') }}</legend>
                        <CheckboxField v-for="d in dayNames" :key="d" :model-value="r.days.includes(d)" @update:model-value="toggleDay(r, d)">{{ t(`c_personal.twl_day_${d}`) }}</CheckboxField>
                    </fieldset>
                    <p class="muted">{{ t('c_personal.twl_days_note') }}</p>
                    <div class="cluster">
                        <Field :label="t('c_personal.twl_f_starts')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="r.starts" type="time"></template>
                        </Field>
                        <Field :label="t('c_personal.twl_f_ends')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="r.ends" type="time"></template>
                        </Field>
                    </div>
                    <p class="muted">{{ t('c_personal.twl_hours_note') }}</p>
                    <p v-if="r.action === 'attendant'" class="muted">{{ t('c_personal.pha_rule_note') }}</p>
                    <p v-if="r.action === 'room'" class="muted">{{ t(phone.room_ready ? 'c_personal.twl_room_note' : 'c_personal.twl_room_not_ready') }}</p>
                    <Field v-if="!['voicemail', 'assistant', 'attendant', 'room'].includes(r.action)" :label="t('c_personal.twl_f_ring_seconds')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model.number="r.ring_seconds" type="number" min="5" max="60"></template>
                    </Field>
                    <CheckboxField v-if="!['voicemail', 'assistant', 'attendant', 'room'].includes(r.action)" v-model="r.voicemail_after">{{ t('c_personal.twl_f_voicemail_after') }}</CheckboxField>
                    <CheckboxField v-model="r.enabled">{{ t('c_personal.twl_f_enabled') }}</CheckboxField>
                    <div class="cluster">
                        <Btn variant="ghost" :disabled="i === 0" @click="moveRule(i, -1)">{{ t('c_personal.twl_up') }}</Btn>
                        <Btn variant="ghost" :disabled="i === rules.length - 1" @click="moveRule(i, 1)">{{ t('c_personal.twl_down') }}</Btn>
                        <Btn variant="ghost" @click="dropRule(i)">{{ t('c_personal.twl_remove') }}</Btn>
                    </div>
                </li>
            </ol>
            <div class="cluster">
                <Btn variant="secondary" :disabled="rules.length >= 10" @click="addRule">{{ t('c_personal.twl_add_rule') }}</Btn>
                <Btn variant="primary" :disabled="busy" @click="saveRules">{{ t('c_personal.twl_save_rules') }}</Btn>
                <Btn variant="ghost" @click="rulesFor = null">{{ t('c_personal.twl_cancel') }}</Btn>
            </div>
        </section>

        <section class="twl-part" aria-labelledby="twl-form">
            <h3 id="twl-form">{{ form.id ? t('c_personal.twl_change_number') : t('c_personal.twl_add_number') }}</h3>
            <p class="muted">{{ t('c_personal.twl_form_note') }} <a href="/connections">{{ t('c_personal.twl_goto_credentials') }}</a></p>
            <form @submit.prevent="save">
                <Field :label="t('c_personal.twl_f_number')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.from_number" type="tel" required maxlength="30" placeholder="+15555550100" autocomplete="off"></template>
                </Field>
                <Field :label="t('c_personal.twl_f_credential')">
                    <template #control="{ id }"><select :id="id" class="select" v-model="form.secret_id" required><option value="" disabled>{{ t('c_personal.twl_choose') }}</option><option v-for="c in state.credentials" :key="c.id" :value="c.id">{{ c.name }} · {{ c.owner }}</option></select></template>
                </Field>
                <Field :label="t('c_personal.twl_f_account')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.account_sid" type="text" maxlength="40" autocomplete="off" autocapitalize="none" spellcheck="false"></template>
                </Field>
                <p class="muted">{{ t('c_personal.twl_account_note') }}</p>
                <Field :label="t('c_personal.twl_f_label')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.label" type="text" maxlength="80" autocomplete="off"></template>
                </Field>
                <fieldset>
                    <legend>{{ t('c_personal.twl_f_ring') }}</legend>
                    <p class="muted">{{ t('c_personal.twl_ring_note') }}</p>
                    <Field v-for="(x, i) in form.ring" :key="i" :label="t('c_personal.twl_f_device', { n: i + 1 })">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.ring[i]" type="text" maxlength="200" autocomplete="off" autocapitalize="none" spellcheck="false"></template>
                    </Field>
                    <Btn variant="ghost" :disabled="form.ring.length >= 5" @click="addRing">{{ t('c_personal.twl_add_device') }}</Btn>
                </fieldset>
                <Field :label="t('c_personal.twl_f_greeting')">
                    <template #control="{ id }"><textarea :id="id" class="field-input" v-model="form.greeting" rows="2" maxlength="300"></textarea></template>
                </Field>
                <div class="cluster">
                    <Btn type="submit" variant="primary" :disabled="busy">{{ form.id ? t('c_personal.twl_save') : t('c_personal.twl_add') }}</Btn>
                    <Btn v-if="form.id" variant="ghost" @click="form = blank()">{{ t('c_personal.twl_cancel') }}</Btn>
                </div>
            </form>
        </section>

        <section class="twl-part" aria-labelledby="twl-calls">
            <h3 id="twl-calls">{{ t('c_personal.twl_calls') }}</h3>
            <p class="muted">{{ t('c_personal.twl_cost_note') }}</p>
            <p v-if="!state.calls.length" class="muted">{{ t('c_personal.twl_calls_none') }}</p>
            <ul class="settings-list">
                <li v-for="k in state.calls" :key="k.id">
                    <span><strong>{{ k.name || k.remote || t('c_personal.twl_hidden') }}</strong> <span class="muted">{{ t('c_personal.twl_to', { number: numberOf(k.number_id) }) }} · {{ when(k.at) }}</span></span>
                    <span class="settings-pill">{{ t(`c_personal.twl_call_${k.status}`) }}</span>
                    <span v-if="k.route" class="muted"> {{ t(`c_personal.twl_action_${k.route}`) }}</span>
                    <div v-if="k.assistant" class="twl-kept">
                        <p><span class="settings-pill">{{ t(`c_personal.pha_outcome_${k.assistant.outcome || 'open'}`) }}</span> <span v-if="k.assistant.cost" class="muted">{{ t('c_personal.pha_cost', { cost: k.assistant.cost }) }}</span></p>
                        <p v-if="k.assistant.summary">{{ k.assistant.summary }}</p>
                        <Btn v-if="k.assistant.has_words" variant="ghost" :disabled="busy" :aria-expanded="words[k.id] ? 'true' : 'false'" @click="readWords(k)">{{ words[k.id] ? t('c_personal.pha_words_hide') : t('c_personal.pha_words_read') }}</Btn>
                        <ol v-if="words[k.id]" class="settings-list">
                            <li v-for="(line, i) in words[k.id]" :key="i"><strong>{{ line.who === 'caller' ? t('c_personal.pha_who_caller') : t('c_personal.pha_who_assistant') }}</strong> {{ line.text }}</li>
                        </ol>
                    </div>
                    <p v-if="k.voicemail"><audio controls preload="none" :src="`/outside/phone/voicemail/${k.id}`" :aria-label="t('c_personal.twl_voicemail_play')"></audio></p>
                    <p v-if="k.thread_id"><a :href="`/messages?outside=${k.thread_id}`">{{ t('c_personal.twl_open_thread') }}</a></p>
                </li>
            </ul>
        </section>
    </div>
</template>

<style scoped>
.twl-part { margin-block-start: 1rem; }
.twl-kept { margin-block: 0.5rem; }
</style>
