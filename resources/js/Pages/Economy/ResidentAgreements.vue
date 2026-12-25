<script setup>
/**
 * Economy/ResidentAgreements — the person-to-person / N-party consent plane
 * (Design Round 2 ③, F-IND-020; the #9 reversal).
 *
 * An agreement between residents, no organization. Art. I: it takes effect
 * ONLY when every party signs — a one-sided contract never takes effect.
 * Parties are shown BY NAME (a signature is a name); this is the consent
 * plane, not the pseudonymous money plane. A clause can never waive a right
 * (Art. I floor) — a redline that tries is refused with a citation.
 */
import { computed, reactive, ref, watch } from 'vue';
import { Link, useForm, useRemember, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import SignatureSection from '@/Components/Signing/SignatureSection.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import TradeTabs from '@/Components/Economy/TradeTabs.vue';
import { tradeState } from '@/lib/tradeStates.js';
import SelectionIdentity from '@/Components/Ui/SelectionIdentity.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue'; // lane GF12: guided flows inside an organization

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    agreements: { type: Array, default: () => [] },
    candidates: { type: Array, default: () => [] },
    party_directory: { type: Object, default: () => ({ query: '', searched: false, previous: null, next: null }) },
    my_id: { type: String, default: null },
    compose: { type: Boolean, default: false },
});

const draft = useForm(`resident-agreement-draft:${props.my_id ?? 'guest'}`, { title: '', terms: '', signers: [] });
const selectedNames = useRemember(reactive({}), `resident-agreement-parties:${props.my_id ?? 'guest'}`);
const selectedContexts = useRemember(reactive({}), `resident-agreement-party-context:${props.my_id ?? 'guest'}`);
const searchInput = ref(props.party_directory.query ?? '');
const searching = ref(false);
const searchError = ref('');
const selectedParties = computed(() => draft.signers.map(id => ({ ...selectedContexts[id], id, name: selectedNames[id] ?? t('c_economy.resident_agreements.previously_selected', 'Previously selected party') })));

watch(() => props.party_directory.query, query => { searchInput.value = query ?? ''; });
watch(() => props.candidates, candidates => {
    for (const person of candidates) {
        if (draft.signers.includes(person.id)) { selectedNames[person.id] = person.name; selectedContexts[person.id] = { ...person }; }
    }
}, { immediate: true });

function chooseParty(person, selected) {
    if (selected) {
        if (!draft.signers.includes(person.id)) draft.signers.push(person.id);
        selectedNames[person.id] = person.name;
        selectedContexts[person.id] = { ...person };
    } else {
        removeParty(person.id);
    }
}
function removeParty(id) {
    draft.signers = draft.signers.filter(signer => signer !== id);
    delete selectedNames[id];
    delete selectedContexts[id];
}
const searchOptions = () => ({
    preserveState: true,
    preserveScroll: true,
    only: ['candidates', 'party_directory'],
    onStart: () => { searching.value = true; searchError.value = ''; },
    onFinish: () => { searching.value = false; },
    onError: errors => { searchError.value = errors.party_q ?? errors.party_cursor ?? t('c_economy.resident_agreements.search_failed', 'The search could not be completed. Try again.'); },
});
function searchParties() {
    router.get('/economy/resident-agreements', { new: 1, party_q: searchInput.value.trim() }, searchOptions());
}
const submit = () => draft.post('/economy/resident-agreements', {
    preserveScroll: true,
    onSuccess: () => {
        draft.reset();
        for (const id of Object.keys(selectedNames)) delete selectedNames[id];
        for (const id of Object.keys(selectedContexts)) delete selectedContexts[id];
        router.visit('/economy/agreements');
    },
});

const sign = (id) => router.post(`/economy/resident-agreements/${id}/sign`, {}, { preserveScroll: true });
const resolve = (redlineId, how) => router.post(`/economy/redlines/${redlineId}/${how}`, {}, { preserveScroll: true });

// One lightweight redline composer, keyed by agreement id.
const redline = useForm({ subject_type: 'resident', subject_id: '', clause_id: '', kind: 'edit', body: '', rationale: '' });
const proposeOn = (agreementId, clauseId) => {
    redline.subject_id = agreementId;
    redline.clause_id = clauseId ?? '';
    redline.post('/economy/redlines', { preserveScroll: true, onSuccess: () => { redline.body = ''; redline.rationale = ''; } });
};
const st = (code) => tradeState(code, t);
const REDLINE_KIND = computed(() => ({ add: t('c_orgspace_trade.redline_add'), edit: t('c_orgspace_trade.redline_edit'), strike: t('c_orgspace_trade.redline_strike') }));
</script>

<template>
    <div class="frame-page">
        <SpaceHead space="organizations"
            :title="compose ? t('c_economy.resident_agreements.offer_title', 'Offer an agreement') : (agreements[0]?.title ?? t('c_economy.resident_agreements.agreement_fallback', 'Agreement'))"
            :intro="compose ? t('c_economy.resident_agreements.compose_intro', 'Write terms and invite the other people to sign.') : t('c_economy.resident_agreements.review_intro', 'Review the terms, signatures and proposed changes with the other parties.')">
            <Link href="/economy/agreements" class="btn btn--ghost btn--sm">{{ t('c_economy.resident_agreements.back_label', 'My agreements') }}</Link>
        </SpaceHead>
        <TradeTabs active="agreements" />
        <p class="econ-note"><Icon name="lock" size="sm" aria-hidden="true" /> {{ t('c_economy.resident_agreements.privacy_note', 'Terms are private to the parties. Every party must sign, and no term may waive a constitutional right.') }}</p>

        <FlowLaunchCards surface="economy.resident-agreements" :level="3" />

        <!-- ------------------------------------------------- new agreement -->
        <FrameCard v-if="compose" :title="t('c_economy.resident_agreements.terms_parties', 'Terms & parties')">
            <form class="ra-form" @submit.prevent="submit">
                <label>{{ t('c_economy.resident_agreements.title_label', 'Title') }}<input v-model="draft.title" class="field-input" type="text" maxlength="200" required /></label>
                <label>{{ t('c_economy.resident_agreements.terms_label', 'Terms') }}<textarea v-model="draft.terms" class="field-input" rows="3" maxlength="10000" required /></label>
                <fieldset class="ra-fieldset">
                    <legend>{{ t('c_economy.resident_agreements.other_parties_legend', 'Other parties (all must sign)') }}</legend>
                    <div v-if="selectedParties.length" class="ra-selected">
                        <h3>{{ t('c_economy.resident_agreements.selected_parties', { count: selectedParties.length }) }}</h3>
                        <ul class="frame-list">
                            <li v-for="person in selectedParties" :key="person.id" class="frame-row">
                                <span class="frame-row-main"><SelectionIdentity :person="person" /></span>
                                <button type="button" class="btn btn--ghost btn--sm" :aria-label="t('c_economy.resident_agreements.remove_aria', { name: person.name, id: person.id })" @click="removeParty(person.id)">{{ t('c_economy.resident_agreements.remove', 'Remove') }}</button>
                            </li>
                        </ul>
                    </div>
                    <label for="agreement-party-search">{{ t('c_economy.resident_agreements.find_party_label', 'Find another party by name') }}</label>
                    <div class="ra-search-row">
                        <input id="agreement-party-search" v-model="searchInput" class="field-input" type="search" maxlength="120"
                            autocomplete="off" aria-describedby="agreement-party-search-hint" @keydown.enter.prevent="searchParties" />
                        <button type="button" class="btn btn--ghost btn--sm" :disabled="searching" @click="searchParties">{{ searching ? t('c_economy.resident_agreements.searching', 'Searching…') : t('c_economy.resident_agreements.search', 'Search') }}</button>
                    </div>
                    <p id="agreement-party-search-hint" class="econ-note">{{ t('c_economy.resident_agreements.search_hint', 'Enter the beginning of a person\'s name. Selected parties stay selected when you search again.') }}</p>
                    <p v-if="searchError" class="ra-err" role="alert">{{ searchError }}</p>
                    <div :aria-busy="searching" class="ra-search-results">
                        <p v-if="!party_directory.searched" class="econ-note" role="status">{{ t('c_economy.resident_agreements.search_to_find', 'Search to find people to invite.') }}</p>
                        <p v-else-if="!candidates.length" class="econ-note" role="status">{{ t('c_economy.resident_agreements.no_matching', { query: party_directory.query }) }}</p>
                        <p v-else class="econ-note" role="status">{{ t('c_economy.resident_agreements.results_count', { count: candidates.length, query: party_directory.query }) }}</p>
                        <div v-for="person in candidates" :key="person.id" class="ra-check">
                            <input type="checkbox" class="check-target" :checked="draft.signers.includes(person.id)" :value="person.id"
                                :aria-label="t('c_economy.resident_agreements.invite_aria', { name: person.name, id: person.id })" @change="chooseParty(person, $event.target.checked)" />
                            <SelectionIdentity :person="person" />
                        </div>
                        <nav v-if="party_directory.previous || party_directory.next" class="ra-search-pages" :aria-label="t('c_economy.resident_agreements.people_pages', 'People search pages')">
                            <Link v-if="party_directory.previous" :href="party_directory.previous" v-bind="searchOptions()">{{ t('c_economy.resident_agreements.previous_people', 'Previous people') }}</Link>
                            <Link v-if="party_directory.next" :href="party_directory.next" v-bind="searchOptions()">{{ t('c_economy.resident_agreements.more_people', 'More people') }}</Link>
                        </nav>
                    </div>
                    <p v-if="draft.errors.signers" class="ra-err" role="alert">{{ draft.errors.signers }}</p>
                </fieldset>
                <p v-if="draft.errors.constitution" class="ra-err" role="alert">{{ draft.errors.constitution }}</p>
                <div class="frame-card-foot"><button type="submit" class="btn btn--primary" :disabled="draft.processing || !draft.signers.length">{{ t('c_economy.resident_agreements.offer_it', 'Offer it') }}</button></div>
            </form>
        </FrameCard>

        <EmptyState v-if="!compose && !agreements.length" icon="file-text" :title="t('c_economy.agreements.none_in_section', 'No agreements in this section.')">
            <Link href="/economy/resident-agreements?new=1" class="btn btn--primary btn--sm">{{ t('c_economy.agreements.offer_between_people', 'Offer an agreement between people') }}</Link>
        </EmptyState>

        <!-- ---------------------------------------------------- my agreements -->
        <FrameCard v-for="a in agreements" :key="a.id" :title="t('c_economy.resident_agreements.agreement_record', 'Agreement record')">
            <p class="ra-status">
                <span v-if="a.status" class="frame-chip" :class="'frame-chip--' + st(a.status).tone"><Icon :name="st(a.status).icon" size="sm" aria-hidden="true" />{{ st(a.status).word }}</span>
                <span v-if="a.is_initiator" class="econ-note">{{ t('c_economy.resident_agreements.you_offered', '· you offered this') }}</span>
            </p>

            <p class="ra-terms">{{ a.terms }}</p>

            <ul class="frame-list">
                <li v-for="(s, i) in a.signers" :key="i" class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-t">{{ s.name }}<template v-if="s.is_me">{{ t('c_economy.resident_agreements.you_suffix', ' (you)') }}</template></span></span>
                    <span class="frame-chip" :class="s.signed ? 'frame-chip--ok' : 'frame-chip--warn'"><Icon :name="s.signed ? 'check' : 'clock'" size="sm" aria-hidden="true" />{{ s.signed ? t('c_economy.agreements.signed', 'signed') : t('c_economy.agreements.awaiting_signature', 'awaiting signature') }}</span>
                </li>
            </ul>

            <div v-if="a.can_sign" class="frame-card-foot"><button type="button" class="btn btn--primary" @click="sign(a.id)">{{ t('c_economy.resident_agreements.sign_agreement', 'Sign this agreement') }}</button></div>

            <div v-if="a.redlines.length" class="ra-block">
                <h3>{{ t('c_economy.resident_agreements.proposed_changes', 'Proposed changes') }}</h3>
                <ul class="frame-list">
                    <li v-for="r in a.redlines" :key="r.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="ra-body"><strong>{{ REDLINE_KIND[r.kind] ?? t('c_orgspace_trade.redline_edit') }}</strong>: {{ r.body }}</span>
                            <span v-if="r.rationale" class="frame-row-s">{{ t('c_economy.resident_agreements.redline_why', { rationale: r.rationale }) }}</span>
                        </span>
                        <span class="frame-row-end">
                            <button v-if="r.is_mine" type="button" class="btn btn--ghost btn--sm" @click="resolve(r.id, 'withdraw')">{{ t('c_economy.resident_agreements.withdraw', 'Withdraw') }}</button>
                            <template v-else>
                                <button type="button" class="btn btn--primary btn--sm" @click="resolve(r.id, 'accept')">{{ t('c_economy.resident_agreements.accept_voids', 'Accept (voids signatures)') }}</button>
                                <button type="button" class="btn btn--ghost btn--sm" @click="resolve(r.id, 'reject')">{{ t('c_economy.resident_agreements.reject', 'Reject') }}</button>
                            </template>
                        </span>
                    </li>
                </ul>
            </div>

            <details class="ra-propose">
                <summary>{{ t('c_economy.resident_agreements.propose_change', 'Propose a change') }}</summary>
                <div v-for="c in a.clauses" :key="c.id" class="ra-clause">
                    <p class="econ-note">{{ c.heading || t('c_economy.resident_agreements.clause_fallback', 'Clause') }}: {{ c.body }}</p>
                    <div class="ra-propose-row">
                        <select v-model="redline.kind" class="select" :aria-label="t('c_economy.resident_agreements.kind_of_change_aria', 'Kind of change')"><option value="edit">{{ t('c_economy.resident_agreements.opt_edit', 'Edit') }}</option><option value="strike">{{ t('c_economy.resident_agreements.opt_strike', 'Strike') }}</option></select>
                        <input v-model="redline.body" class="field-input" type="text" :placeholder="t('c_economy.resident_agreements.your_language_placeholder', 'Your language')" :aria-label="t('c_economy.resident_agreements.proposed_wording_aria', 'Proposed wording')" />
                        <button type="button" class="btn btn--ghost btn--sm" @click="proposeOn(a.id, c.id)">{{ t('c_economy.resident_agreements.propose', 'Propose') }}</button>
                    </div>
                </div>
                <p v-if="redline.errors.constitution" class="ra-err" role="alert">{{ redline.errors.constitution }}</p>
            </details>
        </FrameCard>
        <!-- W-1115: signatures by phone. Shows nothing with no signing program -->
        <SignatureSection v-for="a in agreements" :key="'sign-' + a.id" type="resident" :id="a.id" />
    </div>
</template>

<style scoped>
.ra-form { display: flex; flex-direction: column; gap: var(--space-3); max-inline-size: 40rem; }
.ra-form label { display: flex; flex-direction: column; gap: var(--space-1); }
.ra-fieldset { min-inline-size: 0; margin: 0; border: 1px solid var(--gov-border); border-radius: var(--radius-lg); padding: var(--space-3); }
.ra-search-row { display: flex; flex-wrap: wrap; gap: var(--space-2); }
.ra-search-row .field-input { flex: 1; min-inline-size: min(100%, 12rem); }
.ra-selected { margin-block-end: var(--space-3); }
.ra-selected h3 { font-size: var(--text-base); margin: 0 0 var(--space-2); }
.ra-search-results { margin-block-start: var(--space-3); }
.ra-search-pages { display: flex; flex-wrap: wrap; gap: var(--space-2) var(--space-4); margin-block-start: var(--space-3); }
.ra-search-pages a { display: inline-flex; align-items: center; min-block-size: var(--frame-target, 2.75rem); padding: var(--space-1) var(--space-3); }
.ra-check { display: flex; align-items: center; gap: var(--space-2); min-block-size: var(--frame-target, 2.75rem); }
.ra-check input { inline-size: 1.25rem; block-size: 1.25rem; }
.ra-status { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; margin: 0; }
.ra-terms, .ra-body { overflow-wrap: anywhere; white-space: pre-wrap; }
.ra-block { margin-block-start: var(--space-3); border-block-start: 1px solid var(--gov-border); padding-block-start: var(--space-3); }
.ra-block h3 { margin: 0 0 var(--space-2); font-size: var(--text-base); }
.ra-propose { margin-block-start: var(--space-3); }
.ra-propose > summary { cursor: pointer; display: flex; align-items: center; min-block-size: var(--frame-target, 2.75rem); font-weight: 600; }
.ra-propose-row { display: flex; flex-wrap: wrap; gap: var(--space-2); margin-block-end: var(--space-2); }
.ra-propose-row .field-input { flex: 1 1 12rem; }
.econ-note { margin: var(--space-2) 0; font-size: var(--text-sm); color: var(--gov-fg-muted); overflow-wrap: anywhere; }
.ra-err { margin: 0; color: var(--status-danger-fg, var(--gov-danger)); font-size: var(--text-sm); }
a:focus-visible, button:focus-visible, summary:focus-visible, input:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: 2px; }
</style>
