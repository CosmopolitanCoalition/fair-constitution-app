<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Social/PersonProfile — THE public person profile, the ?who= page
 * (contract mockups/v3/assets/js/profile-v2.js, other-view; v3.2 ruling 0a
 * "one person = one profile").
 *
 * One person, any role: if they stand in a race a Candidacy tab appears
 * (the absorbed electoral/candidate-profile contract — statement, approval
 * meter + finalist line, stage strip, endorsement web, manage/withdraw
 * when self); if they hold a seat an Office tab appears. There is no
 * separate kind of profile for officials.
 *
 * Rails (held server-side; mirrored here): pseudonymity end-to-end — the
 * server never ships a legal name; achievements arrive as a LIST (PI-6 —
 * nothing here counts, ranks or percentages a person); follows are private
 * notes, never records.
 *
 * Shown in the one frame: the page head carries follow / message / edit, each tab panel is a set
 * of frame cards, every state is a chip with a word, and no form id or role code is shown.
 */
import { tail } from '@/lib/joinText.js';
import { computed, nextTick, ref, watch } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import { civicWords } from '@/Components/Community/civicWords.js';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Field from '@/Components/Ui/Field.vue';
import ThresholdMeter from '@/Components/Ui/ThresholdMeter.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { achievementTitle } from '@/lib/achievementTitle';
import HistoryPager from '@/Components/Ui/HistoryPager.vue';
import OfficeHistory from '@/Components/Social/OfficeHistory.vue';
import CandidacyEndorsements from '@/Components/Social/CandidacyEndorsements.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue'; // lane GF12: guided flows inside an organization
import SupportHandles from '@/Components/Payments/SupportHandles.vue'; // lane pay-connections (W-0750)
import MemberBadges from '@/Components/Organizations/MemberBadges.vue'; // Wave W (W-1097, W-1103): the account picture and the badges of the levels
import CivicEndorsementsGiven from '@/Components/Civic/CivicEndorsementsGiven.vue'; // lane civic-endorse (W-0700)

defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, required: true },
    tab: { type: String, default: 'overview' },
    tabs: { type: Array, default: () => ['overview', 'record'] },
    isSelf: { type: Boolean, default: false },
    canMessage: { type: Boolean, default: false },
    editable: { type: Object, default: null },
    person: { type: Object, required: true },
    follow: { type: Object, default: () => ({ canFollow: false, isFollowing: false }) },
    candidacies: { type: Array, default: () => [] },
    candidacyPanel: { type: Object, default: null },
    endorsementOrganizations: { type: Object, default: null },
    endorsementIndividuals: { type: Object, default: null },
    endorsementWeb: { type: Object, default: null },
    endorsementRequests: { type: Object, default: null },
    endorsementsGiven: { type: Object, default: null },
    offices: { type: Array, default: () => [] },
    record: { type: Object, default: () => ({ actions: [], associations: [], endorsementsGiven: [] }) },
    achievements: { type: Array, default: null },
    actionHistory: { type: Object, default: null },
    publications: { type: Object, default: null },
    officeHistory: { type: Object, default: null },
});

const { t } = useI18n({ useScope: 'global' });
const words = civicWords(t);
const page = usePage();
const flash = computed(() => page.props.flash?.status ?? null);
const errors = computed(() => page.props.errors ?? {});
const signedIn = computed(() => !!page.props.auth?.user);

const tabLabels = computed(() => ({
    overview: t('c_gap_civic_social.person_profile.tab_overview', 'Overview'),
    record: t('c_gap_civic_social.person_profile.tab_record', 'Record'),
    candidacy: t('c_gap_civic_social.person_profile.tab_candidacy', 'Candidacy'),
    office: t('c_gap_civic_social.person_profile.tab_office', 'Office'),
    achievements: t('c_gap_civic_social.person_profile.tab_achievements', 'Achievements'),
}));

/* ─────────────────────────────────────────────────────────────── tabs */

const validKeys = computed(() => props.tabs);
const activeTab = ref(validKeys.value.includes(props.tab) ? props.tab : 'overview');
const tablistEl = ref(null);
const tabBusy = ref(false);
const tabError = ref('');
const actions = computed(() => props.actionHistory?.rows ?? props.record.actions);
watch(() => props.tab, tab => { if (validKeys.value.includes(tab)) activeTab.value = tab; });

function selectTab(key, focus = false) {
    if (tabBusy.value) return;
    activeTab.value = key;
    const url = new URL(page.url || '/people', 'http://profile.invalid');
    url.searchParams.set('who', props.person.id);
    url.searchParams.set('tab', key);
    router.get(url.pathname + url.search, {}, {
        only: key === 'candidacy' ? ['tab', 'candidacyPanel', 'endorsementOrganizations', 'endorsementIndividuals', 'endorsementWeb', 'endorsementRequests'] : ['tab'],
        preserveState: true, preserveScroll: true,
        onStart: () => { tabBusy.value = true; tabError.value = ''; },
        onFinish: () => { tabBusy.value = false; },
        onError: errors => { tabError.value = Object.values(errors)[0] || t('c_gap_civic_social.person_profile.tab_load_error', 'This tab could not load. Select it again to retry.'); },
    });
    if (focus) {
        nextTick(() => tablistEl.value?.querySelector(`#ptab-${key}`)?.focus());
    }
}

function onTabKeydown(event) {
    if (!['ArrowRight', 'ArrowLeft', 'Home', 'End'].includes(event.key)) return;
    event.preventDefault();
    const keys = validKeys.value;
    let index = keys.indexOf(activeTab.value);
    if (event.key === 'ArrowRight') index = (index + 1) % keys.length;
    else if (event.key === 'ArrowLeft') index = (index + keys.length - 1) % keys.length;
    else if (event.key === 'Home') index = 0;
    else index = keys.length - 1;
    selectTab(keys[index], true);
}

/* ─────────────────────────────────────────────────────── follow / message */

const followBusy = ref(false);

function toggleFollow() {
    if (followBusy.value) return;
    followBusy.value = true;
    const opts = { preserveScroll: true, onFinish: () => (followBusy.value = false) };
    if (props.follow.isFollowing) router.delete(`/people/${props.person.id}/follow`, opts);
    else router.post(`/people/${props.person.id}/follow`, {}, opts);
}

const messageBusy = ref(false);

/* Open (or reopen) a direct message — a 2-person private room. The server
 * finds an existing DM or makes one, then lands us in it. */
function messagePerson() {
    if (messageBusy.value) return;
    messageBusy.value = true;
    router.post(`/people/${props.person.id}/message`, {}, {
        onFinish: () => (messageBusy.value = false),
    });
}

/* ─────────────────────────────────────────── self-edit door (F-IND-002) */

const editing = ref(false);
const profileForm = useForm({
    display_name: props.editable?.display_name ?? '',
    handle: props.editable?.handle ?? '',
    bio: props.editable?.bio ?? '',
    visibility: props.editable?.visibility ?? 'public',
});

function saveProfile() {
    profileForm.post('/people/profile', {
        preserveScroll: true,
        onSuccess: () => (editing.value = false),
    });
}

/* ───────────────────────────────── candidacy panel (the absorbed page) */

const cand = computed(() => props.candidacyPanel?.candidacy ?? null);
const standing = computed(() => props.candidacyPanel?.standing ?? null);
const race = computed(() => cand.value?.race ?? null);
const isOwner = computed(() => !!props.candidacyPanel?.isOwner);
const givenEndorsements = computed(() => props.endorsementsGiven?.rows ?? props.record.endorsementsGiven);

const fmtDate = iso => {
    if (!iso) return noneWord();
    // A civil calendar date has no UTC offset and must not move to the preceding day.
    const date = /^\d{4}-\d{2}-\d{2}$/.test(iso) ? new Date(...iso.split('-').map((n, i) => Number(n) - (i === 1 ? 1 : 0))) : new Date(iso);
    return localeFmt.date(date);
};


/* An endorsement request's state in words (granted, declined, pending), with its chip tone. */
const REQUEST_WORD = {
    granted: () => t('c_civic_frame.rb_pp_req_granted'),
    declined: () => t('c_civic_frame.rb_pp_req_declined'),
    pending: () => t('c_civic_frame.rb_pp_req_pending'),
};
const requestWord = (s) => (REQUEST_WORD[s] ? REQUEST_WORD[s]() : t('c_civic_frame.stage_unknown'));
const requestTone = (s) => (s === 'granted' ? 'ok' : s === 'declined' ? 'bad' : 'info');

/* The profile visibility in words. */
const VISIBILITY_WORD = {
    public: () => t('c_gap_civic_social.person_profile.visibility_public', 'Public'),
    jurisdiction: () => t('c_gap_civic_social.person_profile.visibility_jurisdiction', 'Your jurisdiction only'),
    private: () => t('c_gap_civic_social.person_profile.visibility_private', 'Private'),
};
const visibilityWord = (v) => (VISIBILITY_WORD[v] ? VISIBILITY_WORD[v]() : t('c_civic_frame.stage_unknown'));

/* The candidacy path as a step line, in words. A withdrawn or rejected candidacy stops at its state. */
const candSteps = computed(() => (props.candidacyPanel?.machine ?? []).map((key) => ({ key, label: words.candidacy(key) })));
const candStopped = computed(() => ['withdrawn', 'rejected'].includes(props.candidacyPanel?.currentState));

/* Focus another of the person's candidacies — a real visit (server rebuilds the panel). */
function focusCandidacy(id) {
    router.get('/people', { who: props.person.id, tab: 'candidacy', candidacy: id }, { preserveScroll: true });
}

/* F-CAN-001 — manage statement (existing endpoint; the tab is a view). */
const statementForm = useForm({ platform_statement: cand.value?.statement ?? '' });
// Opening Candidacy from another tab loads its panel lazily. Initialize the owner's editor once that candidacy arrives.
watch(() => cand.value?.id, id => {
    if (id) { statementForm.defaults({ platform_statement: cand.value.statement ?? '' }); statementForm.reset(); }
});
function submitStatement() {
    statementForm.patch(`/candidates/${cand.value.id}`, { preserveScroll: true });
}

/* F-CAN-003 — withdraw (ballot lock UX; server enforces CLK-21). */
const withdrawForm = useForm({});
const withdrawConfirming = ref(false);
function submitWithdraw() {
    withdrawForm.post(`/candidates/${cand.value.id}/withdraw`, {
        preserveScroll: true,
        onSuccess: () => (withdrawConfirming.value = false),
    });
}

/* F-CAN-002 — endorsement request. */
const requestForm = useForm({ organization_id: '', message: '' });
function submitRequest() {
    requestForm.post(`/candidates/${cand.value.id}/endorsement-requests`, {
        preserveScroll: true,
        onSuccess: () => requestForm.reset(),
    });
}

/* EO-5 — the viewer's OWN endorsement (F-IND-025) and its withdrawal
 * (F-IND-026). A resident's public act, default private. Separate from the
 * secret approval vote and from the organization handshake above. */
const viewerEndorsement = computed(() => props.candidacyPanel?.viewerEndorsement ?? null);
const canEndorse = computed(() => !!props.candidacyPanel?.can?.endorse);
const canWithdrawEndorsement = computed(() => !!props.candidacyPanel?.can?.withdraw_endorsement);
const endorsesNow = computed(() => !!viewerEndorsement.value && !viewerEndorsement.value.withdrawn);
const endorsePublic = ref(false);
const endorseBusy = ref(false);
const endorseError = ref('');
const endorseNotice = ref('');
// A different candidacy loading in resets the local control state.
watch(() => cand.value?.id, () => { endorsePublic.value = false; endorseError.value = ''; endorseNotice.value = ''; });
function submitEndorse() {
    if (endorseBusy.value || !cand.value) return;
    router.post(`/candidates/${cand.value.id}/endorsement`, { is_public: endorsePublic.value }, {
        preserveScroll: true,
        onStart: () => { endorseBusy.value = true; endorseError.value = ''; endorseNotice.value = ''; },
        onFinish: () => { endorseBusy.value = false; },
        onError: errs => { endorseError.value = Object.values(errs)[0] || t('c_gap_civic_social.person_profile.endorse_file_error', 'The endorsement could not be filed. Please retry.'); },
        onSuccess: () => { endorseNotice.value = endorsePublic.value ? t('c_gap_civic_social.person_profile.endorse_public_recorded', 'Public endorsement recorded.') : t('c_gap_civic_social.person_profile.endorse_private_recorded', 'Private endorsement recorded.'); },
    });
}
/* Ruling 2026-12-19: an organization endorses any candidate at any time, unasked (F-ORG-002 'endorse'). */
const agentOrganizations = computed(() => props.candidacyPanel?.agentOrganizations ?? []);
function submitOrgEndorse(organizationId) {
    if (endorseBusy.value || !cand.value) return;
    router.post(`/candidates/${cand.value.id}/organization-endorsement`, { organization_id: organizationId }, {
        preserveScroll: true,
        onStart: () => { endorseBusy.value = true; endorseError.value = ''; endorseNotice.value = ''; },
        onFinish: () => { endorseBusy.value = false; },
        onError: errs => { endorseError.value = Object.values(errs)[0] || t('c_gap_civic_social.person_profile.endorse_file_error', 'The endorsement could not be filed. Please retry.'); },
        onSuccess: () => { endorseNotice.value = t('c_gap_civic_social.person_profile.endorse_public_recorded', 'Public endorsement recorded.'); },
    });
}
function submitWithdrawEndorsement() {
    if (endorseBusy.value || !cand.value) return;
    router.post(`/candidates/${cand.value.id}/endorsement/withdraw`, {}, {
        preserveScroll: true,
        onStart: () => { endorseBusy.value = true; endorseError.value = ''; endorseNotice.value = ''; },
        onFinish: () => { endorseBusy.value = false; },
        onError: errs => { endorseError.value = Object.values(errs)[0] || t('c_gap_civic_social.person_profile.endorse_withdraw_error', 'The withdrawal could not be filed. Please retry.'); },
        onSuccess: () => { endorseNotice.value = t('c_gap_civic_social.person_profile.endorse_withdrawn', 'Endorsement withdrawn.'); },
    });
}
</script>

<template>
    <CivicPage :surface="surface" :title="person.display" :area="t('c_civic_frame.area_square')">
        <template #intro>
            <template v-if="isSelf">
                {{ t('c_gap_civic_social.person_profile.self_intro', 'Your public profile: exactly what everyone else sees. Settings, wallet and the rest of your private half live at') }}
                <Link href="/civic/record" class="prose-link">{{ t('c_gap_civic_social.person_profile.my_record', 'My record') }}</Link>.
            </template>
            <template v-else>
                {{ t('c_gap_civic_social.person_profile.other_intro', 'One person, shown the same way everyone is. If they hold an office, their office record is just another tab. There is no separate kind of profile for officials.') }}
            </template>
        </template>
        <template #actions>
            <template v-if="!isSelf">
                <button v-if="follow.canFollow" type="button" class="btn" :class="follow.isFollowing ? 'btn--secondary' : 'btn--primary'" :disabled="followBusy" :aria-pressed="follow.isFollowing ? 'true' : 'false'" @click="toggleFollow">
                    <Icon v-if="follow.isFollowing" name="check" size="sm" />{{ follow.isFollowing ? t('c_civic_frame.rb_pp_following') : t('c_gap_civic_social.person_profile.follow', 'Follow') }}
                </button>
                <Link v-else-if="!signedIn" href="/login" class="btn btn--primary">{{ t('c_gap_civic_social.person_profile.signin_to_follow', 'Sign in to follow') }}</Link>
                <button v-if="canMessage" type="button" class="btn btn--secondary" :disabled="messageBusy" @click="messagePerson">{{ t('c_gap_civic_social.person_profile.message', 'Message') }}</button>
                <Link v-else-if="!signedIn" href="/login" class="btn btn--secondary">{{ t('c_gap_civic_social.person_profile.signin_to_message', 'Sign in to message') }}</Link>
            </template>
            <button v-else type="button" class="btn btn--secondary" :aria-expanded="editing ? 'true' : 'false'" @click="editing = !editing">
                {{ editing ? t('c_gap_civic_social.person_profile.close_editor', 'Close editor') : t('c_gap_civic_social.person_profile.edit_profile', 'Edit profile') }}
            </button>
        </template>

        <p v-if="tabBusy" class="civ-note" role="status">{{ t('c_gap_civic_social.person_profile.loading_section', 'Loading profile section…') }}</p>
        <p v-if="tabError" class="civ-actions" role="alert"><CivicChip tone="bad">{{ t('c_civic_frame.rb_not_saved') }}</CivicChip><span>{{ tabError }}</span></p>
        <p v-if="flash" class="civ-actions" role="status"><CivicChip tone="ok">{{ flash }}</CivicChip></p>
        <p v-if="errors.constitution" class="civ-actions" role="alert">
            <CivicChip tone="bad">{{ t('c_civic_frame.rb_not_filed') }}</CivicChip>
            <span>{{ t('c_gap_civic_social.person_profile.rejection_audit', { reason: errors.constitution }) }}</span>
        </p>

        <!-- ─────────────────────────────────────────────────── head card -->
        <FrameCard :title="t('c_civic_frame.rb_pp_about')">
            <div class="pp-head">
                <span class="profile-avatar" aria-hidden="true">{{ person.initials }}</span>
                <div class="pp-head-main">
                    <p class="frame-row-t">
                        <template v-if="person.office">{{ person.office }}</template>
                        <template v-else-if="person.handle">@{{ person.handle }}</template>
                        <template v-else-if="person.home">{{ t('c_gap_civic_social.person_profile.resident_of', { name: person.home.name }) }}</template>
                        <template v-else>{{ t('c_gap_civic_social.person_profile.a_public_profile', 'A public profile') }}</template>
                    </p>
                    <p v-if="person.bio" class="pp-bio">{{ person.bio }}</p>
                    <p v-if="person.home || offices.length" class="civ-actions">
                        <CivicChip v-if="person.home" tone="muted" icon="map-pin">{{ person.home.name }}</CivicChip>
                        <CivicChip v-if="offices.length" tone="info" icon="landmark">{{ t('c_gap_civic_social.person_profile.serves_equally', 'Serves every resident equally') }}</CivicChip>
                    </p>
                </div>
            </div>
            <dl v-if="person.followCounts" class="civ-stats frame-card-foot">
                <div><dt>{{ t('c_civic_frame.rb_pp_followers') }}</dt><dd>{{ localeFmt.number(person.followCounts.followers) }}</dd></div>
                <div><dt>{{ t('c_civic_frame.rb_pp_following_n') }}</dt><dd>{{ localeFmt.number(person.followCounts.following) }}</dd></div>
            </dl>
            <p v-if="isSelf && person.visibility && person.visibility !== 'public'" class="civ-note frame-card-foot">
                {{ t('c_gap_civic_social.person_profile.visibility_notice', { visibility: visibilityWord(person.visibility) }) }}
            </p>
        </FrameCard>

        <!-- Lane pay-connections (W-0750): the payment handles and pay buttons this viewer may see. -->
        <MemberBadges :key="'badges-' + person.id" :person-id="person.id" :name="person.display" />
        <SupportHandles :key="'pay-' + person.id" owner-type="user" :owner-id="person.id" />

        <!-- ───────────────────────────────── self-edit door (F-IND-002 §②) -->
        <FrameCard v-if="isSelf && editing" :title="t('c_gap_civic_social.person_profile.edit_card_title', 'Edit your public profile')">
            <p class="civ-note">{{ t('c_civic_frame.rb_pp_edit_gloss') }}</p>
            <form novalidate class="civ-form" @submit.prevent="saveProfile">
                <Field :label="t('c_gap_civic_social.person_profile.display_name_label', 'Display name')" :error="profileForm.errors.display_name">
                    <template #control="{ id, invalid, describedBy }">
                        <input :id="id" v-model="profileForm.display_name" class="field-input" type="text" maxlength="255"
                            :placeholder="t('c_gap_civic_social.person_profile.display_name_placeholder', 'A pseudonym is a first-class civic identity')"
                            :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                    </template>
                </Field>
                <Field :label="t('c_gap_civic_social.person_profile.handle_label', 'Handle')" :error="profileForm.errors.handle" :hint="t('c_gap_civic_social.person_profile.handle_hint', '3 to 64 chars: a to z, 0 to 9, hyphen or underscore. Your {\u0027@\u0027}address.')">
                    <template #control="{ id, invalid, describedBy }">
                        <input :id="id" v-model="profileForm.handle" class="field-input" type="text" maxlength="64"
                            :placeholder="t('c_gap_civic_social.person_profile.handle_placeholder', 'e.g. jordan-r')"
                            :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                    </template>
                </Field>
                <Field :label="t('c_gap_civic_social.person_profile.bio_label', 'Bio')" :error="profileForm.errors.bio">
                    <template #control="{ id, invalid, describedBy }">
                        <textarea :id="id" v-model="profileForm.bio" class="field-input" rows="3" maxlength="2000"
                            :placeholder="t('c_gap_civic_social.person_profile.bio_placeholder', 'A line about your civic life (optional)')"
                            :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                    </template>
                </Field>
                <Field :label="t('c_gap_civic_social.person_profile.visibility_label', 'Visibility')" :error="profileForm.errors.visibility" :hint="t('c_civic_frame.rb_pp_visibility_hint')">
                    <template #control="{ id, invalid, describedBy }">
                        <select :id="id" v-model="profileForm.visibility" class="select" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy">
                            <option value="public">{{ t('c_gap_civic_social.person_profile.visibility_public', 'Public: anyone can see your bio, handle and counts') }}</option>
                            <option value="jurisdiction">{{ t('c_gap_civic_social.person_profile.visibility_jurisdiction', 'Your jurisdiction only') }}</option>
                            <option value="private">{{ t('c_gap_civic_social.person_profile.visibility_private', 'Private: hidden from the public view') }}</option>
                        </select>
                    </template>
                </Field>
                <div class="civ-actions">
                    <button type="submit" class="btn btn--primary" :disabled="profileForm.processing">
                        {{ profileForm.processing ? t('c_civic_frame.rb_pp_saving') : t('c_gap_civic_social.person_profile.save_profile', 'Save profile') }}
                    </button>
                    <button type="button" class="btn btn--ghost" @click="editing = false">{{ t('c_gap_civic_social.person_profile.cancel', 'Cancel') }}</button>
                </div>
            </form>
        </FrameCard>

        <!-- ──────────────────────────────────────────────────────── tabs -->
        <div ref="tablistEl" class="profile-tabs" role="tablist" :aria-label="t('c_gap_civic_social.person_profile.tablist_label', 'Profile sections')" :aria-busy="tabBusy">
            <button
                v-for="key in tabs"
                :id="`ptab-${key}`"
                :key="key"
                role="tab"
                :aria-selected="activeTab === key ? 'true' : 'false'"
                :aria-controls="`ppanel-${key}`"
                :tabindex="activeTab === key ? 0 : -1"
                :class="['profile-tab', { 'is-active': activeTab === key }]"
                type="button"
                @click="selectTab(key)"
                @keydown="onTabKeydown"
            >{{ tabLabels[key] ?? key }}</button>
        </div>

        <!-- ───────────────────────────────────────────────────── overview -->
        <section v-show="activeTab === 'overview'" id="ppanel-overview" role="tabpanel" aria-labelledby="ptab-overview" class="pp-panel">
            <FrameCard :title="t('c_gap_civic_social.person_profile.at_a_glance', 'At a glance')">
                <p class="civ-note">
                    <template v-if="isSelf">{{ t('c_gap_civic_social.person_profile.overview_self', 'This is your public profile. Everything on it is what any resident, or any visitor, can already see.') }}</template>
                    <template v-else>{{ t('c_gap_civic_social.person_profile.overview_other', { display: person.display }) }}</template>
                </p>
                <ul class="frame-list">
                    <li v-if="person.home" class="frame-row">
                        <span class="civ-row-mark" aria-hidden="true"><Icon name="map-pin" size="sm" /></span>
                        <span class="frame-row-main"><span class="frame-row-t">{{ t('c_gap_civic_social.person_profile.at_glance_resident', { name: person.home.name }) }}</span></span>
                    </li>
                    <li v-if="candidacies.length">
                        <a href="#ppanel-candidacy" class="frame-row" @click.prevent="selectTab('candidacy', true)">
                            <span class="civ-row-mark" aria-hidden="true"><Icon name="vote" size="sm" /></span>
                            <span class="frame-row-main"><span class="frame-row-t">{{ t('c_civic_frame.rb_pp_glance_candidacy') }}</span></span>
                            <Icon name="chevron-right" size="sm" class="civ-row-chev" />
                        </a>
                    </li>
                    <li v-if="offices.length">
                        <a href="#ppanel-office" class="frame-row" @click.prevent="selectTab('office', true)">
                            <span class="civ-row-mark" aria-hidden="true"><Icon name="landmark" size="sm" /></span>
                            <span class="frame-row-main"><span class="frame-row-t">{{ t('c_civic_frame.rb_pp_glance_office') }}</span></span>
                            <Icon name="chevron-right" size="sm" class="civ-row-chev" />
                        </a>
                    </li>
                    <li>
                        <a href="#ppanel-record" class="frame-row" @click.prevent="selectTab('record', true)">
                            <span class="civ-row-mark" aria-hidden="true"><Icon name="file-text" size="sm" /></span>
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ t('c_civic_frame.rb_pp_glance_record') }}</span>
                                <span class="frame-row-s">{{ t('c_civic_frame.rb_pp_glance_record_s') }}</span>
                            </span>
                            <Icon name="chevron-right" size="sm" class="civ-row-chev" />
                        </a>
                    </li>
                </ul>
                <p v-if="!person.bio && !person.handle" class="civ-note frame-card-foot">{{ t('c_civic_frame.rb_pp_no_bio') }}</p>
            </FrameCard>
        </section>

        <!-- ─────────────────────────────────────────────────────── record -->
        <section v-show="activeTab === 'record'" id="ppanel-record" role="tabpanel" aria-labelledby="ptab-record" class="pp-panel">
            <FrameCard :title="t('c_gap_civic_social.person_profile.public_record_title', 'Public record')">
                <p v-if="isSelf" class="civ-note" data-testid="open-full-record">
                    {{ t('c_gap_civic_social.person_profile.record_self_gloss', 'This tab shows your public record. Your private half and settings are on the full record.') }}
                    <Link href="/civic/record" class="prose-link">{{ t('c_gap_civic_social.person_profile.open_full_record', 'Open the full record') }}</Link>
                </p>
                <h3 class="pp-h3">{{ t('c_gap_civic_social.person_profile.confirmed_residencies', 'Confirmed residencies') }}</h3>
                <p v-if="record.associations.length" class="civ-actions">
                    <CivicChip v-for="a in record.associations" :key="a.id" tone="ok" icon="map-pin">{{ a.name }}</CivicChip>
                </p>
                <p v-else-if="isSelf" class="civ-note">{{ t('c_gap_civic_social.person_profile.no_residency_yet', 'No confirmed residency yet.') }}</p>
                <p v-else class="civ-note">{{ t('c_gap_civic_social.person_profile.residency_not_shown', 'Not shown. A person\'s named home chain appears when they choose a public profile. Where they act publicly (a candidacy, an office), that place is on those tabs.') }}</p>
            </FrameCard>

            <FrameCard :title="t('c_gap_civic_social.person_profile.civic_actions', 'Civic actions')">
                <p v-if="actionHistory?.notice" class="civ-note" role="status">{{ actionHistory.notice }}</p>
                <ol v-if="actions.length" class="frame-list">
                    <li v-for="action in actions" :key="action.seq" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ action.label }}</span>
                            <span class="frame-row-s">{{ fmtDate(action.date) }}</span>
                        </span>
                        <span v-if="action.href" class="frame-row-end"><Link :href="action.href" class="btn btn--ghost btn--sm">{{ t('c_gap_civic_social.person_profile.audit_receipt', 'Audit receipt') }}</Link></span>
                    </li>
                </ol>
                <EmptyState v-else icon="file-text" :title="t('c_gap_civic_social.person_profile.no_civic_activity', 'No additional civic activity entries on this page.')" />
                <HistoryPager v-if="actionHistory" :pages="actionHistory.pages" :first="actionHistory.pages.first"
                    :only="['actionHistory']" cursor-key="profile_actions_cursor" :label="t('c_gap_civic_social.person_profile.public_activity_pages', 'Public activity pages')" />
            </FrameCard>

            <FrameCard v-if="publications" :title="t('c_gap_civic_social.person_profile.published_records', 'Published records')">
                <p v-if="publications.notice" class="civ-note" role="status">{{ publications.notice }}</p>
                <ul v-if="publications.rows.length" class="frame-list">
                    <li v-for="publication in publications.rows" :key="publication.id" class="pp-pub">
                        <h4 class="frame-row-t">{{ publication.title }}</h4>
                        <p class="frame-row-s">{{ t('c_gap_civic_social.person_profile.publication_meta', { kind: publication.kind, date: fmtDate(publication.date), seq: publication.seq }) }}</p>
                        <p v-if="publication.corrects" class="civ-note">{{ t('c_gap_civic_social.person_profile.corrects_publication', { corrects: publication.corrects }) }}</p>
                        <details v-if="publication.body"><summary class="pp-summary">{{ t('c_gap_civic_social.person_profile.read_published_text', 'Read published text') }}</summary><p class="pp-pre">{{ publication.body }}</p></details>
                        <Link v-if="publication.audit_href" :href="publication.audit_href" class="btn btn--ghost btn--sm">{{ t('c_gap_civic_social.person_profile.audit_receipt', 'Audit receipt') }}</Link>
                    </li>
                </ul>
                <EmptyState v-else icon="file-text" :title="t('c_gap_civic_social.person_profile.no_published_docs', 'No published documents on this page.')" />
                <HistoryPager :pages="publications.pages" :first="publications.pages.first" :only="['publications']"
                    cursor-key="profile_publications_cursor" :label="t('c_gap_civic_social.person_profile.published_record_pages', 'Published record pages')" />
            </FrameCard>

            <FrameCard :title="t('c_gap_civic_social.person_profile.endorsements_given_heading', 'Endorsements given: public by their choice')">
                <ul v-if="givenEndorsements.length" class="frame-list">
                    <li v-for="en in givenEndorsements" :key="en.candidacy_id">
                        <Link :href="`/people?who=${en.user_id}&tab=candidacy&candidacy=${en.candidacy_id}`" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t">{{ en.name }}</span></span>
                            <Icon name="chevron-right" size="sm" class="civ-row-chev" />
                        </Link>
                    </li>
                </ul>
                <EmptyState v-else icon="users" :title="t('c_gap_civic_social.person_profile.no_public_endorsements', 'No public endorsements on this page.')" />
                <template v-if="endorsementsGiven">
                    <p v-if="endorsementsGiven.notice" class="civ-note" role="status">{{ endorsementsGiven.notice }}</p>
                    <HistoryPager :pages="endorsementsGiven.pages" :first="endorsementsGiven.pages.first" :only="['endorsementsGiven']"
                        cursor-key="endorsement_given_cursor" :label="t('c_gap_civic_social.person_profile.endorsements_given_pages', 'Endorsements given pages')" />
                </template>
                <!-- Lane civic-endorse (W-0700): the bills, laws and votes this person endorses. -->
                <CivicEndorsementsGiven endorser-type="user" :endorser-id="person.id" />
                <p class="civ-note frame-card-foot">{{ t('c_civic_frame.rb_pp_participation') }}</p>
            </FrameCard>
        </section>

        <!-- ──────────────────────────────── candidacy (the absorbed page) -->
        <section v-if="tabs.includes('candidacy')" v-show="activeTab === 'candidacy'" id="ppanel-candidacy" role="tabpanel" aria-labelledby="ptab-candidacy" class="pp-panel">
            <!-- more than one candidacy: pick which race to inspect -->
            <FrameCard v-if="candidacies.length > 1" :title="t('c_civic_frame.rb_pp_races')">
                <ul class="frame-list">
                    <li v-for="c in candidacies" :key="c.id">
                        <button type="button" class="frame-row pp-row-btn" :aria-current="c.id === candidacyPanel?.focus ? 'true' : undefined" @click="focusCandidacy(c.id)">
                            <span class="frame-row-main"><span class="frame-row-t">{{ c.race_label }}</span></span>
                            <span class="frame-row-end">
                                <CivicChip :tone="c.status === 'withdrawn' || c.status === 'rejected' ? 'bad' : c.status === 'elected' ? 'ok' : 'info'">{{ words.candidacy(c.status) }}</CivicChip>
                                <CivicChip v-if="c.id === candidacyPanel?.focus" tone="muted" icon="arrow-right">{{ t('c_civic_frame.rb_pp_shown') }}</CivicChip>
                            </span>
                        </button>
                    </li>
                </ul>
            </FrameCard>

            <template v-if="cand">
                <FrameCard :title="t('c_gap_civic_social.person_profile.platform_statement', 'Platform statement')">
                    <p class="civ-note">
                        {{ t('c_gap_civic_social.person_profile.candidacy_record_for', { display: person.display }) }}<template v-if="race"> {{ t('c_gap_civic_social.person_profile.candidacy_race_detail', { label: race.label, seats: race.seats, count: race.seats }) }}</template>.
                        {{ t('c_gap_civic_social.person_profile.candidacy_not_separate', 'A candidacy is not a separate identity: it is this same profile, carried onto the ballot.') }}
                    </p>
                    <p v-if="cand.incumbent || cand.withdrawn" class="civ-actions">
                        <CivicChip v-if="cand.incumbent" tone="muted" icon="landmark">{{ t('c_gap_civic_social.person_profile.incumbent', 'incumbent') }}</CivicChip>
                        <CivicChip v-if="cand.withdrawn" tone="bad">{{ t('c_gap_civic_social.person_profile.withdrawn_recorded', 'withdrawn, recorded on the public record') }}</CivicChip>
                    </p>
                    <p v-if="cand.statement" class="pp-pre">{{ cand.statement }}</p>
                    <EmptyState v-else icon="file-text" :title="t('c_gap_civic_social.person_profile.no_statement_yet', 'No platform statement published yet.')" />
                    <p v-if="cand.position_tags?.length" class="civ-actions">
                        <CivicChip v-for="tag in cand.position_tags" :key="tag" tone="muted" icon="flag">{{ tag }}</CivicChip>
                    </p>
                    <p v-if="race" class="civ-note">{{ t('c_gap_civic_social.person_profile.race_meta', { label: race.label, seats: race.seats, count: race.finalist_count }) }}</p>
                    <p class="civ-note">{{ t('c_gap_civic_social.person_profile.statement_citation', 'Shown on the open ballot and the ranked ballot. Every edit is appended to the public record.') }}</p>
                    <div v-if="candSteps.length" class="civ-scroll frame-card-foot">
                        <CivicSteps :steps="candSteps" :current="candidacyPanel.currentState" :stopped="candStopped" :label="t('c_gap_civic_social.person_profile.tab_candidacy', 'Candidacy')" />
                    </div>
                </FrameCard>

                <FrameCard :title="t('c_gap_civic_social.person_profile.approval_standing', 'Approval standing')">
                    <template v-if="standing">
                        <dl class="civ-stats">
                            <div><dt>{{ t('c_gap_civic_social.person_profile.full_race_rank', 'full-race rank') }}</dt><dd>{{ t('c_gap_civic_social.person_profile.rank_of', { rank: standing.rank, of: standing.of }) }}</dd></div>
                            <div><dt>{{ t('c_gap_civic_social.person_profile.approvals_label', 'approvals: aggregate · updated daily') }}</dt><dd>{{ localeFmt.number(standing.approvals) }}</dd></div>
                            <div><dt>{{ t('c_civic_frame.rb_pp_finalist_places') }}</dt><dd>{{ race?.finalist_count ?? noneWord() }}</dd></div>
                        </dl>
                        <div class="frame-card-foot">
                            <ThresholdMeter
                                :value="standing.approvals"
                                :max="Math.max(standing.topApprovals, standing.lineApprovals, standing.approvals, 1)"
                                :threshold="standing.lineApprovals"
                                :label="t('c_gap_civic_social.person_profile.approvals_meter_label', 'Approvals relative to the finalist line')"
                            >
                                <template v-if="standing.isFinalist">
                                    {{ t('c_gap_civic_social.person_profile.rank_inside_top', { rank: standing.rank, count: race?.finalist_count }) }}
                                </template>
                                <template v-else>
                                    {{ t('c_gap_civic_social.person_profile.below_line', 'below the finalist line · write-in eligible') }}
                                </template>
                                <template #note>
                                    {{ t('c_gap_civic_social.person_profile.meter_note', { count: race?.finalist_count, of: standing.of }) }}
                                </template>
                            </ThresholdMeter>
                        </div>
                        <p class="civ-actions frame-card-foot">
                            <CivicChip :tone="standing.isFinalist ? 'ok' : 'muted'" :icon="standing.isFinalist ? 'check' : 'minus'">{{ standing.isFinalist ? words.candidacy('finalist') : words.candidacy('non_finalist') }}</CivicChip>
                            <span class="civ-note">{{ standing.frozen ? t('c_gap_civic_social.person_profile.frozen_cutoff', 'frozen at the finalist cutoff') : t('c_gap_civic_social.person_profile.aggregate_asof', { asOf: standing.asOf }) }} · {{ t('c_civic_frame.rb_pp_approvals_secret') }}</span>
                        </p>
                    </template>
                    <template v-else>
                        <EmptyState icon="bar-chart" :title="!race ? t('c_civic_frame.rb_pp_awaiting_validation') : t('c_gap_civic_social.person_profile.no_standings', 'No standings aggregate exists for this race yet. See the count on the open ballot once the daily rollup runs.')">
                            <Link v-if="race" :href="`/elections/${race.election_id}/open-ballot?race=${race.id}`" class="btn btn--secondary btn--sm">{{ t('c_gap_civic_social.person_profile.see_race_standings', 'See the race standings') }}</Link>
                        </EmptyState>
                    </template>
                </FrameCard>

                <div class="civ-split">
                    <FrameCard :title="t('c_gap_civic_social.person_profile.endorsements', 'Endorsements')">
                        <CandidacyEndorsements :organizations="endorsementOrganizations" :individuals="endorsementIndividuals" :web="endorsementWeb" />
                        <FlowLaunchCards v-if="cand?.id" surface="people.candidacy.endorse" :subject="'candidacy:' + cand.id" :level="3" />

                        <!-- EO-5 — your own endorsement (F-IND-025/026). Shown to the candidate too (ruling 2026-12-19, row W-0978). -->
                        <section class="endorse-control pp-endorse">
                            <h3 class="pp-h3">{{ t('c_gap_civic_social.person_profile.your_endorsement', 'Your endorsement') }}</h3>
                            <p class="civ-note">{{ t('c_gap_civic_social.person_profile.endorsement_explainer', 'An endorsement is your own public act, separate from the secret approval vote, which is anonymous, and from an organisation\'s endorsement, which its agent grants.') }}</p>

                            <div v-if="!signedIn" class="civ-actions" role="note">
                                <Link href="/login" class="btn btn--secondary btn--sm">{{ t('c_civic_frame.rb_lesson_sign_in') }}</Link>
                                <span class="civ-note">{{ t('c_gap_civic_social.person_profile.endorse_signin_anyone', 'Anyone can endorse this candidate at any time. Sign in to add yours.') }}</span>
                            </div>

                            <template v-else-if="endorsesNow">
                                <p class="civ-actions" role="status">
                                    <CivicChip tone="ok" :icon="viewerEndorsement.is_public ? 'globe' : 'lock'">{{ viewerEndorsement.is_public ? t('c_gap_civic_social.person_profile.you_endorse_public', 'You endorse this candidate, public on the record.') : t('c_gap_civic_social.person_profile.you_endorse_private', 'You endorse this candidate, private (only you can see it).') }}</CivicChip>
                                </p>
                                <button v-if="canWithdrawEndorsement" type="button" class="btn btn--secondary btn--sm" :disabled="endorseBusy" @click="submitWithdrawEndorsement">
                                    {{ endorseBusy ? t('c_gap_civic_social.person_profile.withdrawing', 'Withdrawing…') : t('c_gap_civic_social.person_profile.withdraw_my_endorsement', 'Withdraw my endorsement') }}
                                </button>
                                <p v-else class="civ-note">{{ t('c_gap_civic_social.person_profile.withdraw_any_time', 'You can withdraw this endorsement at any time.') }}</p>
                            </template>

                            <div v-else-if="canEndorse" class="endorse-choice civ-form">
                                <p class="civ-note">{{ t('c_gap_civic_social.person_profile.endorse_private_default', 'Your endorsement is private by default. Choose to make it public before you file.') }}</p>
                                <div class="civ-actions">
                                    <button type="button" class="btn btn--ghost btn--sm" :aria-pressed="endorsePublic ? 'true' : 'false'" :disabled="endorseBusy" @click="endorsePublic = !endorsePublic">
                                        <Icon :name="endorsePublic ? 'globe' : 'lock'" size="sm" />{{ endorsePublic ? t('c_gap_civic_social.person_profile.public_endorsement', 'Public endorsement') : t('c_gap_civic_social.person_profile.private_endorsement', 'Private endorsement') }}
                                    </button>
                                    <button type="button" class="btn btn--primary btn--sm" :disabled="endorseBusy" @click="submitEndorse">
                                        {{ endorseBusy ? t('c_civic_frame.rb_pp_filing') : t('c_gap_civic_social.person_profile.endorse_this_candidate', 'Endorse this candidate') }}
                                    </button>
                                </div>
                            </div>

                            <div v-if="agentOrganizations.length" class="civ-actions">
                                <button v-for="org in agentOrganizations" :key="org.id" type="button" class="btn btn--secondary btn--sm" :disabled="endorseBusy || org.endorses" @click="submitOrgEndorse(org.id)">
                                    {{ t('c_personal.cen_endorse_for', { name: org.name }) }}
                                </button>
                            </div>

                            <p v-if="endorseNotice" class="civ-actions" role="status"><CivicChip tone="ok">{{ endorseNotice }}</CivicChip></p>
                            <p v-if="endorseError" class="civ-actions" role="alert"><CivicChip tone="bad">{{ t('c_civic_frame.rb_not_filed') }}</CivicChip><span>{{ endorseError }}</span></p>
                        </section>
                    </FrameCard>

                    <FrameCard :title="t('c_gap_civic_social.person_profile.record_rides_title', 'The record rides along')">
                        <p>
                            {{ t('c_gap_civic_social.person_profile.record_rides_lead', 'Every candidacy carries the person\'s full public record with it, auto-attached, never editable by the candidate. It is the') }}
                            <a href="#ppanel-record" class="prose-link" @click.prevent="selectTab('record', true)">{{ t('c_gap_civic_social.person_profile.record_tab_word', 'Record tab') }}</a>{{ tail(t('c_gap_civic_social.person_profile.record_rides_tail', 'of this same profile.')) }}
                        </p>
                        <template v-if="isOwner">
                            <h3 class="pp-h3">{{ t('c_gap_civic_social.person_profile.endorsement_requests_heading', 'Endorsement requests') }}</h3>
                            <p class="civ-actions"><CivicChip tone="muted" icon="lock">{{ t('c_gap_civic_social.person_profile.visible_only_to_you', 'visible only to you') }}</CivicChip></p>
                            <ul v-if="endorsementRequests?.rows.length" class="frame-list" :aria-label="t('c_gap_civic_social.person_profile.requests_caption', 'Endorsement requests filed by this candidacy')">
                                <li v-for="(r, ri) in endorsementRequests.rows" :key="r.id ?? ri" class="frame-row">
                                    <span class="frame-row-main">
                                        <span class="frame-row-t">{{ r.org_name }}</span>
                                        <span class="frame-row-s">{{ t('c_gap_civic_social.person_profile.col_requested', 'Requested') }} {{ fmtDate(r.requested_at) }}</span>
                                    </span>
                                    <span class="frame-row-end"><CivicChip :tone="requestTone(r.status)">{{ requestWord(r.status) }}</CivicChip></span>
                                </li>
                            </ul>
                            <EmptyState v-else icon="users" :title="t('c_gap_civic_social.person_profile.no_requests', 'No requests on this page.')" />
                            <template v-if="endorsementRequests">
                                <p v-if="endorsementRequests.notice" class="civ-note" role="status">{{ endorsementRequests.notice }}</p>
                                <HistoryPager :pages="endorsementRequests.pages" :first="endorsementRequests.pages.first" :only="['endorsementRequests']"
                                    cursor-key="endorsement_requests_cursor" :label="t('c_gap_civic_social.person_profile.endorsement_request_pages', 'Endorsement request pages')" />
                            </template>

                            <form novalidate class="civ-form frame-card-foot" @submit.prevent="submitRequest">
                                <Field :label="t('c_civic_frame.rb_pp_ask_org')" :hint="t('c_civic_frame.rb_pp_ask_org_hint')" :error="requestForm.errors.organization_id || errors.constitution">
                                    <template #control="{ id, invalid, describedBy }">
                                        <select :id="id" v-model="requestForm.organization_id" class="field-input" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy">
                                            <option value="" disabled>{{ t('c_gap_civic_social.person_profile.select_org', 'Select an organization') }}</option>
                                            <option v-for="org in candidacyPanel.organizations" :key="org.id" :value="org.id">{{ org.name }}</option>
                                        </select>
                                    </template>
                                </Field>
                                <div class="civ-actions">
                                    <button type="submit" class="btn btn--secondary btn--sm" :disabled="requestForm.processing || !requestForm.organization_id">
                                        {{ requestForm.processing ? t('c_civic_frame.rb_pp_filing') : t('c_gap_civic_social.person_profile.request_endorsement', 'Request endorsement') }}
                                    </button>
                                </div>
                            </form>
                        </template>
                        <p v-else class="civ-note frame-card-foot">{{ t('c_gap_civic_social.person_profile.self_only_note', { display: person.display }) }}</p>
                    </FrameCard>
                </div>

                <!-- ──────────────────────────── manage (self only, F-CAN-001/003) -->
                <FrameCard v-if="isOwner" :title="t('c_gap_civic_social.person_profile.manage_candidacy_title', 'Manage this candidacy: visible only to you')">
                    <form novalidate class="civ-form" @submit.prevent="submitStatement">
                        <Field :label="t('c_gap_civic_social.person_profile.platform_statement', 'Platform statement')" :hint="t('c_gap_civic_social.person_profile.platform_statement_hint', 'Public and self-managed; every save appends to your public record.')" :error="statementForm.errors.platform_statement">
                            <template #control="{ id, invalid, describedBy }">
                                <textarea :id="id" v-model="statementForm.platform_statement" class="field-input" rows="5" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                            </template>
                        </Field>
                        <div class="civ-actions">
                            <button type="submit" class="btn btn--secondary btn--sm" :disabled="statementForm.processing">
                                {{ statementForm.processing ? t('c_civic_frame.rb_pp_filing') : t('c_civic_frame.rb_pp_save_statement') }}
                            </button>
                        </div>
                    </form>

                    <h3 class="pp-h3 pp-sep">{{ t('c_gap_civic_social.person_profile.withdraw_candidacy', 'Withdraw candidacy') }}</h3>
                    <p class="civ-note">{{ t('c_gap_civic_social.person_profile.withdrawal_window', 'Withdrawal is allowed until the ballot lock at the finalist cutoff. It is recorded permanently on the public record.') }}</p>
                    <p v-if="cand.withdrawn" class="civ-actions">
                        <CivicChip tone="bad">{{ t('c_gap_civic_social.person_profile.withdrawn_badge', 'Withdrawn, recorded on the public record') }}</CivicChip>
                    </p>
                    <div v-else-if="!candidacyPanel.can.withdraw" class="civ-actions">
                        <button type="button" class="btn btn--danger" disabled>{{ t('c_gap_civic_social.person_profile.withdraw_candidacy', 'Withdraw candidacy') }}</button>
                        <span class="civ-note">{{ t('c_civic_frame.rb_pp_ballot_locked') }}</span>
                    </div>
                    <div v-else class="civ-actions">
                        <button v-if="!withdrawConfirming" type="button" class="btn btn--danger" @click="withdrawConfirming = true">
                            <Icon name="alert-triangle" size="sm" />{{ t('c_gap_civic_social.person_profile.withdraw_candidacy', 'Withdraw candidacy') }}
                        </button>
                        <template v-else>
                            <strong>{{ t('c_gap_civic_social.person_profile.withdraw_confirm', 'Withdraw from this race? This cannot be undone.') }}</strong>
                            <button type="button" class="btn btn--danger" :disabled="withdrawForm.processing" @click="submitWithdraw">
                                {{ withdrawForm.processing ? t('c_civic_frame.rb_pp_filing') : t('c_civic_frame.rb_pp_yes_withdraw') }}
                            </button>
                            <button type="button" class="btn btn--ghost" @click="withdrawConfirming = false">{{ t('c_gap_civic_social.person_profile.keep_running', 'Keep running') }}</button>
                        </template>
                    </div>
                </FrameCard>
            </template>
            <FrameCard v-else-if="!tabBusy" :title="t('c_gap_civic_social.person_profile.tab_candidacy', 'Candidacy')">
                <EmptyState icon="vote" :title="t('c_civic_frame.rb_pp_no_candidacy')" />
            </FrameCard>
        </section>

        <!-- ─────────────────────────────────────────────────────── office -->
        <section v-if="tabs.includes('office')" v-show="activeTab === 'office'" id="ppanel-office" role="tabpanel" aria-labelledby="ptab-office" class="pp-panel">
            <FrameCard :title="t('c_gap_civic_social.person_profile.tab_office', 'Office')">
                <OfficeHistory v-if="officeHistory" :history="officeHistory" />
                <p class="civ-note frame-card-foot">{{ t('c_civic_frame.rb_pp_office_note') }}</p>
                <div class="civ-actions frame-card-foot">
                    <a href="#ppanel-record" class="btn btn--ghost btn--sm" @click.prevent="selectTab('record', true)">{{ t('c_gap_civic_social.person_profile.record_tab_word', 'Record tab') }}</a>
                </div>
            </FrameCard>
        </section>

        <!-- ───────────────────────────────────────────────── achievements -->
        <section v-if="tabs.includes('achievements')" v-show="activeTab === 'achievements'" id="ppanel-achievements" role="tabpanel" aria-labelledby="ptab-achievements" class="pp-panel">
            <FrameCard :title="t('c_gap_civic_social.person_profile.achievements_title', 'Achievements')" more="/achievements" :more-label="t('c_gap_civic_social.person_profile.browse_catalog', 'Browse the full catalog')">
                <ul v-if="achievements && achievements.length" class="frame-list">
                    <li v-for="medal in achievements" :key="medal.id" class="frame-row">
                        <span class="civ-row-mark" aria-hidden="true"><Icon name="award" size="sm" /></span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ achievementTitle(medal.title, t) }}</span>
                            <span class="frame-row-s">{{ t('c_gap_civic_social.person_profile.earned', { date: fmtDate(medal.earned_at) }) }}</span>
                        </span>
                    </li>
                </ul>
                <EmptyState v-else-if="isSelf" icon="award" :title="t('c_civic_frame.rb_pp_nothing_earned')">
                    <Link href="/journeys" class="btn btn--secondary btn--sm">{{ t('c_gap_civic_social.person_profile.a_guided_journey', 'a guided journey') }}</Link>
                </EmptyState>
                <EmptyState v-else icon="award" :title="t('c_gap_civic_social.person_profile.nothing_shown', 'Nothing shown here yet.')" />
                <p class="civ-note frame-card-foot">{{ t('c_civic_frame.rb_pp_list_never_score') }}</p>
            </FrameCard>
        </section>
    </CivicPage>
</template>

<style scoped>
.pp-head { display: flex; gap: var(--space-3); align-items: flex-start; min-inline-size: 0; }
.pp-head-main { flex: 1; min-inline-size: 0; display: flex; flex-direction: column; gap: var(--space-2); }
.pp-head-main p { margin: 0; }
.pp-bio, .pp-pre { white-space: pre-wrap; overflow-wrap: anywhere; }
.pp-panel { display: flex; flex-direction: column; gap: var(--space-4); min-inline-size: 0; }
.pp-h3 { font-size: var(--text-base); margin: var(--space-3) 0 var(--space-2); }
.pp-sep { border-block-start: 1px solid var(--gov-border); padding-block-start: var(--space-3); margin-block-start: var(--space-4); }
.pp-pub { padding-block: var(--space-3); border-block-start: 1px solid var(--gov-border); min-inline-size: 0; }
.pp-pub:first-child { border-block-start: 0; }
.pp-pub h4, .pp-pub p { margin: 0 0 var(--space-1); }
.pp-summary { cursor: pointer; min-block-size: var(--frame-target, 2.75rem); display: flex; align-items: center; }
.pp-endorse { border-block-start: 1px solid var(--gov-border); margin-block-start: var(--space-3); padding-block-start: var(--space-3); }
.pp-row-btn { inline-size: 100%; background: none; border: 0; color: inherit; font: inherit; text-align: start; cursor: pointer; }
.pp-row-btn[aria-current="true"] .frame-row-t { text-decoration: underline; }
.profile-tabs { overflow-x: auto; }
</style>
