<script setup>
/**
 * People on this box (lane R5b redraw). One row per account: the name, the email, the state of the
 * account in words, how the person signs in and when they were last seen. The node operator makes a
 * password link for a person who cannot sign in. The server shows this page to the node operator only
 * (PeopleController), because it lists every email address on the box.
 *
 * Lane P1: the owner adds a person here. Name and email go to POST /node/people/invite, which calls
 * RelationshipBook::invite, the same call as the add-person guide. A person with no account gets a link
 * that works once; the owner copies it and sends it. The open links show with Copy and Cancel. The box
 * sends no mail, so a link is sent again by copying it again.
 */
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue'; // lane GF11: the box guide of this page
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import StateChip from '@/Components/Node/StateChip.vue';
import CopyValue from '@/Components/Wizard/CopyValue.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';
import { initialsOf } from '@/lib/spaces.js';
import { whenText } from '@/lib/boxPages.js';
import GuestCallsOwnerPanel from '@/Components/Civic/Room/GuestCallsOwnerPanel.vue'; // lane guest (G8, G11): the guest seats of the box

const props = defineProps({ people: { type: Array, default: () => [] }, total: Number, q: String, page: Number, more: Boolean, registration: String,
    invites: { type: Array, default: () => [] },
    // Work row W-1069: the owner verifies a person of this box (F-IND-030).
    verification: { type: Object, default: () => ({ mode: 'owner', at_once: false, owner_path: false, days: 30 }) } });
const { t, locale } = useI18n();
const search = ref(props.q || '');
const busy = ref(false), error = ref(''), link = ref(null);
const go = (page = 1) => router.get('/node/people', { q: search.value || undefined, page: page > 1 ? page : undefined }, { preserveState: true });

/* The account states of the users table, in words. An unknown state reads as its own row, muted. */
const STATUS = { registered: ['', 'pp_status_registered'], identity_verified: ['active', 'pp_status_verified'], closed: ['failed', 'pp_status_closed'], deceased: ['', 'pp_status_deceased'] };
const statusOf = s => STATUS[s] || ['', 'pp_status_other'];
const REG = ['open', 'invite', 'closed'];
const regKey = m => 'c_boxpages.pp_reg_' + (REG.includes(m) ? m : 'open');

/* Lane P1: add a person (one write path: RelationshipBook::invite, shared with the add-person guide). */
const invites = ref(props.invites || []);
const add = ref({ name: '', email: '' });
const adding = ref(false), addError = ref(''), addNotice = ref('');
async function sendInvite(method, path, body, done) {
    adding.value = true; addError.value = ''; addNotice.value = '';
    try {
        const r = await csrfFetch(path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined });
        const data = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(data.message || t('c_personal.failed'));
        invites.value = Array.isArray(data.invites) ? data.invites : [];
        addNotice.value = done;
        return true;
    } catch (e) { addError.value = e.message; return false; } finally { adding.value = false; }
}
const invite = () => sendInvite('POST', '/node/people/invite', { name: add.value.name.trim(), email: add.value.email.trim() }, t('c_boxpages.pp_add_made'))
    .then((ok) => { if (ok) add.value = { name: '', email: '' }; });
const cancelInvite = (l) => sendInvite('DELETE', `/node/people/invites/${l.id}`, null, t('c_boxpages.pp_invite_cancelled'));

/* Work row W-1069: the owner verifies a person. The server files F-IND-030 and answers the reason when it refuses. */
const verifying = ref(false), verifyError = ref(''), verifyNotice = ref('');
async function verifyPerson(person) {
    verifying.value = true; verifyError.value = ''; verifyNotice.value = '';
    try {
        const r = await csrfFetch(`/node/people/${person.id}/verify`, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' } });
        const data = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(data.message || t('c_personal.failed'));
        verifyNotice.value = t('c_boxpages.pp_verify_done', { name: person.name });
        router.reload({ only: ['people'], preserveScroll: true });
    } catch (e) { verifyError.value = e.message; } finally { verifying.value = false; }
}

/* W-0666 (one sign-in): the owner gives or takes the node operator permission of another person. The server records each act. */
const setting = ref(false), operatorError = ref(''), operatorNotice = ref('');
async function setOperator(person, on) {
    setting.value = true; operatorError.value = ''; operatorNotice.value = '';
    try {
        const r = await csrfFetch(`/node/people/${person.id}/operator`, { method: on ? 'POST' : 'DELETE', headers: { Accept: 'application/json', 'Content-Type': 'application/json' } });
        const data = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(data.message || t('c_personal.failed'));
        operatorNotice.value = t(on ? 'c_boxpages.pp_op_given' : 'c_boxpages.pp_op_taken', { name: person.name });
        router.reload({ only: ['people'], preserveScroll: true });
    } catch (e) { operatorError.value = e.message; } finally { setting.value = false; }
}

async function resetLink(person, clear) {
    busy.value = true; error.value = ''; link.value = null;
    try {
        const r = await csrfFetch('/connections/security/reset-links', {
            method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ email: person.email, clear_second_factor: clear }),
        });
        const data = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(data.message || t('c_personal.failed'));
        link.value = { name: person.name, url: data.url };
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
</script>

<template>
    <NodeFrame page="node-people" :title="t('c_personal.set_nav_people')">
        <template #intro>{{ t('c_personal.people_intro') }}</template>
        <FlowLaunchCards v-if="!q && total <= 1" surface="node.people" :level="2" />

        <FrameCard :title="t('c_boxpages.pp_add_title')" mark="user-plus" space="box">
            <p class="frame-row-s">{{ t('c_boxpages.pp_add_intro') }}</p>
            <p class="frame-row-s">{{ t('c_boxpages.pp_add_sees') }}</p>
            <form class="wz-form bx-add" @submit.prevent="invite">
                <Field :label="t('c_boxpages.pp_add_name')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="add.name" type="text" maxlength="120" autocomplete="off"></template>
                </Field>
                <Field :label="t('c_boxpages.pp_add_email')" :hint="t('c_boxpages.pp_add_email_hint')">
                    <template #control="{ id, describedBy }"><input :id="id" class="field-input" v-model="add.email" :aria-describedby="describedBy" type="email" inputmode="email" maxlength="255" autocomplete="off" spellcheck="false"></template>
                </Field>
                <div class="wz-actions"><Btn type="submit" variant="primary" :disabled="adding"><Icon name="user-plus" size="sm" />{{ t('c_personal.people_invite_make') }}</Btn></div>
            </form>
            <div v-if="addNotice" role="status" class="wz-msg wz-msg--ok"><Icon name="check" size="sm" /><p>{{ addNotice }}</p></div>
            <div v-if="addError" role="alert" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><p>{{ addError }}</p></div>

            <template v-if="invites.length">
                <h3 class="frame-row-t">{{ t('c_boxpages.pp_invites_title') }}</h3>
                <p class="frame-row-s">{{ t('c_boxpages.pp_invite_again') }}</p>
                <ul class="frame-list bx-invites">
                    <li v-for="l in invites" :key="l.id" class="frame-row bx-person">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ l.name }}</span>
                            <span class="frame-row-s">{{ l.email }}</span>
                            <span class="frame-row-s">{{ t('c_boxpages.pp_invite_until', { when: whenText(l.expires_at, '', locale) }) }}</span>
                            <CopyValue :label="t('c_boxpages.pp_invite_link')" :value="l.url" />
                        </span>
                        <span class="frame-row-end">
                            <Btn size="sm" variant="secondary" :disabled="adding" @click="cancelInvite(l)">{{ t('c_boxpages.pp_invite_cancel') }}</Btn>
                        </span>
                    </li>
                </ul>
            </template>
        </FrameCard>

        <FrameCard :title="t('c_boxpages.pp_verify_title')" mark="shield" space="box">
            <!-- W-1085: the box confirms a declared home at once, so nobody verifies. -->
            <p v-if="verification.at_once" class="frame-row-s">{{ t('c_boxpages.pp_verify_declared') }}</p>
            <template v-else>
                <p class="frame-row-s">{{ t('c_boxpages.pp_verify_intro', { days: verification.days }) }}</p>
                <p class="frame-row-s">{{ verification.owner_path ? t('c_boxpages.pp_verify_how') : t('c_boxpages.pp_verify_off') }}</p>
            </template>
            <p class="frame-row-s">{{ t('c_boxpages.pp_verify_right') }}</p>
            <div v-if="verifyNotice" role="status" class="wz-msg wz-msg--ok"><Icon name="check" size="sm" /><p>{{ verifyNotice }}</p></div>
            <div v-if="verifyError" role="alert" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><p>{{ verifyError }}</p></div>
        </FrameCard>

        <FrameCard :title="t('c_boxpages.pp_op_title')" mark="key" space="box">
            <p class="frame-row-s">{{ t('c_boxpages.pp_op_intro') }}</p>
            <p class="frame-row-s">{{ t('c_boxpages.pp_op_how') }}</p>
            <div v-if="operatorNotice" role="status" class="wz-msg wz-msg--ok"><Icon name="check" size="sm" /><p>{{ operatorNotice }}</p></div>
            <div v-if="operatorError" role="alert" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><p>{{ operatorError }}</p></div>
        </FrameCard>

        <FrameCard :title="t('c_personal.people_title', { n: total })" mark="users" space="box">
            <p class="frame-row-s">{{ t('c_personal.people_registration') }}: <strong>{{ t(regKey(registration)) }}</strong></p>
            <form class="bx-search" role="search" @submit.prevent="go(1)">
                <Field :label="t('c_personal.people_find')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="search" maxlength="120" type="search"></template>
                </Field>
                <Btn type="submit" variant="secondary"><Icon name="search" size="sm" />{{ t('c_personal.people_search') }}</Btn>
            </form>

            <div v-if="link" role="status" class="wz-msg wz-msg--ok">
                <Icon name="key" size="sm" />
                <div class="wz-msg-body">
                    <strong>{{ link.name }}</strong>
                    <CopyValue :label="t('c_personal.sec_reset_made')" :value="link.url" />
                </div>
            </div>
            <div v-if="error" role="alert" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><p>{{ error }}</p></div>

            <EmptyState v-if="!people.length" icon="users" :title="q ? t('c_boxpages.pp_none_found') : t('c_boxpages.pp_none')" />
            <ul v-else class="frame-list bx-people">
                <li v-for="p in people" :key="p.id" class="frame-row bx-person">
                    <span class="avatar" aria-hidden="true">{{ initialsOf(p.name) }}</span>
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ p.name }}<span v-if="p.operator" class="frame-chip frame-chip--info bx-inline"><Icon name="shield" size="sm" />{{ t('c_boxpages.pp_owner') }}</span><span v-if="p.first_owner" class="frame-chip bx-inline">{{ t('c_boxpages.pp_op_first') }}</span></span>
                        <span class="frame-row-s">{{ p.email }}</span>
                        <span class="frame-row-s">
                            <StateChip :state="statusOf(p.status)[0]">{{ t('c_boxpages.' + statusOf(p.status)[1]) }}</StateChip>
                            {{ t('c_boxpages.pp_joined', { when: whenText(p.joined, '', locale) }) }}
                        </span>
                        <span class="frame-row-s">
                            <StateChip :state="p.verified ? 'active' : ''">{{ p.verified ? t('c_boxpages.pp_verified_' + (['owner', 'vouch', 'first_start'].includes(p.verified_via) ? p.verified_via : 'proof')) : t('c_boxpages.pp_not_verified') }}</StateChip>
                        </span>
                        <span class="frame-row-s">
                            <Icon :name="p.two_factor ? 'lock' : 'minus'" size="sm" /> {{ p.two_factor ? t('c_personal.people_2fa_on') : t('c_personal.people_2fa_off') }}
                            · {{ t('c_personal.people_passkeys', { n: p.passkeys }) }} · {{ t('c_personal.people_linked', { n: p.linked }) }}
                        </span>
                        <span class="frame-row-s">{{ t('c_personal.people_data') }}: {{ t('c_personal.people_secrets', { n: p.secrets }) }} · {{ t('c_personal.people_services', { n: p.services }) }}</span>
                        <span class="frame-row-s">{{ t('c_personal.people_seen') }}: {{ whenText(p.last_seen, t('c_personal.people_never'), locale) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <Btn v-if="p.can_verify" size="sm" variant="primary" :disabled="verifying" @click="verifyPerson(p)"><Icon name="shield" size="sm" />{{ t('c_boxpages.pp_verify_button') }}</Btn>
                        <Btn v-if="p.can_set_operator && !p.operator" size="sm" variant="secondary" :disabled="setting" @click="setOperator(p, true)"><Icon name="key" size="sm" />{{ t('c_boxpages.pp_op_give') }}</Btn>
                        <Btn v-if="p.can_set_operator && p.operator" size="sm" variant="secondary" :disabled="setting" @click="setOperator(p, false)">{{ t('c_boxpages.pp_op_take') }}</Btn>
                        <Btn size="sm" variant="secondary" :disabled="busy" @click="resetLink(p, false)">{{ t('c_personal.people_reset') }}</Btn>
                        <Btn v-if="p.two_factor" size="sm" variant="secondary" :disabled="busy" @click="resetLink(p, true)">{{ t('c_personal.people_reset_2fa') }}</Btn>
                    </span>
                </li>
            </ul>
            <div v-if="page > 1 || more" class="wz-actions">
                <Btn v-if="page > 1" variant="secondary" @click="go(page - 1)"><Icon name="chevron-left" size="sm" />{{ t('c_personal.people_prev') }}</Btn>
                <span class="wz-grow"></span>
                <Btn v-if="more" variant="secondary" @click="go(page + 1)">{{ t('c_personal.people_next') }}<Icon name="chevron-right" size="sm" /></Btn>
            </div>
        </FrameCard>
        <GuestCallsOwnerPanel />
    </NodeFrame>
</template>
