<script setup>
/**
 * The Relationships page (W-0492). A person invites another person and names the relationship.
 * The other person approves the tie. Each person names their own side and can rename it or end the
 * tie. A person keeps their own list of words. A head of a household says which words may not do
 * which household act. The agent of an organization names its members. The server decides who may
 * act, and every rule reads the words at the moment it is asked.
 *
 * Lane R1b: the page in the Me pattern. Requests waiting for the person come first, then the ties,
 * the invites sent, the words, and the household and organization rules, each as rows with the
 * action at the row end. An invite link shows as text to select and as a QR code, so a TV or a
 * kiosk with no clipboard can pass it on. It works once, for one person.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Link } from '@inertiajs/vue3';
import QrCode from '@/Components/Sharing/QrCode.vue';
import MePage from '@/Components/Me/MePage.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';
import { wordLabel } from '@/lib/relationshipWords';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
const lf = useLocaleFormat(); // dates and numbers in the app language

const props = defineProps({ initial: { type: Object, default: () => ({}) } });
const { t, te } = useI18n();
const state = ref(props.initial || {});
const error = ref(''), notice = ref(''), busy = ref(false);

const words = computed(() => state.value.words || []);
const label = (w) => wordLabel(t, te, w);
const when = (v) => (v ? lf.date(v) : '');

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
</script>

<template>
    <MePage settings :title="t('c_personal.rrl_tie_title')">
        <template #intro>{{ t('c_personal.rrl_tie_intro') }}</template>
        <template v-if="state.ready !== false" #actions>
            <a href="#rrl-invite" class="btn btn--primary btn--sm"><Icon name="user-plus" size="sm" />{{ t('c_personal.rrl_tie_invite_title') }}</a>
        </template>

        <p v-if="notice" role="status" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error"><Icon name="alert-triangle" size="sm" /> {{ error }}</p>

        <EmptyState v-if="state.ready === false" icon="info" :title="t('c_personal.rrl_tie_not_ready')" />

        <template v-else>
            <FrameCard v-if="(state.waiting || []).length" :title="t('c_personal.rrl_tie_waiting_title')" mark="bell" space="me">
                <ul class="frame-list">
                    <li v-for="r in state.waiting" :key="r.id" class="frame-row rel-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ r.name }}</span>
                            <span class="frame-row-s">{{ t('c_personal.rrl_tie_waiting_asks') }}</span>
                            <Field :label="t('c_personal.rrl_tie_your_word', { name: r.name })"><template #control="{ id }">
                                <select :id="id" v-model="answerWord[r.id]" class="select">
                                    <option value="">{{ t('c_personal.rrl_tie_word_none') }}</option>
                                    <option v-for="w in words" :key="w" :value="w">{{ label(w) }}</option>
                                </select>
                            </template></Field>
                        </span>
                        <span class="frame-row-end">
                            <span class="frame-chip frame-chip--warn"><Icon name="clock" size="sm" />{{ t('c_me.rel_needs_answer') }}</span>
                            <Btn variant="primary" size="sm" :disabled="busy" @click="answer(r, true)">{{ t('c_personal.rrl_tie_approve') }}</Btn>
                            <Btn variant="secondary" size="sm" :disabled="busy" @click="answer(r, false)">{{ t('c_personal.rrl_tie_refuse') }}</Btn>
                        </span>
                    </li>
                </ul>
            </FrameCard>

            <FrameCard :title="t('c_personal.rrl_tie_ties_title')" mark="users" space="me">
                <p>{{ t('c_personal.rrl_tie_ties_body') }}</p>
                <EmptyState v-if="!(state.ties || []).length" icon="users" :title="t('c_personal.rrl_tie_ties_empty')" :body="t('c_me.rel_ties_empty_body')">
                    <a href="#rrl-invite" class="btn btn--ghost btn--sm">{{ t('c_personal.rrl_tie_invite_title') }}</a>
                </EmptyState>
                <ul v-else class="frame-list">
                    <li v-for="tie in state.ties" :key="tie.id" class="frame-row rel-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ tie.name }}</span>
                            <span class="frame-row-s">{{ tie.word ? label(tie.word) : t('c_personal.rrl_tie_word_none') }} · {{ t('c_personal.rrl_tie_since', { when: when(tie.since) }) }}</span>
                            <Field :label="t('c_personal.rrl_tie_your_word', { name: tie.name })"><template #control="{ id }">
                                <select :id="id" :value="renameWord[tie.id] ?? tie.word ?? ''" class="select" @change="renameWord[tie.id] = $event.target.value">
                                    <option value="">{{ t('c_personal.rrl_tie_word_none') }}</option>
                                    <option v-for="w in words" :key="w" :value="w">{{ label(w) }}</option>
                                </select>
                            </template></Field>
                        </span>
                        <span class="frame-row-end">
                            <span class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_me.rel_linked') }}</span>
                            <Btn variant="secondary" size="sm" :disabled="busy" @click="rename(tie)">{{ t('c_personal.rrl_tie_rename') }}</Btn>
                            <Btn variant="danger" size="sm" :disabled="busy" @click="endTie(tie)">{{ t('c_personal.rrl_tie_end') }}</Btn>
                        </span>
                    </li>
                </ul>
            </FrameCard>

            <section class="frame-card" aria-labelledby="rrl-invite">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="user-plus" size="sm" /></span><h2 id="rrl-invite">{{ t('c_personal.rrl_tie_invite_title') }}</h2></div>
                <p>{{ t('c_personal.rrl_tie_invite_body') }}</p>
                <form class="me-form" @submit.prevent="sendInvite">
                    <Field :label="t('c_personal.rrl_tie_email')"><template #control="{ id }"><input :id="id" v-model="invite.email" type="email" required maxlength="255" autocomplete="off" class="field-input"></template></Field>
                    <div class="me-form-pair">
                        <Field :label="t('c_personal.rrl_tie_word')"><template #control="{ id }">
                            <select :id="id" v-model="invite.word" class="select">
                                <option value="">{{ t('c_personal.rrl_tie_word_none') }}</option>
                                <option v-for="w in words" :key="w" :value="w">{{ label(w) }}</option>
                                <option value="__own">{{ t('c_personal.rrl_tie_word_own') }}</option>
                            </select>
                        </template></Field>
                        <Field v-if="invite.word === '__own'" :label="t('c_personal.rrl_tie_word_own_label')"><template #control="{ id }"><input :id="id" v-model="invite.own" type="text" maxlength="60" autocomplete="off" class="field-input"></template></Field>
                    </div>
                    <Field :label="t('c_personal.rrl_tie_name')" :hint="t('c_personal.rrl_tie_name_hint')"><template #control="{ id }"><input :id="id" v-model="invite.name" type="text" maxlength="120" autocomplete="off" class="field-input"></template></Field>
                    <div><Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.rrl_tie_send') }}</Btn></div>
                </form>
            </section>

            <FrameCard v-if="(state.sent || []).length || (state.links || []).length" :title="t('c_personal.rrl_tie_sent_title')" mark="mail" space="me">
                <ul class="frame-list">
                    <li v-for="r in state.sent" :key="r.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ r.name }}</span>
                            <span v-if="r.word" class="frame-row-s">{{ label(r.word) }}</span>
                        </span>
                        <span class="frame-row-end">
                            <span class="frame-chip frame-chip--info"><Icon name="clock" size="sm" />{{ t('c_personal.rrl_tie_sent_waits') }}</span>
                            <Btn variant="ghost" size="sm" :disabled="busy" @click="withdraw(r)">{{ t('c_personal.rrl_tie_withdraw') }}</Btn>
                        </span>
                    </li>
                    <li v-for="l in state.links" :key="l.id" class="frame-row rel-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ l.name }}</span>
                            <span class="frame-row-s">{{ l.email }}<template v-if="l.word"> · {{ label(l.word) }}</template></span>
                            <span class="frame-row-s">{{ t('c_personal.rrl_tie_link_note') }}</span>
                            <QrCode class="rel-link-code" :value="l.url" :ends-at="l.expires_at" :label="t('c_personal.rrl_tie_link_qr_label', { name: l.name })" size="10rem" />
                        </span>
                        <span class="frame-row-end">
                            <span class="frame-chip frame-chip--info"><Icon name="clock" size="sm" />{{ t('c_personal.rrl_tie_link_until', { when: when(l.expires_at) }) }}</span>
                            <Btn variant="ghost" size="sm" :disabled="busy" @click="cancelLink(l)">{{ t('c_personal.rrl_tie_link_cancel') }}</Btn>
                        </span>
                    </li>
                </ul>
            </FrameCard>

            <FrameCard :title="t('c_personal.rrl_tie_words_title')" mark="label" space="me">
                <p>{{ t('c_personal.rrl_tie_words_body') }}</p>
                <ul v-if="(state.own_words || []).length" class="frame-list">
                    <li v-for="w in state.own_words" :key="w" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ w }}</span></span>
                        <span class="frame-row-end"><Btn variant="ghost" size="sm" :disabled="busy" @click="removeWord(w)">{{ t('c_personal.rrl_tie_word_remove') }}</Btn></span>
                    </li>
                </ul>
                <form class="me-form" @submit.prevent="addWord">
                    <Field :label="t('c_personal.rrl_tie_word_new')"><template #control="{ id }"><input :id="id" v-model="newWord" type="text" required maxlength="60" autocomplete="off" class="field-input"></template></Field>
                    <div><Btn variant="secondary" type="submit" :disabled="busy"><Icon name="plus" size="sm" />{{ t('c_personal.rrl_tie_word_add') }}</Btn></div>
                </form>
                <p class="frame-row-s">{{ t('c_personal.rrl_tie_audience_hint') }}</p>
                <div class="frame-card-foot"><Link href="/settings/audience" class="btn btn--ghost btn--sm">{{ t('c_personal.rrl_tie_audience_link') }}<Icon name="arrow-right" size="sm" /></Link></div>
            </FrameCard>

            <section v-for="h in state.households || []" :key="h.id" class="frame-card" :aria-labelledby="`rrl-hh-${h.id}`">
                <div class="frame-card-head"><span class="frame-mk sp-household" aria-hidden="true"><Icon name="home" size="sm" /></span><h2 :id="`rrl-hh-${h.id}`">{{ t('c_personal.rrl_tie_rules_title', { name: h.name }) }}</h2></div>
                <p>{{ t('c_personal.rrl_tie_rules_body') }}</p>
                <p v-if="!h.rules.length" class="frame-row-s">{{ t('c_personal.rrl_tie_rules_empty') }}</p>
                <ul v-else class="frame-list">
                    <li v-for="r in h.rules" :key="`${r.act}:${r.word}`" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ t('c_personal.rrl_tie_rule_line', { word: label(r.word), act: t(`c_personal.rrl_tie_act_${r.act}`) }) }}</span></span>
                        <span class="frame-row-end"><Btn variant="ghost" size="sm" :disabled="busy" @click="setRule(h, r.act, r.word, false)">{{ t('c_personal.rrl_tie_rule_remove') }}</Btn></span>
                    </li>
                </ul>
                <form class="me-form" @submit.prevent="setRule(h, ruleOf(h).act, ruleOf(h).word, true)">
                    <div class="me-form-pair">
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
                    </div>
                    <div><Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.rrl_tie_rule_add') }}</Btn></div>
                </form>
            </section>

            <section v-for="o in state.organizations || []" :key="o.id" class="frame-card" :aria-labelledby="`rrl-org-${o.id}`">
                <div class="frame-card-head"><span class="frame-mk sp-organizations" aria-hidden="true"><Icon name="building" size="sm" /></span><h2 :id="`rrl-org-${o.id}`">{{ t('c_personal.rrl_tie_org_title', { name: o.name }) }}</h2></div>
                <p>{{ t('c_personal.rrl_tie_org_body') }}</p>
                <p v-if="!o.members.length" class="frame-row-s">{{ t('c_personal.rrl_tie_org_empty') }}</p>
                <ul v-else class="frame-list">
                    <li v-for="m in o.members" :key="m.user_id" class="frame-row">
                        <span class="frame-row-main">
                            <Field :label="t('c_personal.rrl_tie_your_word', { name: m.name })"><template #control="{ id }">
                                <select :id="id" :value="m.word || ''" class="select" :disabled="busy" @change="memberWord(o, m, $event.target.value)">
                                    <option value="">{{ t('c_personal.rrl_tie_word_none') }}</option>
                                    <option v-for="w in words" :key="w" :value="w">{{ label(w) }}</option>
                                    <option v-if="m.word && !words.includes(m.word)" :value="m.word">{{ m.word }}</option>
                                </select>
                            </template></Field>
                        </span>
                    </li>
                </ul>
            </section>
        </template>
    </MePage>
</template>

<style scoped>
.rel-row { align-items: flex-start; }
.rel-link-code { margin-block-start: var(--space-2); }
.rel-row .field { margin-block-start: var(--space-2); max-inline-size: 24rem; }
</style>
