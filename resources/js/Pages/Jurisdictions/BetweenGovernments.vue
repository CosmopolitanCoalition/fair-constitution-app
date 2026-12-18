<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Jurisdictions/BetweenGovernments — the read-only CITIZEN view at
 * /federation (design contract: mockups/v3/jurisdictions/federation.html;
 * ruling §10 item 9 — the operator console moved to /operator/federation).
 *
 * When two self-governing places share an edge — or a disagreement about
 * where it sits — the constitution gives a peaceful way through. The
 * everyday case is a boundary change: the people inside the moving boundary
 * deliberate, vote, and the map updates (Art. V §2 — a 2/3 supermajority of
 * everyone affected, not just those voting). Bigger moves link out to union
 * formation and disintermediation; the server plumbing lives on the
 * operator's mesh pages.
 */
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import HistoryPager from '@/Components/Ui/HistoryPager.vue';
import { plainState } from '@/lib/plain.js';

defineOptions({ layout: AppShellV2 });

const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    settlements: { type: Array, default: () => [] },
    viewer: { type: Object, default: () => null },
    pagination: { type: Object, default: () => ({ previous: null, next: null, first: '/federation' }) },
});

/* The path of a border settlement: deliberation, the referendum of the affected people, the map update. */
const steps = [
    { key: 'deliberation', label: t('c_jurisdictions.between_governments.step_deliberation', 'Deliberation — the proposal is drafted and discussed in the open') },
    { key: 'referendum', label: t('c_jurisdictions.between_governments.step_referendum', 'Referendum — everyone inside the moving boundary votes') },
    { key: 'done', label: t('c_jurisdictions.between_governments.step_done', 'Done — the map updates and everyone\'s records follow') },
];
/* An open settlement is in its referendum; once the supermajority is met it waits for adoption. */
const stepOf = (s) => (s.status === 'open' ? (s.supermajority_met ? 'done' : 'referendum') : 'referendum');

const statusChip = (s) =>
    s.status === 'adopted' ? { tone: 'ok', icon: 'check', label: t('c_jurisdictions.between_governments.badge_ratified', 'Ratified') }
        : s.status === 'rejected' ? { tone: 'bad', icon: 'x', label: t('c_jurisdictions.between_governments.badge_rejected', 'Rejected — supermajority not reached') }
            : s.status === 'expired' ? { tone: 'muted', icon: 'minus', label: t('c_jurisdictions.between_governments.badge_expired', 'Expired') }
                : s.supermajority_met ? { tone: 'info', icon: 'check', label: t('c_jurisdictions.between_governments.badge_met', 'Supermajority met — adoption pending') }
                    : { tone: 'info', icon: 'clock', label: t('c_jurisdictions.between_governments.badge_open', 'Proposal open') };

const jurisdictionA = ref('');
const jurisdictionB = ref('');
const affectedIds = ref('');
const referendumVotes = ref({});
const busyId = ref('');
const error = ref('');
const notice = ref('');

function act(id, url, data) {
    if (busyId.value) return;
    router.post(url, data || {}, {
        preserveScroll: true,
        onStart: () => { busyId.value = id; error.value = ''; notice.value = ''; },
        onFinish: () => { busyId.value = ''; },
        onError: (errors) => { error.value = Object.values(errors)[0] || t('c_jurisdictions.between_governments.act_error', 'That action could not be completed. Please retry.'); },
        onSuccess: () => { notice.value = t('c_jurisdictions.between_governments.act_done', 'Done. The settlement list below reflects the change.'); },
    });
}
function proposeBorder() {
    const affected = affectedIds.value.split(/[\s,]+/).map((s) => s.trim()).filter(Boolean);
    act('propose', '/federation/border/propose', {
        jurisdiction_a_id: jurisdictionA.value.trim(),
        jurisdiction_b_id: jurisdictionB.value.trim(),
        affected_ids: affected,
    });
}
const referendum = (s) => act(s.id, `/federation/border/${s.id}/referendum`, { yes_votes: Number(referendumVotes.value[s.id] ?? 0) });
const adopt = (s) => act(s.id, `/federation/border/${s.id}/adopt`);
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_jurisdictions.between_governments.title', 'Between governments')" :area="t('c_civic_frame.area_places')">
        <template #intro>
            {{ t('c_jurisdictions.between_governments.intro_before', 'When two self-governing places share an edge — or a disagreement about where that edge sits — the constitution gives a peaceful way through. The everyday case is a boundary change: the people who live inside the moving boundary deliberate, vote, and the map updates. Bigger moves are ') }}<a href="/jurisdictions/union-formation">{{ t('c_jurisdictions.between_governments.intro_link_union', 'merging into a union') }}</a>{{ t('c_jurisdictions.between_governments.intro_mid', ' and ') }}<a href="/jurisdictions/disintermediation">{{ t('c_jurisdictions.between_governments.intro_link_disinter', 'removing a middle layer') }}</a>.
        </template>
        <template #actions>
            <a href="/jurisdictions/union-formation" class="btn btn--ghost btn--sm">{{ t('c_jurisdictions.between_governments.about_link', 'union formation') }}</a>
            <a href="/jurisdictions/disintermediation" class="btn btn--ghost btn--sm">{{ t('c_jurisdictions.between_governments.intro_link_disinter', 'removing a middle layer') }}</a>
        </template>
        <template #about>
            <p>
                {{ t('c_jurisdictions.between_governments.about_before', 'A proposal goes through open deliberation, then a referendum of the affected population — a two-thirds supermajority of everyone affected, not just those voting. Recognized peers who want to go further continue in ') }}<a href="/jurisdictions/union-formation">{{ t('c_jurisdictions.between_governments.about_link', 'union formation') }}</a>{{ t('c_jurisdictions.between_governments.about_after', '. The peer-discovery, record-sync and server-authority machinery that used to share this page now lives on the operator\'s mesh pages.') }}
            </p>
        </template>

        <FrameCard :title="t('c_jurisdictions.between_governments.border_title', 'Border settlement')">
            <p>
                {{ t('c_jurisdictions.between_governments.border_intro', 'Boundary changes between places pass by a supermajority of the affected population — the people inside the moving boundary decide, not the legislatures around them.') }}
            </p>
            <CivicSteps class="bg-steps" :steps="steps" :current="null" :label="t('c_civic_frame.rd_bg_steps_label')" />
            <p class="civ-note">{{ t('c_jurisdictions.between_governments.citation', 'Boundary changes pass by a two-thirds supermajority of the affected population · Art. V §2') }}</p>
        </FrameCard>

        <FrameCard :title="t('c_civic_frame.rd_bg_list_title')">
            <EmptyState v-if="settlements.length === 0" icon="map" :title="t('c_jurisdictions.between_governments.none_strong', 'No boundary changes proposed.')" :body="t('c_jurisdictions.between_governments.none_rest', 'Any two neighbouring places can open one; it appears here the moment it exists.')" />
            <ul v-else class="frame-list">
                <li v-for="s in settlements" :key="s.id" class="frame-row bg-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ s.a }} ↔ {{ s.b }}</span>
                        <span class="frame-row-s">
                            {{ t('c_jurisdictions.between_governments.col_affected', 'Affected population') }}: <span data-no-i18n>{{ localeFmt.number(s.affected_population) }}</span>
                            · {{ t('c_jurisdictions.between_governments.col_required', 'Supermajority needed') }}: <span data-no-i18n>{{ localeFmt.number(s.required) }}</span> {{ t('c_jurisdictions.between_governments.required_note', '(2/3 of all affected)') }}
                        </span>
                        <CivicSteps class="bg-steps" :steps="steps" :current="stepOf(s)" :finished="s.status === 'adopted'" :stopped="['rejected', 'expired'].includes(s.status)" :label="t('c_civic_frame.rd_bg_steps_label')" />
                        <template v-if="viewer">
                            <form class="civ-actions bg-form" @submit.prevent="referendum(s)">
                                <label class="field">
                                    <span class="field-label">{{ t('c_jurisdictions.between_governments.yes_votes', 'Affected-area yes votes') }}</span>
                                    <input :id="`ref-${s.id}`" v-model="referendumVotes[s.id]" class="field-input bg-num" type="number" min="0" inputmode="numeric" />
                                </label>
                                <button type="submit" class="btn btn--secondary btn--sm" :disabled="busyId === s.id || s.status !== 'open'">{{ t('c_jurisdictions.between_governments.record_referendum', 'Record referendum') }}</button>
                                <button type="button" class="btn btn--primary btn--sm" :disabled="busyId === s.id || s.status !== 'open'" @click="adopt(s)">{{ t('c_jurisdictions.between_governments.adopt_boundary', 'Adopt the boundary') }}</button>
                            </form>
                            <span v-if="s.status !== 'open'" class="civ-note" role="status">{{ t('c_jurisdictions.between_governments.settlement_closed', { state: plainState(s.status) }) }}</span>
                        </template>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip :tone="statusChip(s).tone" :icon="statusChip(s).icon">{{ statusChip(s).label }}</CivicChip>
                    </span>
                </li>
            </ul>
            <p v-if="busyId" class="civ-note" role="status">{{ t('c_jurisdictions.between_governments.working', 'Working…') }}</p>
            <p v-if="error && !busyId" class="field-error" role="alert">{{ error }}</p>
            <p v-if="notice && !busyId" class="civ-note" role="status">{{ notice }}</p>
            <HistoryPager
                v-if="settlements.length"
                :pages="pagination"
                :first="pagination.first"
                :only="['settlements', 'pagination']"
                cursor-key="border_cursor"
                :label="t('c_jurisdictions.between_governments.history_label', 'Border settlement history pages')"
            />
            <p class="civ-note frame-card-foot">
                {{ t('c_jurisdictions.between_governments.ratified_note', 'Once a settlement is ratified, every affected resident\'s home association is re-checked against the new boundary — rights re-attach automatically on the new side of the line. Nobody has to re-register.') }}
            </p>
        </FrameCard>

        <FrameCard :title="t('c_jurisdictions.between_governments.open_title', 'Open a border settlement')">
            <template v-if="viewer">
                <p>{{ t('c_jurisdictions.between_governments.open_body', 'A between-governments act. Name the two neighbouring places and the affected sub-jurisdictions whose residents decide.') }}</p>
                <form class="civ-form bg-open frame-card-foot" @submit.prevent="proposeBorder">
                    <label class="field" for="border-a">
                        <span class="field-label">{{ t('c_jurisdictions.between_governments.jurisdiction_a', 'Jurisdiction A') }}</span>
                        <input id="border-a" v-model="jurisdictionA" class="field-input" :placeholder="t('c_jurisdictions.between_governments.uuid_placeholder', 'UUID')" />
                    </label>
                    <label class="field" for="border-b">
                        <span class="field-label">{{ t('c_jurisdictions.between_governments.jurisdiction_b', 'Jurisdiction B') }}</span>
                        <input id="border-b" v-model="jurisdictionB" class="field-input" :placeholder="t('c_jurisdictions.between_governments.uuid_placeholder', 'UUID')" />
                    </label>
                    <label class="field" for="border-affected">
                        <span class="field-label">{{ t('c_jurisdictions.between_governments.affected_subs', 'Affected sub-jurisdictions') }}</span>
                        <textarea id="border-affected" v-model="affectedIds" class="field-input" rows="2" :placeholder="t('c_jurisdictions.between_governments.affected_placeholder', 'One or more UUIDs, comma or space separated')" />
                    </label>
                    <div class="civ-actions">
                        <button type="submit" class="btn btn--primary" :disabled="busyId === 'propose' || !jurisdictionA.trim() || !jurisdictionB.trim() || !affectedIds.trim()">{{ t('c_jurisdictions.between_governments.open_settlement', 'Open the settlement') }}</button>
                    </div>
                </form>
            </template>
            <p v-else class="civ-note">{{ t('c_jurisdictions.between_governments.signin_hint', 'Sign in with a current legislative seat to open a settlement, record a referendum, or adopt a boundary.') }}</p>
        </FrameCard>

        <FrameCard :title="t('c_jurisdictions.between_governments.servers_title', 'The servers behind this')" more="/operator/mesh" :more-label="t('c_jurisdictions.between_governments.servers_link', 'the server mesh')">
            <p>
                {{ t('c_jurisdictions.between_governments.servers_before', 'Different governments can run on different servers that find each other, agree who holds the master copy, and stay in sync. That plumbing has its own pages in the operator area: ') }}<a href="/operator/mesh">{{ t('c_jurisdictions.between_governments.servers_link', 'the server mesh') }}</a>.
            </p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.bg-row { flex-wrap: wrap; align-items: flex-start; }
.bg-steps { margin-block: var(--space-2); }
.bg-form { align-items: flex-end; margin-block-start: var(--space-2); }
.bg-num { inline-size: 9rem; }
.bg-open { max-inline-size: 32rem; }
</style>
