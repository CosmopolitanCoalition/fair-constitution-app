<script setup>
/**
 * household-rules lane (W-0719): who decides each household setting.
 * A household has no preset rule. For each setting it chooses one person or two people. With two
 * people, one adult asks and a second adult confirms. Children and guests never count as one of
 * the two. The simple path sets every setting at once. The detailed path sets one setting.
 * When an act asked the household to choose first, the page passes the question in "choice":
 * the answer is sent with the same act again.
 * Every action answers with the whole page state. The component passes it up with "changed".
 */
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import HhStatus from '@/Components/Household/HhStatus.vue';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import { parseTs } from '@/lib/workspaceApi';
import { listText } from '@/lib/listText.js';

const props = defineProps({ household: { type: Object, required: true }, choice: { type: Object, default: null } });
const emit = defineEmits(['changed', 'chosen']);
const { t } = useI18n();
const busy = ref(false), error = ref(''), notice = ref('');
const rules = computed(() => props.household.rules || { on: false });
const adult = computed(() => !!rules.value.i_am_adult);
const twoAllowed = computed(() => (rules.value.adults || 0) >= 2);
const days = ref(null);
const GO_AHEAD = ['credentials', 'site', 'spending'];
const localeFmt = useLocaleFormat();
const when = v => (v ? localeFmt.dateTime(parseTs(v), { dateStyle: 'medium', timeStyle: 'short' }) : '');
const settingName = key => t(`c_personal.hrl_setting_${key}`);
const ruleName = rule => t(`c_personal.hrl_rule_${rule || 'unset'}`);

async function call(path, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(path, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) { if (j.state) emit('changed', j.state); throw new Error(j.message || t('c_personal.failed')); }
        emit('changed', j);
        if (done) notice.value = done;
        return true;
    } catch (e) { error.value = e.message; return false; } finally { busy.value = false; }
}
const base = `/household/${props.household.id}`;
const setAll = rule => call(`${base}/rules`, { rules: Object.fromEntries(rules.value.settings.map(s => [s.key, rule])) }, t('c_personal.hrl_saved'));
const setOne = (key, rule) => call(`${base}/rules`, { rules: { [key]: rule } }, t('c_personal.hrl_saved'));
const saveDays = () => call(`${base}/rules/days`, { days: Number(days.value || rules.value.request_days) }, t('c_personal.hrl_saved'));
const askGoAhead = key => call(`${base}/rules/ask`, { setting: key }, t('c_personal.hrl_asked'));
const confirm = q => call(`${base}/kit/proposals/${q.id}/agree`, null, t('c_personal.hrl_confirmed'));
const refuse = q => call(`${base}/kit/proposals/${q.id}/refuse`, null, t('c_personal.hrl_refused'));
async function answer(rule) {
    const retry = props.choice && props.choice.retry;
    emit('chosen');
    if (retry) await retry(rule);
}
const detail = q => {
    const d = q.details || {};
    const parts = [d.person, d.name, d.email, d.kind, d.event, d.days, d.setting ? settingName(d.setting) : ''];
    if (d.rules) parts.push(listText(Object.entries(d.rules).map(([k, v]) => `${settingName(k)}: ${ruleName(v)}`)));
    return parts.filter(Boolean).join(' · ');
};
</script>

<template>
    <div v-if="rules.on" class="stack">
        <h4>{{ t('c_personal.hrl_title') }}</h4>
        <p class="muted">{{ t('c_personal.hrl_note') }}</p>
        <HhStatus :notice="notice" :error="error" />

        <!-- An act asked the household to choose first. The answer goes with the same act again. -->
        <div v-if="choice && adult" class="settings-tile--open stack" role="group" :aria-label="t('c_personal.hrl_choose_title')">
            <p><strong>{{ t('c_personal.hrl_choose_title') }}</strong></p>
            <p>{{ t('c_personal.hrl_choose_body', { setting: settingName(choice.setting) }) }}</p>
            <div class="cluster">
                <button type="button" class="btn btn--primary" :disabled="busy" @click="answer('one')">{{ t('c_personal.hrl_rule_one') }}</button>
                <button type="button" class="btn btn--secondary" :disabled="busy || !twoAllowed" @click="answer('two')">{{ t('c_personal.hrl_rule_two') }}</button>
            </div>
            <p v-if="!twoAllowed" class="muted">{{ t('c_personal.hrl_one_adult') }}</p>
        </div>

        <p v-if="rules.unset.length" class="muted">{{ t('c_personal.hrl_unset_note', { n: rules.unset.length }) }}</p>
        <p class="muted">{{ t('c_personal.hrl_one_does') }} {{ t('c_personal.hrl_two_does') }}</p>
        <p class="muted">{{ t('c_personal.hrl_children_note') }}</p>

        <template v-if="adult">
            <p><strong>{{ t('c_personal.hrl_simple_title') }}</strong></p>
            <div class="cluster">
                <button type="button" class="btn btn--secondary" :disabled="busy" @click="setAll('one')">{{ t('c_personal.hrl_simple_one') }}</button>
                <button type="button" class="btn btn--secondary" :disabled="busy || !twoAllowed" @click="setAll('two')">{{ t('c_personal.hrl_simple_two') }}</button>
            </div>
            <p v-if="!twoAllowed" class="muted">{{ t('c_personal.hrl_one_adult') }}</p>
        </template>

        <details>
            <summary>{{ t('c_personal.hrl_detail_title') }}</summary>
            <ul class="settings-list">
                <li v-for="s in rules.settings" :key="s.key" class="cluster hh-split">
                    <span><strong>{{ settingName(s.key) }}</strong> <span class="muted">· {{ ruleName(s.rule) }}<template v-if="s.kept"> · {{ t('c_personal.hrl_kept') }}</template></span></span>
                    <select v-if="adult" class="select" :value="s.rule === 'one' || s.rule === 'two' ? s.rule : ''" :disabled="busy" :aria-label="t('c_personal.hrl_rule_for', { setting: settingName(s.key) })" @change="setOne(s.key, $event.target.value)">
                        <option value="" disabled>{{ t('c_personal.hrl_pick') }}</option>
                        <option value="one">{{ t('c_personal.hrl_rule_one') }}</option>
                        <option value="two" :disabled="!twoAllowed">{{ t('c_personal.hrl_rule_two') }}</option>
                    </select>
                </li>
            </ul>
            <p v-if="rules.keeper" class="muted">{{ t(`c_personal.hrl_keeper_${rules.keeper}`) }}</p>
            <form v-if="adult" class="cluster" @submit.prevent="saveDays">
                <label class="stack">{{ t('c_personal.hrl_days_label') }}
                    <input type="number" min="1" max="30" class="field-input" :value="days ?? rules.request_days" @input="days = $event.target.value">
                </label>
                <button type="submit" class="btn btn--secondary" :disabled="busy">{{ t('c_personal.hrl_days_save') }}</button>
            </form>
        </details>

        <template v-if="rules.requests.length">
            <p><strong>{{ t('c_personal.hrl_requests_title') }}</strong></p>
            <ul class="settings-list">
                <li v-for="q in rules.requests" :key="q.id">
                    <p><strong>{{ t('c_personal.hrl_request_on', { setting: settingName(q.setting) }) }}</strong><span v-if="detail(q)" class="muted"> · {{ detail(q) }}</span></p>
                    <p class="muted">{{ t('c_personal.hrl_request_by', { name: q.by }) }}<template v-if="q.expires_at"> · {{ t('c_personal.hrl_request_until', { date: when(q.expires_at) }) }}</template></p>
                    <p class="muted">{{ q.needs === 'two' ? t('c_personal.hrl_needs_two') : t('c_personal.hrl_needs_all') }}</p>
                    <p v-if="q.needs === 'two' && q.by_me" class="muted">{{ t('c_personal.hrl_not_own') }}</p>
                    <div class="cluster">
                        <button v-if="q.may_confirm" type="button" class="btn btn--primary" :disabled="busy" @click="confirm(q)">{{ t('c_personal.hrl_confirm') }}</button>
                        <button v-if="q.may_refuse" type="button" class="btn btn--ghost" :disabled="busy" @click="refuse(q)">{{ q.by_me ? t('c_personal.hrl_withdraw') : t('c_personal.hrl_say_no') }}</button>
                    </div>
                </li>
            </ul>
        </template>

        <template v-if="adult">
            <template v-for="s in rules.settings" :key="`ask-${s.key}`">
                <div v-if="GO_AHEAD.includes(s.key) && s.rule === 'two'" class="cluster">
                    <button type="button" class="btn btn--secondary" :disabled="busy" @click="askGoAhead(s.key)">{{ t('c_personal.hrl_ask_button', { setting: settingName(s.key) }) }}</button>
                </div>
            </template>
            <ul v-if="rules.go_aheads.length" class="settings-list">
                <li v-for="g in rules.go_aheads" :key="g.setting + g.until" class="muted">{{ t('c_personal.hrl_go_ahead', { setting: settingName(g.setting), name: g.by, date: when(g.until) }) }}</li>
            </ul>
        </template>
    </div>
</template>
