<script setup>
/**
 * The household page. A household is private: its members, and the calendars, task lists and notes
 * they share. The head invites people and sets each person's role. Everyone sees who is in it.
 * The head also sets how the household decides, names who takes over as head, and can register
 * the household with a community, which makes it a formal organization there.
 *
 * Lane R2: one row of tabs splits the page into People, Shared, Rooms, Rules and More. The tab is kept
 * in the address after # so a link (the Rooms card of the Household home) opens the right one.
 */
import { computed, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
// Lane R2: the page sits in the one frame. Its head, cards and rows are the frame's own.
import '../../../css/cga/household.css';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import HhStatus from '@/Components/Household/HhStatus.vue';
import { initialsOf } from '@/lib/spaces.js';
import HouseholdFiles from '@/Components/Household/HouseholdFiles.vue';
import HouseholdKit from '@/Components/Household/HouseholdKit.vue'; // household-kit lane
import HouseholdAges from '@/Components/Household/HouseholdAges.vue'; // powers-age lane (W-0716)
import HouseholdAcross from '@/Components/Household/HouseholdAcross.vue'; // household-two-box lane
import HouseholdRooms from '@/Components/HomeRooms/HouseholdRooms.vue'; // room-behaviour lane
import SupportHandles from '@/Components/Payments/SupportHandles.vue'; // lane pay-connections (W-0750)
import HouseholdRules from '@/Components/Household/HouseholdRules.vue'; // household-rules lane (W-0719)
import GroupContactLink from '@/Components/Personal/GroupContactLink.vue'; // lane place-links: the household's contact list
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import { wordLabel } from '@/lib/relationshipWords'; // relationship-roles lane (W-0492)
// Lane address (W-0777): the household link as a QR code, and a note on which address the link uses.
import QrCode from '@/Components/Sharing/QrCode.vue';
// Lane connect (W-0778, S2.2): the box owner chooses who may make an account on this box.
import RegistrationChoice from '@/Components/Setup/RegistrationChoice.vue';
// Lane body-homes (W-0624): the menu opens this page with ?id= of one household. The page is then the home of
// that household: only that household, with its coming events, open tasks and notes added.
import { usePage } from '@inertiajs/vue3';
import BodyAgenda from '@/Components/Bodies/BodyAgenda.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue'; // lane GF5-C: the invite-household guide while the head lives alone
import { pageHref } from '@/registry/surfaces.js';
import { listText } from '@/lib/listText.js';
const bodyPage = usePage();
const focusId = new URLSearchParams(String(bodyPage.url || '').split('?')[1] || '').get('id');
const allHouseholdsHref = pageHref('household');
const shownHouseholds = () => (focusId ? (state.value.households || []).filter(h => h.id === focusId) : state.value.households);

const props = defineProps({ home_id: String, households: Array, invitations: Array, rules: Array, relationships: Array, home_choice: { type: Object, default: null },
    // Lane people (W-0789): the box owner offers a person record to an account. The person accepts on /household.
    box_owner: { type: Boolean, default: false },
    // Lane connect (W-0778, S2.2): { mode, source, modes } for the box owner, else null.
    registration: { type: Object, default: null } });
const { t, te } = useI18n(); // relationship-roles lane (W-0492): te reads whether a word has a label
// Lane address (W-0777): the note code the server sends beside a link, as a text key. Empty when no note.
const boxAddressNoteKey = n => (n === 'lan' ? 'c_boxaddress.note_lan' : n === 'localhost_only' ? 'c_boxaddress.note_localhost_only' : '');
const localeFmt = useLocaleFormat();
const state = ref({ households: props.households, invitations: props.invitations, rules: props.rules, home_choice: props.home_choice });
const busy = ref(false), error = ref(''), notice = ref('');
const choice = ref(null); // household-rules lane (W-0719): the rule an act asked the household to choose first
const invite = ref({}); // household id -> { email, role, relationship }
const space = ref({}); // household id -> { kind, name }
const newName = ref('');
const ROLES = ['adult', 'child', 'guest'];
// household-kit lane: the household preset decides who invites, removes and changes roles. The head always sees the controls.
const mayAct = h => h.my_role === 'head' || !!(h.kit && h.kit.may_act);
// relationship-roles lane (W-0492): a head sets the relationship word. Under "adults together" an adult proposes it.
const mayName = h => h.my_role === 'head' || h.decision_rule === 'adults_together';
const inviteOf = id => (invite.value[id] ??= { email: '', role: 'adult', relationship: '', minor: false });
const spaceOf = id => (space.value[id] ??= { kind: 'calendar', name: '' });

async function call(path, method, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/household${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) {
            if (j.state) state.value = j.state;
            // household-rules lane (W-0719): the act asked the household to choose a rule first. The answer goes with the same act again.
            if (j.choose) choice.value = { ...j.choose, retry: c => call(path, method, { ...(data || {}), hrl_choice: c }, done) };
            throw new Error(j.message || t('c_personal.failed'));
        }
        state.value = j;
        if (done) notice.value = done;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const sendInvite = h => call(`/${h.id}/invite`, 'POST', inviteOf(h.id), t('c_personal.hh_invited')).then(() => { if (!error.value) invite.value[h.id] = { email: '', role: 'adult', relationship: '', minor: false }; });
const addSpace = h => call(`/${h.id}/spaces`, 'POST', spaceOf(h.id), t('c_personal.hh_space_added')).then(() => { if (!error.value) space.value[h.id].name = ''; });
// Relationship roles, the under-18 mark, and invite links for people who have no account yet.
const RELATIONSHIPS = props.relationships || [];
const relName = r => wordLabel(t, te, r); // relationship-roles lane (W-0492): a word a person added shows as written.
// The child role means under 18 and the adult role means an adult. Any other role keeps the mark.
const minorFor = (m, role) => (role === 'child' ? true : role === 'adult' ? false : m.is_minor);
const setRole = (h, m, role) => call(`/${h.id}/members/${m.user_id}`, 'POST', { role, relationship: m.relationship, minor: minorFor(m, role) });
const setRelationship = (h, m, relationship) => call(`/${h.id}/members/${m.user_id}`, 'POST', { role: m.role, relationship: relationship || null, minor: m.is_minor }, t('c_personal.hro_saved'));
const setMinor = (h, m, minor) => call(`/${h.id}/members/${m.user_id}`, 'POST', { role: m.role, relationship: m.relationship, minor }, t('c_personal.hro_saved'));
const link = ref({}); // household id -> { name, email, role, relationship, minor }
const blankLink = () => ({ name: '', email: '', role: 'adult', relationship: '', minor: false });
const linkOf = id => (link.value[id] ??= blankLink());
const makeLink = h => call(`/${h.id}/links`, 'POST', linkOf(h.id), t('c_personal.hro_link_made')).then(() => { if (!error.value) link.value[h.id] = blankLink(); });
const cancelLink = (h, l) => call(`/${h.id}/links/${l.id}`, 'DELETE', null, t('c_personal.hro_link_cancelled'));
const copied = ref('');
async function copyLink(l) {
    try { await navigator.clipboard.writeText(l.url); copied.value = l.id; } catch { copied.value = ''; }
}
const day = iso => { const d = new Date(iso); return Number.isNaN(d.getTime()) ? '' : localeFmt.date(d); };
const remove = (h, m) => call(`/${h.id}/members/${m.user_id}`, 'DELETE');
const respond = (i, accept) => call(`/${i.id}/respond`, 'POST', { accept });
// The communities the head belongs to. They load when the head opens the registration form.
const places = ref(null);
const place = ref({}); // household id -> community id
async function loadPlaces() {
    if (places.value) return;
    try {
        const r = await csrfFetch('/household/places', { headers: { Accept: 'application/json' } });
        places.value = r.ok ? (await r.json()).data : [];
    } catch { places.value = []; }
}
const adults = h => h.members.filter(m => m.status === 'active' && m.role === 'adult');
const nextHead = h => h.members.find(m => m.user_id === h.successor_user_id);
const setRule = (h, rule) => call(`/${h.id}/rule`, 'POST', { rule }, t('c_personal.hhr_rule_saved'));
const setNext = (h, user_id) => call(`/${h.id}/successor`, 'POST', { user_id: user_id || null }, t('c_personal.hhr_next_saved'));
const register = h => call(`/${h.id}/register`, 'POST', { jurisdiction_id: place.value[h.id] }, t('c_personal.hhr_reg_done'));
const withdraw = h => call(`/${h.id}/register`, 'DELETE', null, t('c_personal.hhr_reg_withdrawn'));
const create = () => call('', 'POST', { name: newName.value }).then(() => { if (!error.value) newName.value = ''; });
// household-of-one lane (W-0491): after joining another household the person keeps or leaves their household of one.
const keepHome = () => call('/home/keep', 'POST', null, t('c_personal.hoo_kept'));
const leaveHome = () => call('/home/leave', 'POST', null, t('c_personal.hoo_left'));
const joinedNames = c => listText((c.joined || []).map(j => j.name));

// Lane people (W-0789): a person with no email, added by name. The head passes a claim link on later.
const person = ref({}); // household id -> { name, role, relationship }
const personOf = id => (person.value[id] ??= { name: '', role: 'child', relationship: '' });
const addPerson = h => call(`/${h.id}/people`, 'POST', personOf(h.id), t('c_setuppeople.hp_added')).then(() => { if (!error.value) person.value[h.id] = { name: '', role: 'child', relationship: '' }; });
const removePerson = (h, p) => call(`/${h.id}/people/${p.id}`, 'DELETE', null, t('c_setuppeople.hp_removed'));
const claim = ref(null); // the claim link the server gave once: { record_id, url, note, days }
async function makeClaimLink(h, p) {
    claim.value = null;
    await call(`/${h.id}/people/${p.id}/link`, 'POST', null, null);
    if (!error.value && state.value.claim) {
        claim.value = state.value.claim;
        notice.value = t('c_setuppeople.hp_link_made', { days: claim.value.days });
    }
}
const ownerEmail = ref({}); // record id -> email
const ownerClaim = (h, p) => call(`/${h.id}/people/${p.id}/claim`, 'POST', { email: ownerEmail.value[p.id] || '' }, t('c_setuppeople.hp_owner_done'));
const PERSON_ROLES = ['child', 'adult', 'guest'];
// Lane people (W-0778, S9.5): the head switches a setup step on for the children of the household.
const stepName = id => (te(`c_setuppeople.hp_step_${id.replace('.', '_')}`) ? t(`c_setuppeople.hp_step_${id.replace('.', '_')}`) : id);
const setShown = (h, step, shown) => call(`/${h.id}/setup-shown`, 'POST', { step, shown }, t('c_setuppeople.hp_shown_saved'));

// Lane R2: the tabs of the page. The address after # names one; People is the first.
const TABS = ['people', 'shared', 'rooms', 'rules', 'more'];
const tab = ref('people');
function pickTab(name) {
    tab.value = TABS.includes(name) ? name : 'people';
    if (typeof window !== 'undefined' && window.history?.replaceState) window.history.replaceState(window.history.state, '', `#${tab.value}`);
}
onMounted(() => { const h = (window.location.hash || '').slice(1); if (TABS.includes(h)) tab.value = h; });
const waiting = computed(() => (state.value.invitations || []).length + (state.value.home_choice && !focusId ? 1 : 0));
const memberLine = m => [t(`c_personal.hh_role_${m.role}`), m.relationship ? relName(m.relationship) : '', m.is_minor ? t('c_personal.hro_minor') : ''].filter(Boolean).join(' · ');
const many = () => (shownHouseholds() || []).length > 1;
</script>

<template>
    <div class="frame-page hh-page">
        <SpaceHead space="household" :title="t('c_personal.set_nav_household')" :intro="t('c_personal.hh_intro')" />
        <HhStatus :notice="notice" :error="error" />

        <!-- Invitations and the household-of-one choice wait for an answer, so they come before the tabs. -->
        <div v-if="waiting" class="frame-grid">
            <FrameCard v-for="i in state.invitations" :key="i.id" :title="t('c_personal.hh_invitation', { name: i.name })">
                <p>{{ t('c_personal.hh_invitation_body', { by: i.by, role: t(`c_personal.hh_role_${i.role}`) }) }}</p>
                <div class="hh-actions">
                    <Btn variant="primary" :disabled="busy" @click="respond(i, true)">{{ t('c_personal.hh_join') }}</Btn>
                    <Btn variant="secondary" :disabled="busy" @click="respond(i, false)">{{ t('c_personal.hh_decline') }}</Btn>
                </div>
            </FrameCard>
            <!-- household-of-one lane (W-0491): keep or leave the household of one after joining another household. -->
            <FrameCard v-if="state.home_choice && !focusId" :title="t('c_personal.hoo_choice_title')">
                <p>{{ t('c_personal.hoo_choice_body', { names: joinedNames(state.home_choice), home: state.home_choice.home_name }) }}</p>
                <p class="hh-note">{{ t('c_personal.hoo_choice_note', { name: state.home_choice.joined[0].name }) }}</p>
                <div class="hh-actions">
                    <Btn variant="primary" :disabled="busy" @click="keepHome">{{ t('c_personal.hoo_keep') }}</Btn>
                    <Btn variant="secondary" :disabled="busy" @click="leaveHome">{{ t('c_personal.hoo_leave') }}</Btn>
                </div>
            </FrameCard>
        </div>

        <!-- Lane body-homes (W-0624): the home of one household, opened from the menu. -->
        <p v-if="focusId" class="hh-actions">
            <span v-if="!shownHouseholds().length" class="hh-note">{{ t('c_personal.bhm_not_yours') }}</span>
            <Link :href="allHouseholdsHref">{{ t('c_personal.bhm_all_households') }}</Link>
        </p>

        <nav :aria-label="t('c_hhpages.tabs_label')">
            <ul class="hh-tabs">
                <li v-for="name in TABS" :key="name">
                    <a :href="`#${name}`" class="hh-tab" :aria-current="tab === name ? 'true' : undefined" @click.prevent="pickTab(name)">{{ t(`c_hhpages.tab_${name}`) }}</a>
                </li>
            </ul>
        </nav>

        <!-- ============ People ============ -->
        <div v-show="tab === 'people'" id="people" class="hh-cards">
            <FrameCard v-for="h in shownHouseholds()" :key="h.id" :title="many() ? h.name : t('c_personal.hh_people')">
                <p class="hh-actions">
                    <span class="frame-chip frame-chip--muted"><Icon name="users" size="sm" />{{ h.just_you ? t('c_personal.hoo_just_you') : t(`c_personal.hh_role_${h.my_role}`) }}</span>
                    <span v-if="!many()" class="hh-note">{{ h.name }}</span>
                </p>
                <ul class="frame-list">
                    <li v-for="m in h.members" :key="m.user_id" class="frame-row">
                        <span class="avatar" aria-hidden="true">{{ initialsOf(m.name) }}</span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ m.name }}<template v-if="m.me"> ({{ t('c_personal.hh_you') }})</template></span>
                            <span class="frame-row-s">{{ memberLine(m) }}</span>
                        </span>
                        <span v-if="m.status === 'invited'" class="frame-chip frame-chip--info"><Icon name="clock" size="sm" />{{ t('c_personal.hh_waiting') }}</span>
                        <span class="frame-row-end">
                            <template v-if="mayAct(h) && m.status === 'active' && m.role !== 'head'">
                                <select class="select" :value="m.relationship || ''" :disabled="busy || !mayName(h)" :aria-label="t('c_personal.hro_rel_of', { name: m.name })" @change="setRelationship(h, m, $event.target.value)">
                                    <option value="">{{ t('c_personal.hro_rel_none') }}</option>
                                    <option v-if="m.relationship && !RELATIONSHIPS.includes(m.relationship)" :value="m.relationship">{{ m.relationship }}</option>
                                    <option v-for="r in RELATIONSHIPS" :key="r" :value="r">{{ relName(r) }}</option>
                                </select>
                                <CheckboxField :model-value="m.is_minor" :disabled="busy" @change="setMinor(h, m, $event.target.checked)">{{ t('c_personal.hro_minor') }}</CheckboxField>
                            </template>
                            <select v-if="(h.my_role === 'head' || (mayAct(h) && m.role !== 'head')) && m.status === 'active'" class="select" :value="m.role" :disabled="busy" :aria-label="t('c_personal.hh_role_of', { name: m.name })" @change="setRole(h, m, $event.target.value)">
                                <option v-for="role in (h.my_role === 'head' ? ['head', ...ROLES] : ROLES)" :key="role" :value="role">{{ t(`c_personal.hh_role_${role}`) }}</option>
                            </select>
                            <Btn v-if="(h.my_role === 'head' && !m.me) || (mayAct(h) && !m.me && m.role !== 'head') || (m.me && h.members.length > 1)" variant="ghost" :disabled="busy" @click="remove(h, m)">{{ m.me ? t('c_personal.hh_leave') : t('c_personal.hh_remove') }}</Btn>
                        </span>
                    </li>
                </ul>

                <!-- Lane people (W-0778, S9.6): the household role guest reads as 'house guest'. -->
                <p v-if="h.my_role === 'guest'" class="hh-note">{{ t('c_setuppeople.house_guest_line', { name: h.name }) }}</p>

                <!-- Lane people (W-0789): people the head added by name, with no email and no sign-in. -->
                <template v-if="h.people && h.people.length">
                    <h3>{{ t('c_setuppeople.hp_title') }}</h3>
                    <p class="hh-note">{{ t('c_setuppeople.hp_rights') }}</p>
                    <ul class="frame-list">
                        <li v-for="p in h.people" :key="p.id" class="frame-row">
                            <span class="avatar" aria-hidden="true">{{ initialsOf(p.name) }}</span>
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ p.name }}</span>
                                <span class="frame-row-s">{{ t(`c_setuppeople.hp_role_${p.role}`) }}<template v-if="p.relationship"> · {{ relName(p.relationship) }}</template></span>
                            </span>
                            <span v-if="p.status === 'claimed'" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_setuppeople.hp_claimed', { name: p.claimed_name || '' }) }}</span>
                            <span v-else-if="p.status === 'offered'" class="frame-chip frame-chip--info"><Icon name="clock" size="sm" />{{ t('c_setuppeople.hp_offered', { name: p.claimed_name || '' }) }}</span>
                            <span v-else-if="p.has_link" class="frame-chip frame-chip--info"><Icon name="clock" size="sm" />{{ t('c_setuppeople.hp_link_open') }}</span>
                            <span v-if="p.status === 'unclaimed' && h.my_role === 'head'" class="frame-row-end">
                                <Btn variant="secondary" :disabled="busy" @click="makeClaimLink(h, p)">{{ t('c_setuppeople.hp_link_make') }}</Btn>
                                <Btn variant="ghost" :disabled="busy" @click="removePerson(h, p)">{{ t('c_setuppeople.hp_remove') }}</Btn>
                            </span>
                            <div v-if="p.status === 'unclaimed' && ((claim && claim.record_id === p.id) || (box_owner && h.my_role === 'head'))" class="hh-stack hh-full">
                                <template v-if="claim && claim.record_id === p.id">
                                    <Field :label="t('c_setuppeople.hp_link_label')"><template #control="{ id }"><input :id="id" type="text" readonly :value="claim.url" @focus="$event.target.select()" class="field-input"></template></Field>
                                    <p v-if="boxAddressNoteKey(claim.note)" class="hh-note">{{ t(boxAddressNoteKey(claim.note)) }}</p>
                                    <details class="hh-more">
                                        <summary>{{ t('c_boxaddress.qr_summary') }}</summary>
                                        <QrCode :value="claim.url" :show-text="false" :label="t('c_setuppeople.hp_link_qr')" />
                                    </details>
                                </template>
                                <form v-if="box_owner && h.my_role === 'head'" class="hh-form" @submit.prevent="ownerClaim(h, p)">
                                    <Field :label="t('c_setuppeople.hp_owner_email')" :hint="t('c_setuppeople.hp_owner_note')"><template #control="{ id }"><input :id="id" v-model="ownerEmail[p.id]" type="email" required maxlength="255" autocomplete="off" class="field-input"></template></Field>
                                    <Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_setuppeople.hp_owner_claim') }}</Btn>
                                </form>
                            </div>
                        </li>
                    </ul>
                </template>

                <!-- Lane people (W-0778, S9.5): the setup steps kept from a child by default. The head switches each one on. -->
                <details v-if="h.my_role === 'head' && h.setup_switchable && h.setup_switchable.length" class="hh-more">
                    <summary>{{ t('c_setuppeople.hp_shown_title') }}</summary>
                    <p class="hh-note">{{ t('c_setuppeople.hp_shown_note') }}</p>
                    <CheckboxField v-for="step in h.setup_switchable" :key="step" :model-value="(h.setup_shown || []).includes(step)" :disabled="busy" @change="setShown(h, step, $event.target.checked)">{{ stepName(step) }}</CheckboxField>
                </details>
            </FrameCard>

            <!-- Adding people: three ways, each one opened on demand. -->
            <FrameCard v-for="h in shownHouseholds().filter(x => mayAct(x))" :key="`add-${h.id}`" :title="many() ? t('c_hhpages.hh_add_to', { name: h.name }) : t('c_hhpages.hh_add')">
                <details class="hh-more">
                    <summary><Icon name="plus" size="sm" />{{ t('c_personal.hh_invite') }}</summary>
                    <p class="hh-note">{{ t('c_personal.hh_invite_note') }}</p>
                    <form class="hh-form" @submit.prevent="sendInvite(h)">
                        <Field :label="t('c_personal.hh_email')"><template #control="{ id }"><input :id="id" v-model="inviteOf(h.id).email" type="email" required maxlength="255" autocomplete="off" class="field-input"></template></Field>
                        <Field :label="t('c_personal.hh_role')"><template #control="{ id }">
                            <select :id="id" v-model="inviteOf(h.id).role" class="select"><option v-for="role in ROLES" :key="role" :value="role">{{ t(`c_personal.hh_role_${role}`) }} · {{ t(`c_personal.hh_role_${role}_does`) }}</option></select>
                        </template></Field>
                        <Field :label="t('c_personal.hh_relationship')"><template #control="{ id }">
                            <select :id="id" v-model="inviteOf(h.id).relationship" class="select" :disabled="!mayName(h)"><option value="">{{ t('c_personal.hro_rel_none') }}</option><option v-for="r in RELATIONSHIPS" :key="r" :value="r">{{ relName(r) }}</option></select>
                        </template></Field>
                        <CheckboxField v-model="inviteOf(h.id).minor" class="hh-wide">{{ t('c_personal.hro_minor') }}</CheckboxField>
                        <Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.hh_send_invite') }}</Btn>
                    </form>
                </details>

                <FlowLaunchCards v-if="h.just_you && h.my_role === 'head'" surface="household.invite" />
                <details class="hh-more" :open="!!(h.link_invites && h.link_invites.length)">
                    <summary><Icon name="plus" size="sm" />{{ t('c_personal.hro_link_title') }}</summary>
                    <p class="hh-note">{{ t('c_personal.hro_link_note') }}</p>
                    <form class="hh-form" @submit.prevent="makeLink(h)">
                        <Field :label="t('c_personal.hro_link_name')"><template #control="{ id }"><input :id="id" v-model="linkOf(h.id).name" required maxlength="120" autocomplete="off" class="field-input"></template></Field>
                        <Field :label="t('c_personal.hh_email')"><template #control="{ id }"><input :id="id" v-model="linkOf(h.id).email" type="email" required maxlength="255" autocomplete="off" class="field-input"></template></Field>
                        <Field :label="t('c_personal.hh_role')"><template #control="{ id }">
                            <select :id="id" v-model="linkOf(h.id).role" class="select"><option v-for="role in ROLES" :key="role" :value="role">{{ t(`c_personal.hh_role_${role}`) }} · {{ t(`c_personal.hh_role_${role}_does`) }}</option></select>
                        </template></Field>
                        <Field :label="t('c_personal.hh_relationship')"><template #control="{ id }">
                            <select :id="id" v-model="linkOf(h.id).relationship" class="select" :disabled="!mayName(h)"><option value="">{{ t('c_personal.hro_rel_none') }}</option><option v-for="r in RELATIONSHIPS" :key="r" :value="r">{{ relName(r) }}</option></select>
                        </template></Field>
                        <div class="hh-wide">
                            <CheckboxField v-model="linkOf(h.id).minor">{{ t('c_personal.hro_minor') }}</CheckboxField>
                            <p class="hh-note">{{ t('c_personal.hro_minor_note') }}</p>
                        </div>
                        <Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.hro_link_make') }}</Btn>
                    </form>
                    <ul v-if="h.link_invites && h.link_invites.length" class="frame-list">
                        <li v-for="l in h.link_invites" :key="l.id" class="frame-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ l.name }}</span>
                                <span class="frame-row-s">{{ l.email }} · {{ t(`c_personal.hh_role_${l.role}`) }}<template v-if="l.relationship"> · {{ relName(l.relationship) }}</template><template v-if="l.is_minor"> · {{ t('c_personal.hro_minor') }}</template></span>
                                <span class="frame-row-s">{{ t('c_personal.hro_link_until', { date: day(l.expires_at) }) }}</span>
                            </span>
                            <span class="frame-row-end">
                                <Btn variant="secondary" @click="copyLink(l)"><Icon :name="copied === l.id ? 'check' : 'copy'" size="sm" />{{ copied === l.id ? t('c_personal.hro_link_copied') : t('c_personal.hro_link_copy') }}</Btn>
                                <Btn variant="ghost" :disabled="busy" @click="cancelLink(h, l)">{{ t('c_personal.hro_link_cancel') }}</Btn>
                            </span>
                            <div class="hh-stack hh-full">
                                <Field :label="t('c_personal.hro_link_label')"><template #control="{ id }"><input :id="id" type="text" readonly :value="l.url" @focus="$event.target.select()" class="field-input"></template></Field>
                                <p v-if="boxAddressNoteKey(l.note)" class="hh-note">{{ t(boxAddressNoteKey(l.note)) }}</p>
                                <details class="hh-more">
                                    <summary>{{ t('c_boxaddress.qr_summary') }}</summary>
                                    <QrCode :value="l.url" :ends-at="l.expires_at" :show-text="false" :label="t('c_boxaddress.qr_label')" />
                                </details>
                            </div>
                        </li>
                    </ul>
                </details>

                <details v-if="h.my_role === 'head' && h.people" class="hh-more">
                    <summary><Icon name="plus" size="sm" />{{ t('c_hhpages.hh_add_by_name') }}</summary>
                    <p class="hh-note">{{ t('c_setuppeople.hp_note') }}</p>
                    <form class="hh-form" @submit.prevent="addPerson(h)">
                        <Field :label="t('c_setuppeople.hp_name')"><template #control="{ id }"><input :id="id" v-model="personOf(h.id).name" required maxlength="120" autocomplete="off" class="field-input"></template></Field>
                        <Field :label="t('c_personal.hh_role')"><template #control="{ id }">
                            <select :id="id" v-model="personOf(h.id).role" class="select"><option v-for="role in PERSON_ROLES" :key="role" :value="role">{{ t(`c_setuppeople.hp_role_${role}`) }}</option></select>
                        </template></Field>
                        <Field :label="t('c_personal.hh_relationship')"><template #control="{ id }">
                            <select :id="id" v-model="personOf(h.id).relationship" class="select"><option value="">{{ t('c_personal.hro_rel_none') }}</option><option v-for="r in RELATIONSHIPS" :key="r" :value="r">{{ relName(r) }}</option></select>
                        </template></Field>
                        <Btn variant="primary" type="submit" :disabled="busy">{{ t('c_setuppeople.hp_add') }}</Btn>
                    </form>
                </details>
            </FrameCard>
        </div>

        <!-- ============ Shared ============ -->
        <div v-show="tab === 'shared'" id="shared" class="hh-cards">
            <FrameCard v-for="h in shownHouseholds()" :key="h.id" :title="many() ? t('c_hhpages.hh_shared_of', { name: h.name }) : t('c_personal.hh_shared_title')">
                <p class="hh-note">{{ t('c_personal.hh_shared_note') }}</p>
                <ul v-if="h.calendars.length || h.task_lists.length || h.notes" class="frame-list">
                    <li v-for="c in h.calendars" :key="c.id"><Link href="/workspace/calendar" class="frame-row"><span class="hh-lead" aria-hidden="true"><Icon name="clock" /></span><span class="frame-row-main"><span class="frame-row-t">{{ c.name }}</span><span class="frame-row-s">{{ t('c_personal.hh_kind_calendar') }}</span></span><Icon name="chevron-right" /></Link></li>
                    <li v-for="p in h.task_lists" :key="p.id"><Link href="/workspace/tasks" class="frame-row"><span class="hh-lead" aria-hidden="true"><Icon name="list-checks" /></span><span class="frame-row-main"><span class="frame-row-t">{{ p.name }}</span><span class="frame-row-s">{{ t('c_personal.hh_kind_tasks') }}</span></span><Icon name="chevron-right" /></Link></li>
                    <li v-if="h.notes"><Link href="/workspace/notes" class="frame-row"><span class="hh-lead" aria-hidden="true"><Icon name="file-text" /></span><span class="frame-row-main"><span class="frame-row-t">{{ t('c_personal.hh_notes_count', { n: h.notes }) }}</span></span><Icon name="chevron-right" /></Link></li>
                </ul>
                <EmptyState v-else icon="list-checks" :title="t('c_personal.hh_nothing_shared')" :body="h.my_role !== 'guest' ? t('c_hhpages.hh_shared_none_body') : ''" />
                <form v-if="h.my_role !== 'guest'" class="hh-form" @submit.prevent="addSpace(h)">
                    <Field :label="t('c_personal.hh_add_space')"><template #control="{ id }">
                        <select :id="id" v-model="spaceOf(h.id).kind" class="select"><option value="calendar">{{ t('c_personal.hh_kind_calendar') }}</option><option value="tasks">{{ t('c_personal.hh_kind_tasks') }}</option></select>
                    </template></Field>
                    <Field :label="t('c_personal.hh_space_name')"><template #control="{ id }"><input :id="id" v-model="spaceOf(h.id).name" required maxlength="80" class="field-input"></template></Field>
                    <Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.hh_add') }}</Btn>
                </form>
                <HouseholdFiles :household-id="h.id" />
                <!-- Lane place-links: the household's contact list, for its members. -->
                <GroupContactLink type="household" :id="h.id" />
            </FrameCard>
        </div>

        <!-- ============ Rooms ============ -->
        <!-- room-behaviour lane (W-0560, W-0562, W-0563): rooms with their screens, microphones, speakers and rules. -->
        <div v-show="tab === 'rooms'" id="rooms" class="hh-cards">
            <HouseholdRooms />
        </div>

        <!-- ============ Rules ============ -->
        <div v-show="tab === 'rules'" id="rules" class="hh-cards">
            <FrameCard v-for="h in shownHouseholds()" :key="h.id" :title="many() ? h.name : t('c_hhpages.tab_rules')">
                <BodyAgenda v-if="focusId" :src="`/household/${h.id}/home`" />
                <!-- Lane org-proceedings (W-0699): the household's motions, meetings and internal disputes. -->
                <p><Link :href="`/household/${h.id}/proceedings`" class="btn btn--secondary btn--sm">{{ t('c_personal.opr_link') }}</Link>
                    <Link :href="`/workspace/jarvis?owner_kind=household&owner_id=${h.id}`" class="btn btn--secondary btn--sm">{{ t('c_assistants.title') }}</Link></p>

                <!-- household-rules lane (W-0719): with per-setting rules the household chooses one or two people for each setting. Without them the preset shows as before. -->
                <!-- household-of-one lane (W-0491): with one adult nothing is asked. The choice comes when a second adult joins. -->
                <template v-if="h.one_adult">
                    <template v-if="h.my_role === 'head' || h.my_role === 'adult'">
                        <h3>{{ t('c_personal.hoo_decides_title') }}</h3>
                        <p class="hh-note">{{ t('c_personal.hoo_decides_note') }}</p>
                    </template>
                </template>
                <HouseholdRules v-else-if="h.rules && h.rules.on" :household="h" :choice="choice && choice.household_id === h.id ? choice : null" @changed="v => (state = v)" @chosen="choice = null" />
                <template v-else>
                    <h3>{{ t('c_personal.hhr_rule_title') }}</h3>
                    <p class="hh-note">{{ t('c_personal.hhr_rule_note') }}</p>
                    <Field v-if="h.my_role === 'head'" :label="t('c_personal.hhr_rule_label')"><template #control="{ id }">
                        <select :id="id" :value="h.decision_rule" :disabled="busy" @change="setRule(h, $event.target.value)" class="select">
                            <option v-for="rule in state.rules" :key="rule" :value="rule">{{ t(`c_personal.hhr_rule_${rule}`) }}</option>
                        </select>
                    </template></Field>
                    <p><strong v-if="h.my_role !== 'head'">{{ t(`c_personal.hhr_rule_${h.decision_rule}`) }}. </strong>{{ t(`c_personal.hhr_rule_${h.decision_rule}_does`) }}</p>
                </template>

                <!-- household-of-one lane (W-0491): no successor is asked for while the household has one adult. -->
                <template v-if="!h.one_adult">
                    <h3>{{ t('c_personal.hhr_next_title') }}</h3>
                    <p class="hh-note">{{ t('c_personal.hhr_next_note') }}</p>
                    <template v-if="h.my_role === 'head'">
                        <Field v-if="adults(h).length" :label="t('c_personal.hhr_next_label')"><template #control="{ id }">
                            <select :id="id" :value="h.successor_user_id || ''" :disabled="busy" @change="setNext(h, $event.target.value)" class="select">
                                <option value="">{{ t('c_personal.hhr_next_none') }}</option>
                                <option v-for="m in adults(h)" :key="m.user_id" :value="m.user_id">{{ m.name }}</option>
                            </select>
                        </template></Field>
                        <p v-else class="hh-note">{{ t('c_personal.hhr_next_no_adults') }}</p>
                    </template>
                    <p v-else>{{ nextHead(h) ? t('c_personal.hhr_next_is', { name: nextHead(h).name }) : t('c_personal.hhr_next_none') }}</p>
                </template>

                <!-- powers-age lane (W-0716): birth dates and the minor mark from the age of majority. -->
                <HouseholdAges :household-id="h.id" @state="state = $event" />
                <!-- household-kit lane: proposals, succession triggers and the organization toolkit. -->
                <HouseholdKit :household="h" @changed="v => (state = v)" />

                <h3>{{ t('c_personal.hhr_reg_title') }}</h3>
                <template v-if="h.registration">
                    <p>{{ h.registration.community ? t('c_personal.hhr_reg_is', { community: h.registration.community }) : t('c_personal.hhr_reg_is_plain') }}
                        <Link :href="`/organizations/${h.registration.organization_id}`">{{ t('c_personal.hhr_reg_open') }}</Link></p>
                    <template v-if="h.my_role === 'head'">
                        <p class="hh-note">{{ t('c_personal.hhr_reg_withdraw_note') }}</p>
                        <Btn variant="secondary" :disabled="busy" @click="withdraw(h)">{{ t('c_personal.hhr_reg_withdraw') }}</Btn>
                    </template>
                </template>
                <template v-else>
                    <p>{{ t('c_personal.hhr_reg_private') }}</p>
                    <details v-if="h.my_role === 'head'" class="hh-more" @toggle="loadPlaces">
                        <summary>{{ t('c_personal.hhr_reg_button') }}</summary>
                        <p class="hh-note">{{ t('c_personal.hhr_reg_note') }}</p>
                        <p v-if="places && !places.length" class="hh-note">{{ t('c_personal.hhr_reg_no_places') }}</p>
                        <form v-else-if="places" class="hh-form" @submit.prevent="register(h)">
                            <Field :label="t('c_personal.hhr_reg_place')"><template #control="{ id }">
                                <select :id="id" v-model="place[h.id]" required class="select">
                                    <option value="" disabled>{{ t('c_personal.hhr_reg_choose') }}</option>
                                    <option v-for="p in places" :key="p.id" :value="p.id">{{ p.name }}</option>
                                </select>
                            </template></Field>
                            <Btn variant="primary" type="submit" :disabled="busy || !place[h.id]">{{ t('c_personal.hhr_reg_button') }}</Btn>
                        </form>
                    </details>
                </template>
            </FrameCard>
        </div>

        <!-- ============ More ============ -->
        <div v-show="tab === 'more'" id="more" class="hh-cards">
            <!-- Lane pay-connections (W-0750): the household's payment handles its members may see. -->
            <FrameCard v-for="h in shownHouseholds()" :key="h.id" :title="many() ? t('c_hhpages.hh_support_of', { name: h.name }) : t('c_hhpages.hh_support')">
                <SupportHandles :owner-type="'household'" :owner-id="h.id" />
            </FrameCard>
            <!-- household-two-box lane (W-0618): proposals from households on other nodes, and members who live on other nodes. -->
            <HouseholdAcross :households="state.households" />
            <!-- Lane connect (W-0778, S2.2): who may make an account on this box. The box owner only. -->
            <RegistrationChoice v-if="box_owner && registration && !focusId" :registration="registration" />
            <FrameCard :title="t('c_personal.hh_another')">
                <p class="hh-note">{{ t('c_personal.hh_another_note') }}</p>
                <form class="hh-form" @submit.prevent="create">
                    <Field :label="t('c_personal.hh_name')"><template #control="{ id }"><input :id="id" v-model="newName" required maxlength="120" class="field-input"></template></Field>
                    <Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.hh_create') }}</Btn>
                </form>
            </FrameCard>
        </div>
    </div>
</template>
