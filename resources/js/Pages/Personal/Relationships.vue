<script setup>
/**
 * The Relationships page (W-0492). A person invites another person and names the relationship.
 * The other person approves the tie. Each person names their own side and can rename it or end the
 * tie. A person keeps their own list of words. A head of a household says which words may not do
 * which household act. The agent of an organization names its members. The server decides who may
 * act, and every rule reads the words at the moment it is asked.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Link } from '@inertiajs/vue3';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';
import { wordLabel } from '@/lib/relationshipWords';

const props = defineProps({ initial: { type: Object, default: () => ({}) } });
const { t, te } = useI18n();
const state = ref(props.initial || {});
const error = ref(''), notice = ref(''), busy = ref(false);

const words = computed(() => state.value.words || []);
const label = (w) => wordLabel(t, te, w);
const when = (v) => (v ? new Date(v).toLocaleDateString() : '');

const invite = ref({ email: '', word: '', own: '', name: '' });
const newWord = ref('');
const answerWord = ref({});
const renameWord = ref({});
const rule = ref({});
const ruleOf = (h) => (rule.value[h.id] ??= { act: 'invite', word: words.value[0] || '' });

async function call(url, method, body, done) {
    error.value = ''; notice.value = ''; busy.value = true;
    try {
        const r = await csrfFetch(`/settings/relationships${url}`, {
            method,
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: body ? JSON.stringify(body) : undefined,
        }, t);
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.rrl_tie_failed'));
        state.value = j;
        notice.value = done || t('c_personal.rrl_tie_saved');
        return true;
    } catch (e) { error.value = e.message; return false; } finally { busy.value = false; }
}

async function sendInvite() {
    const i = invite.value;
    const word = i.word === '__own' ? i.own : i.word;
    const ok = await call('/invite', 'POST', { email: i.email, word: word || null, name: i.name || null }, t('c_personal.rrl_tie_invited'));
    if (ok) invite.value = { email: '', word: '', own: '', name: '' };
}
const answer = (r, approve) => call(`/requests/${r.id}/answer`, 'POST', { approve, word: approve ? (answerWord.value[r.id] || null) : null }, approve ? t('c_personal.rrl_tie_approved') : t('c_personal.rrl_tie_refused'));
const withdraw = (r) => call(`/requests/${r.id}/withdraw`, 'POST', null, t('c_personal.rrl_tie_withdrawn'));
const rename = (tie) => call(`/ties/${tie.id}/name`, 'POST', { word: renameWord.value[tie.id] ?? tie.word ?? null }, t('c_personal.rrl_tie_renamed'));
function endTie(tie) {
    if (!window.confirm(t('c_personal.rrl_tie_end_confirm', { name: tie.name }))) return;
    call(`/ties/${tie.id}`, 'DELETE', null, t('c_personal.rrl_tie_ended'));
}
const cancelLink = (l) => call(`/links/${l.id}`, 'DELETE', null, t('c_personal.rrl_tie_link_cancelled'));
async function addWord() {
    if (await call('/words', 'POST', { word: newWord.value }, t('c_personal.rrl_tie_word_added'))) newWord.value = '';
}
const removeWord = (w) => call('/words/remove', 'POST', { word: w }, t('c_personal.rrl_tie_word_removed'));
const setRule = (h, act, word, refuse) => call(`/households/${h.id}/rules`, 'POST', { act, word, refuse }, t('c_personal.rrl_tie_saved'));
const memberWord = (o, m, word) => call(`/organizations/${o.id}/members/${m.user_id}`, 'POST', { word: word || null }, t('c_personal.rrl_tie_saved'));
const copy = (url) => navigator.clipboard?.writeText(url).then(() => { notice.value = t('c_personal.rrl_tie_link_copied'); });
</script>

<template>
    <SettingsShell current="relationships" :title="t('c_personal.rrl_tie_title')">
        <template #intro>{{ t('c_personal.rrl_tie_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="state.ready === false" class="muted">{{ t('c_personal.rrl_tie_not_ready') }}</p>

        <template v-else>
            <section class="app-setting-card" aria-labelledby="rrl-invite">
                <h2 id="rrl-invite">{{ t('c_personal.rrl_tie_invite_title') }}</h2>
                <p class="muted">{{ t('c_personal.rrl_tie_invite_body') }}</p>
                <form @submit.prevent="sendInvite">
                    <Field :label="t('c_personal.rrl_tie_email')"><template #control="{ id }"><input :id="id" v-model="invite.email" type="email" required maxlength="255" autocomplete="off" class="field-input"></template></Field>
                    <Field :label="t('c_personal.rrl_tie_word')"><template #control="{ id }">
                        <select :id="id" v-model="invite.word" class="select">
                            <option value="">{{ t('c_personal.rrl_tie_word_none') }}</option>
                            <option v-for="w in words" :key="w" :value="w">{{ label(w) }}</option>
                            <option value="__own">{{ t('c_personal.rrl_tie_word_own') }}</option>
                        </select>
                    </template></Field>
                    <Field v-if="invite.word === '__own'" :label="t('c_personal.rrl_tie_word_own_label')"><template #control="{ id }"><input :id="id" v-model="invite.own" type="text" maxlength="60" autocomplete="off" class="field-input"></template></Field>
                    <Field :label="t('c_personal.rrl_tie_name')" :hint="t('c_personal.rrl_tie_name_hint')"><template #control="{ id }"><input :id="id" v-model="invite.name" type="text" maxlength="120" autocomplete="off" class="field-input"></template></Field>
                    <Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.rrl_tie_send') }}</Btn>
                </form>
            </section>

            <section v-if="(state.waiting || []).length" class="app-setting-card" aria-labelledby="rrl-waiting">
                <h2 id="rrl-waiting">{{ t('c_personal.rrl_tie_waiting_title') }}</h2>
                <div v-for="r in state.waiting" :key="r.id" class="rrl-row">
                    <p><strong>{{ r.name }}</strong> {{ t('c_personal.rrl_tie_waiting_asks') }}</p>
                    <Field :label="t('c_personal.rrl_tie_your_word', { name: r.name })"><template #control="{ id }">
                        <select :id="id" v-model="answerWord[r.id]" class="select">
                            <option value="">{{ t('c_personal.rrl_tie_word_none') }}</option>
                            <option v-for="w in words" :key="w" :value="w">{{ label(w) }}</option>
                        </select>
                    </template></Field>
                    <div class="cluster">
                        <Btn variant="primary" :disabled="busy" @click="answer(r, true)">{{ t('c_personal.rrl_tie_approve') }}</Btn>
                        <Btn variant="secondary" :disabled="busy" @click="answer(r, false)">{{ t('c_personal.rrl_tie_refuse') }}</Btn>
                    </div>
                </div>
            </section>

            <section class="app-setting-card" aria-labelledby="rrl-ties">
                <h2 id="rrl-ties">{{ t('c_personal.rrl_tie_ties_title') }}</h2>
                <p class="muted">{{ t('c_personal.rrl_tie_ties_body') }}</p>
                <p v-if="!(state.ties || []).length" class="muted">{{ t('c_personal.rrl_tie_ties_empty') }}</p>
                <div v-for="tie in state.ties" :key="tie.id" class="rrl-row">
                    <p><strong>{{ tie.name }}</strong> <span class="muted"> · {{ tie.word ? label(tie.word) : t('c_personal.rrl_tie_word_none') }} · {{ t('c_personal.rrl_tie_since', { when: when(tie.since) }) }}</span></p>
                    <Field :label="t('c_personal.rrl_tie_your_word', { name: tie.name })"><template #control="{ id }">
                        <select :id="id" :value="renameWord[tie.id] ?? tie.word ?? ''" class="select" @change="renameWord[tie.id] = $event.target.value">
                            <option value="">{{ t('c_personal.rrl_tie_word_none') }}</option>
                            <option v-for="w in words" :key="w" :value="w">{{ label(w) }}</option>
                        </select>
                    </template></Field>
                    <div class="cluster">
                        <Btn variant="secondary" :disabled="busy" @click="rename(tie)">{{ t('c_personal.rrl_tie_rename') }}</Btn>
                        <Btn variant="danger" :disabled="busy" @click="endTie(tie)">{{ t('c_personal.rrl_tie_end') }}</Btn>
                    </div>
                </div>
            </section>

            <section v-if="(state.sent || []).length || (state.links || []).length" class="app-setting-card" aria-labelledby="rrl-sent">
                <h2 id="rrl-sent">{{ t('c_personal.rrl_tie_sent_title') }}</h2>
                <div v-for="r in state.sent" :key="r.id" class="rrl-row">
                    <p><strong>{{ r.name }}</strong> <span v-if="r.word" class="muted"> · {{ label(r.word) }}</span> <span class="muted"> · {{ t('c_personal.rrl_tie_sent_waits') }}</span></p>
                    <Btn variant="secondary" :disabled="busy" @click="withdraw(r)">{{ t('c_personal.rrl_tie_withdraw') }}</Btn>
                </div>
                <div v-for="l in state.links" :key="l.id" class="rrl-row">
                    <p><strong>{{ l.name }}</strong> <span class="muted"> · {{ l.email }}<template v-if="l.word"> · {{ label(l.word) }}</template> · {{ t('c_personal.rrl_tie_link_until', { when: when(l.expires_at) }) }}</span></p>
                    <p class="muted">{{ t('c_personal.rrl_tie_link_note') }}</p>
                    <p><code>{{ l.url }}</code></p>
                    <div class="cluster">
                        <Btn variant="secondary" :disabled="busy" @click="copy(l.url)">{{ t('c_personal.rrl_tie_link_copy') }}</Btn>
                        <Btn variant="secondary" :disabled="busy" @click="cancelLink(l)">{{ t('c_personal.rrl_tie_link_cancel') }}</Btn>
                    </div>
                </div>
            </section>

            <section class="app-setting-card" aria-labelledby="rrl-words">
                <h2 id="rrl-words">{{ t('c_personal.rrl_tie_words_title') }}</h2>
                <p class="muted">{{ t('c_personal.rrl_tie_words_body') }}</p>
                <ul v-if="(state.own_words || []).length" class="settings-list">
                    <li v-for="w in state.own_words" :key="w">{{ w }} <Btn variant="secondary" :disabled="busy" @click="removeWord(w)">{{ t('c_personal.rrl_tie_word_remove') }}</Btn></li>
                </ul>
                <form @submit.prevent="addWord">
                    <Field :label="t('c_personal.rrl_tie_word_new')"><template #control="{ id }"><input :id="id" v-model="newWord" type="text" required maxlength="60" autocomplete="off" class="field-input"></template></Field>
                    <Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.rrl_tie_word_add') }}</Btn>
                </form>
                <p class="muted">
                    {{ t('c_personal.rrl_tie_audience_hint') }}
                    <Link href="/settings/audience">{{ t('c_personal.rrl_tie_audience_link') }}</Link>
                </p>
            </section>

            <section v-for="h in state.households || []" :key="h.id" class="app-setting-card" :aria-labelledby="`rrl-hh-${h.id}`">
                <h2 :id="`rrl-hh-${h.id}`">{{ t('c_personal.rrl_tie_rules_title', { name: h.name }) }}</h2>
                <p class="muted">{{ t('c_personal.rrl_tie_rules_body') }}</p>
                <p v-if="!h.rules.length" class="muted">{{ t('c_personal.rrl_tie_rules_empty') }}</p>
                <ul v-else class="settings-list">
                    <li v-for="r in h.rules" :key="`${r.act}:${r.word}`">
                        {{ t('c_personal.rrl_tie_rule_line', { word: label(r.word), act: t(`c_personal.rrl_tie_act_${r.act}`) }) }}
                        <Btn variant="secondary" :disabled="busy" @click="setRule(h, r.act, r.word, false)">{{ t('c_personal.rrl_tie_rule_remove') }}</Btn>
                    </li>
                </ul>
                <form @submit.prevent="setRule(h, ruleOf(h).act, ruleOf(h).word, true)">
                    <Field :label="t('c_personal.rrl_tie_rule_word')"><template #control="{ id }">
                        <select :id="id" v-model="ruleOf(h).word" class="select" required>
                            <option v-for="w in words" :key="w" :value="w">{{ label(w) }}</option>
                        </select>
                    </template></Field>
                    <Field :label="t('c_personal.rrl_tie_rule_act')"><template #control="{ id }">
                        <select :id="id" v-model="ruleOf(h).act" class="select">
                            <option v-for="a in state.rule_acts || []" :key="a" :value="a">{{ t(`c_personal.rrl_tie_act_${a}`) }}</option>
                        </select>
                    </template></Field>
                    <Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.rrl_tie_rule_add') }}</Btn>
                </form>
            </section>

            <section v-for="o in state.organizations || []" :key="o.id" class="app-setting-card" :aria-labelledby="`rrl-org-${o.id}`">
                <h2 :id="`rrl-org-${o.id}`">{{ t('c_personal.rrl_tie_org_title', { name: o.name }) }}</h2>
                <p class="muted">{{ t('c_personal.rrl_tie_org_body') }}</p>
                <p v-if="!o.members.length" class="muted">{{ t('c_personal.rrl_tie_org_empty') }}</p>
                <div v-for="m in o.members" :key="m.user_id" class="rrl-row">
                    <Field :label="t('c_personal.rrl_tie_your_word', { name: m.name })"><template #control="{ id }">
                        <select :id="id" :value="m.word || ''" class="select" :disabled="busy" @change="memberWord(o, m, $event.target.value)">
                            <option value="">{{ t('c_personal.rrl_tie_word_none') }}</option>
                            <option v-for="w in words" :key="w" :value="w">{{ label(w) }}</option>
                            <option v-if="m.word && !words.includes(m.word)" :value="m.word">{{ m.word }}</option>
                        </select>
                    </template></Field>
                </div>
            </section>
        </template>
    </SettingsShell>
</template>

<style scoped>
.rrl-row { border-block-start: 1px solid var(--color-border, #ddd); padding-block: 0.75rem; }
</style>
