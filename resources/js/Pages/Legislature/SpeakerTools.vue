<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Legislature/SpeakerTools — the Speaker's office, in the one frame (lane R4b).
 *
 * The neutral chair (who holds the office, what the office may do) · the doors to the
 * Speaker's work on other pages (live chamber, session, records, committees, oversight) ·
 * the record of every tie the Speaker broke · the removal proceedings the Speaker presides
 * · the member priorities queue. Everyone reads this page; the Speaker alone acts.
 */
import { computed } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import LegislatureWorkspaceNav from '@/Components/Legislature/LegislatureWorkspaceNav.vue';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FormCard from '@/Components/Surface/FormCard.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { legWords } from '@/Components/Community/legWords.js';

defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, required: true },
    workspace: { type: Object, required: true },
    legislature: { type: Object, required: true },
    speaker: { type: Object, required: true },
    readOnly: { type: Boolean, default: true },
    preview: { type: Boolean, default: false },
    tieBreaks: { type: Array, default: () => [] },
    priorities: { type: Array, default: () => [] },
    priorityPages: { type: Object, default: null },
    prioritySession: { type: Object, default: null },
    members: { type: Array, default: () => [] },
    pendingProceedings: { type: Array, default: () => [] },
    can: { type: Object, default: () => ({}) },
    urls: { type: Object, required: true },
});

const page = usePage();
const { t } = useI18n();
const lw = legWords(t);
const text = key => t('c_legislature_workspace.' + key);
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

const formMeta = (id) => props.surface.forms.find((f) => f.id === id);

function fmt(iso) {
    return iso ? localeFmt.dateTime(new Date(iso)) : noneWord();
}

/* The vote a tie was on, in words: "<kind> · <stage>" from the server. */
function voteContext(context) {
    const [kind, stage] = String(context ?? '').split(' · ');
    const kindWord = String(kind ?? '').replaceAll('_', ' ');
    return stage ? `${kindWord.charAt(0).toUpperCase()}${kindWord.slice(1)} · ${lw.stage(stage)}` : `${kindWord.charAt(0).toUpperCase()}${kindWord.slice(1)}`;
}
/* "adopted 5–4" from the server: the outcome in words, the numbers kept. */
function outcomeLine(outcome) {
    const [word, ...rest] = String(outcome ?? '').split(' ');
    return `${lw.outcome(word)} ${rest.join(' ')}`.trim();
}

/* ----------------------------------------------- the priorities queue -- */
const priorityForm = useForm({ session_id: '', member_id: '', text: '' });
function submitPriority() {
    priorityForm.session_id = props.prioritySession?.id ?? '';
    priorityForm.post(props.urls.priorities, {
        preserveScroll: true,
        onSuccess: () => priorityForm.reset(),
    });
}

const doors = computed(() => [
    { href: props.workspace.rooms, icon: 'message-square', key: 'chamber', t: t('c_civic_leg.sp_door_chamber'), s: t('c_civic_leg.sp_door_chamber_s') },
    { href: props.urls.session, icon: 'list-checks', key: 'session', t: t('c_civic_leg.sp_door_session'), s: t('c_civic_leg.sp_door_session_s') },
    { href: props.workspace.sessions, icon: 'book-open', key: 'records', t: t('c_civic_leg.sp_door_records'), s: t('c_civic_leg.sp_door_records_s') },
    { href: props.urls.committees, icon: 'users', key: 'committees', t: t('c_civic_leg.sp_door_committees'), s: t('c_civic_leg.sp_door_committees_s') },
    { href: props.urls.oversight, icon: 'shield', key: 'oversight', t: t('c_civic_leg.sp_door_oversight'), s: t('c_civic_leg.sp_door_oversight_s') },
].filter((d) => d.href));
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_legislature_workspace.speaker_tools.title', { name: legislature.name }, 'Speaker tools: {name}')">
        <template #intro>{{ t('c_civic_leg.sp_intro') }}</template>
        <template #about>
            <p>{{ t('c_civic_leg.sp_about') }}</p>
        </template>

        <LegislatureWorkspaceNav :workspace="workspace" active="speaker" />

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency" :title="t('c_civic_frame.refused_title')">{{ constitutionError }}</Banner>
        <Banner v-if="preview" tone="info" role="status" :title="t('c_legislature_workspace.speaker_tools.explore_title', 'Explore the Speaker’s role')">
            {{ t('c_legislature_workspace.speaker_tools.explore_body', 'Follow this office through the public chamber, live room and session records. Official actions use the current officeholder’s account.') }}
        </Banner>
        <Banner v-else-if="readOnly" tone="info" role="status" :title="t('c_legislature_workspace.speaker_tools.read_only_title', 'Read-only view')">
            {{ t('c_civic_leg.sp_read_only') }}
        </Banner>

        <div class="civ-split">
            <!-- ================================== the chair ============= -->
            <FrameCard :title="t('c_legislature_workspace.speaker_tools.neutral_chair', 'Neutral chair')">
                <p v-if="preview && workspace.hasSpeaker" class="civ-note">
                    {{ t('c_civic_leg.sp_find') }}
                    <Link :href="workspace.chamber">{{ t('c_legislature_workspace.speaker_tools.chamber_roster', 'chamber roster') }}</Link>
                </p>
                <p v-else class="sp-who">
                    <span class="frame-row-t">{{ speaker.name }}</span>
                    <CivicChip tone="info" icon="landmark">{{ t('c_civic_leg.sp_speaker') }}</CivicChip>
                    <CivicChip v-if="speaker.is_viewer" tone="ok" icon="user">{{ t('c_legislature_workspace.speaker_tools.you', 'you') }}</CivicChip>
                </p>
                <ul class="frame-list frame-card-foot">
                    <li class="frame-row"><span class="civ-row-mark" aria-hidden="true"><Icon name="lock" size="sm" /></span><span class="frame-row-main"><span class="frame-row-t">{{ t('c_civic_leg.sp_rule_neutral') }}</span></span></li>
                    <li class="frame-row"><span class="civ-row-mark" aria-hidden="true"><Icon name="vote" size="sm" /></span><span class="frame-row-main"><span class="frame-row-t">{{ t('c_civic_leg.sp_rule_ties') }}</span></span></li>
                    <li class="frame-row"><span class="civ-row-mark" aria-hidden="true"><Icon name="users" size="sm" /></span><span class="frame-row-main"><span class="frame-row-t">{{ t('c_civic_leg.sp_rule_count') }}</span></span></li>
                </ul>
            </FrameCard>

            <!-- ================================== the work =============== -->
            <FrameCard :title="t('c_legislature_workspace.speaker_tools.follow_work', 'Follow the Speaker’s work')">
                <ul class="frame-list">
                    <li v-for="door in doors" :key="door.key">
                        <Link :href="door.href" class="frame-row">
                            <span class="civ-row-mark" aria-hidden="true"><Icon :name="door.icon" size="sm" /></span>
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ door.t }}</span>
                                <span class="frame-row-s">{{ door.s }}</span>
                            </span>
                            <span class="civ-row-chev" aria-hidden="true">›</span>
                        </Link>
                    </li>
                </ul>
            </FrameCard>
        </div>

        <div v-if="!preview" class="civ-split">
            <!-- ============================== ties broken =============== -->
            <FrameCard :title="t('c_legislature_workspace.speaker_tools.tiebreak_record', 'Tie-break record')">
                <p><CivicChip tone="muted" icon="vote">{{ t('c_legislature_workspace.speaker_tools.this_term', { n: tieBreaks.length }, '{n} this term') }}</CivicChip></p>
                <p class="civ-note">{{ t('c_civic_leg.sp_ties_note') }}</p>
                <ul v-if="tieBreaks.length" class="frame-list frame-card-foot" :aria-label="t('c_legislature_workspace.speaker_tools.tiebreak_caption', 'Speaker tie-breaking votes')">
                    <li v-for="tb in tieBreaks" :key="tb.vote_id" class="frame-row sp-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ voteContext(tb.context) }}</span>
                            <span class="frame-row-s">{{ t('c_civic_leg.sp_tied_at', { tally: tb.tally }) }} · {{ outcomeLine(tb.outcome) }} · {{ fmt(tb.at) }}</span>
                            <span v-if="tb.explanation" class="frame-row-s">{{ tb.explanation }}</span>
                        </span>
                        <span class="frame-row-end">
                            <CivicChip tone="info" icon="landmark">{{ t('c_civic_leg.sp_cast', { value: lw.cast(tb.cast) }) }}</CivicChip>
                            <Link v-if="tb.vote_href" :href="tb.vote_href" class="btn btn--ghost btn--sm">{{ t('c_civic_leg.sp_open_bill') }}</Link>
                        </span>
                    </li>
                </ul>
                <EmptyState v-else icon="check" :title="t('c_legislature_workspace.speaker_tools.no_tie', 'No tie has needed breaking this term.')" />
            </FrameCard>

            <!-- ============================== presiding ================= -->
            <FrameCard :title="t('c_civic_leg.sp_presiding_title')">
                <p class="civ-note">{{ t('c_civic_leg.sp_presiding_note') }}</p>
                <ul v-if="pendingProceedings.length" class="frame-list frame-card-foot">
                    <li v-for="proceeding in pendingProceedings" :key="proceeding.id" class="frame-row sp-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ lw.removalKind(proceeding.kind) }}: {{ proceeding.subject }}</span>
                            <span class="sp-chips"><CivicChip tone="info" icon="clock">{{ lw.removalStatus(proceeding.status) }}</CivicChip></span>
                            <span v-if="proceeding.presiding_blocked && speaker.is_viewer" class="frame-row-s">
                                <CivicChip tone="warn" icon="alert-triangle">{{ t('c_civic_leg.sp_own_case') }}</CivicChip>
                            </span>
                        </span>
                        <span class="frame-row-end">
                            <a :href="urls.oversight" class="btn btn--ghost btn--sm">{{ t('c_civic_leg.sp_preside') }}</a>
                        </span>
                    </li>
                </ul>
                <EmptyState v-else icon="check" :title="t('c_legislature_workspace.speaker_tools.no_proceedings', 'No removal proceedings are pending.')" />
            </FrameCard>
        </div>

        <!-- ================================== the priorities ============= -->
        <FrameCard v-if="!preview" :title="t('c_civic_leg.sp_priorities_title')">
            <p class="civ-note">{{ t('c_civic_leg.sp_priorities_note') }}</p>
            <ul v-if="priorities.length" class="frame-list frame-card-foot" :aria-label="t('c_legislature_workspace.speaker_tools.priorities_caption', 'Facilitated member priorities')">
                <li v-for="row in priorities" :key="row.id" class="frame-row sp-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ row.text }}</span>
                        <span class="frame-row-s">{{ row.who }}<template v-if="row.session_no"> · {{ t('c_legislature_workspace.speaker_tools.target_session', { n: row.session_no }, 'Target: session {n}') }}</template></span>
                    </span>
                    <span v-if="row.agenda_status" class="frame-row-end"><CivicChip tone="muted" icon="list-checks">{{ lw.session(row.agenda_status) }}</CivicChip></span>
                </li>
            </ul>
            <EmptyState v-else icon="list-checks" :title="t('c_legislature_workspace.speaker_tools.no_priorities', 'No priorities facilitated yet.')" :body="t('c_civic_leg.sp_priorities_empty')" />
            <nav v-if="priorityPages?.older || priorityPages?.newer" class="civ-actions frame-card-foot" :aria-label="text('priority_pages')">
                <Link v-if="priorityPages.newer" :href="priorityPages.newer" class="btn btn--ghost btn--sm">{{ text('newer') }}</Link>
                <Link v-if="priorityPages.older" :href="priorityPages.older" class="btn btn--ghost btn--sm">{{ text('older') }}</Link>
            </nav>

            <template v-if="!readOnly">
                <div v-if="can.facilitate && prioritySession && formMeta('F-SPK-006')" class="frame-card-foot sp-block">
                    <FormCard :form="formMeta('F-SPK-006')" :inertia-form="priorityForm" :submit-label="t('c_legislature_workspace.speaker_tools.add_agenda', 'Add to next agenda')" @submit="submitPriority">
                        <p class="civ-note">
                            {{ t('c_legislature_workspace.speaker_tools.target_session', { n: prioritySession.session_no }, 'Target: session {n}') }}
                            · {{ lw.session(prioritySession.status) }}
                        </p>
                        <Field :label="t('c_legislature_workspace.speaker_tools.field_member', 'Member')" :error="priorityForm.errors.member_id" required>
                            <template #control="{ id, invalid, describedBy }">
                                <select :id="id" v-model="priorityForm.member_id" class="select" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy">
                                    <option value="" disabled>{{ t('c_civic_leg.ov_choose') }}</option>
                                    <option v-for="member in members" :key="member.id" :value="member.id">{{ member.name }}</option>
                                </select>
                            </template>
                        </Field>
                        <Field :label="t('c_legislature_workspace.speaker_tools.field_priority', 'Priority')" :error="priorityForm.errors.text ?? priorityForm.errors.constitution" required>
                            <template #control="{ id, invalid, describedBy }">
                                <textarea :id="id" v-model="priorityForm.text" class="field-input" rows="2" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                            </template>
                        </Field>
                    </FormCard>
                </div>
                <EmptyState v-else icon="clock" :title="t('c_civic_leg.sp_no_session')" :body="t('c_civic_leg.sp_no_session_body')">
                    <a :href="urls.session" class="btn btn--secondary btn--sm">{{ t('c_civic_leg.sp_call_session') }}</a>
                </EmptyState>
            </template>
            <p v-else class="civ-note frame-card-foot">{{ t('c_civic_leg.sp_who_facilitates') }}</p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.sp-who { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; margin: 0; }
.sp-row { align-items: flex-start; }
.sp-chips { display: flex; flex-wrap: wrap; gap: var(--space-1); margin-block-start: var(--space-1); }
.sp-block { display: block; }
</style>
