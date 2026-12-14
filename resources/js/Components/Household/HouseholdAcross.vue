<script setup>
/**
 * Household rules across two boxes (W-0618) on the household page.
 * It shows the proposals of households on other nodes that wait for this person, with agree and
 * say no. For each household of this person it shows the members who live on other nodes, who of
 * them still has to answer an open proposal, and the approved links that can be added as members.
 * Every action answers with the whole state of this part of the page.
 */
import { ref, onMounted } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';

const props = defineProps({ households: { type: Array, default: () => [] } });
const { t } = useI18n();
const state = ref({ ready: false, votes: [], households: [] });
const busy = ref(false), error = ref(''), notice = ref('');
const roles = ref({}); // link id -> adult | child

async function call(url, method, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(url, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) { if (j.state) state.value = j.state; throw new Error(j.message || t('c_personal.failed')); }
        state.value = j;
        if (done) notice.value = done;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
onMounted(() => call('/household/across', 'GET', null, ''));

const answer = (v, agree) => call(`/household/across/votes/${v.id}/answer`, 'POST', { agree }, agree ? t('c_personal.htb_agreed') : t('c_personal.htb_refused'));
const admit = (h, c) => call(`/household/${h.id}/across/members`, 'POST', { link_id: c.link_id, role: roles.value[c.link_id] || 'adult' }, t('c_personal.htb_admitted'));
const nameOf = id => (props.households.find(h => h.id === id) || {}).name || '';
const detail = v => [v.details.person, v.details.name, v.details.email, v.details.role ? t(`c_personal.hh_role_${v.details.role}`) : '',
    v.details.preset ? t(`c_personal.hhr_rule_${v.details.preset}`) : '', v.details.on === true ? t('c_personal.hkt_on') : v.details.on === false ? t('c_personal.hkt_off') : '']
    .filter(Boolean).join(' · ');
const answerWord = a => a === 'agree' ? t('c_personal.htb_answer_agree') : a === 'refuse' ? t('c_personal.htb_answer_refuse') : t('c_personal.htb_answer_none');
</script>

<template>
    <section v-if="state.ready && (state.votes.length || state.households.some(h => h.members.length || h.candidates.length))" class="app-setting-card">
        <h3>{{ t('c_personal.htb_title') }}</h3>
        <p class="muted">{{ t('c_personal.htb_intro') }}</p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <template v-if="state.votes.length">
            <h4>{{ t('c_personal.htb_votes_title') }}</h4>
            <p class="muted">{{ t('c_personal.htb_votes_note') }}</p>
            <ul class="settings-list">
                <li v-for="v in state.votes" :key="v.id">
                    <p><strong>{{ t(`c_personal.hkt_act_${v.act}`) }}</strong><span v-if="detail(v)" class="muted"> · {{ detail(v) }}</span></p>
                    <p class="muted">{{ t('c_personal.htb_from', { household: v.household, node: v.node }) }}</p>
                    <p v-if="v.by" class="muted">{{ t('c_personal.hkt_proposed_by', { name: v.by }) }}</p>
                    <p class="muted">{{ t(`c_personal.htb_status_${v.status}`) }}<template v-if="v.answer"> · {{ answerWord(v.answer) }}</template></p>
                    <p v-if="v.waiting_to_send" class="muted">{{ t('c_personal.htb_waiting_to_send') }}</p>
                    <p v-if="v.note" class="muted">{{ v.note }}</p>
                    <div v-if="v.may_answer" class="cluster">
                        <Btn variant="primary" :disabled="busy" @click="answer(v, true)">{{ t('c_personal.hkt_agree') }}</Btn>
                        <Btn variant="ghost" :disabled="busy" @click="answer(v, false)">{{ t('c_personal.hkt_say_no') }}</Btn>
                    </div>
                </li>
            </ul>
        </template>

        <template v-for="h in state.households" :key="h.id">
            <template v-if="h.members.length || h.candidates.length">
                <h4>{{ t('c_personal.htb_members_title', { household: nameOf(h.id) }) }}</h4>
                <ul v-if="h.members.length" class="settings-list">
                    <li v-for="m in h.members" :key="m.id">
                        <p><strong>{{ m.name }}</strong> · {{ t(`c_personal.hh_role_${m.role}`) }} · {{ t('c_personal.htb_lives_on', { node: m.node }) }}</p>
                        <p v-if="!m.linked" class="muted">{{ t('c_personal.htb_link_ended') }}</p>
                    </li>
                </ul>
                <ul v-if="h.proposals.length" class="settings-list">
                    <li v-for="p in h.proposals" :key="p.id">
                        <p class="muted">{{ t('c_personal.htb_proposal_remote') }}</p>
                        <p v-for="r in p.remote" :key="r.name + r.node" class="muted">
                            {{ r.name }} · {{ answerWord(r.answer) }}
                            <template v-if="r.held"> · {{ t(`c_personal.htb_held_${r.held}`) }}</template>
                            <template v-else-if="!r.told"> · {{ t('c_personal.htb_not_told') }}</template>
                        </p>
                    </li>
                </ul>
                <template v-if="h.may_admit && h.candidates.length">
                    <p class="muted">{{ t('c_personal.htb_candidates_note') }}</p>
                    <ul class="settings-list">
                        <li v-for="c in h.candidates" :key="c.link_id" class="cluster">
                            <span>{{ c.name }} · {{ t('c_personal.htb_lives_on', { node: c.node }) }}</span>
                            <label class="cluster">
                                <span class="muted">{{ t('c_personal.htb_role') }}</span>
                                <select :value="roles[c.link_id] || 'adult'" class="select" @change="roles[c.link_id] = $event.target.value">
                                    <option value="adult">{{ t('c_personal.hh_role_adult') }}</option>
                                    <option value="child">{{ t('c_personal.hh_role_child') }}</option>
                                </select>
                            </label>
                            <Btn variant="secondary" :disabled="busy" @click="admit(h, c)">{{ t('c_personal.htb_admit') }}</Btn>
                        </li>
                    </ul>
                </template>
            </template>
        </template>
    </section>
</template>
