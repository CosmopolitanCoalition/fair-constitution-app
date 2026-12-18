<script setup>
/**
 * Jurisdictions/Handover (authority-handover lane, W-0690): which node holds write authority over
 * one place, and the requests to move it. Anyone may read the page. A serving member of the
 * place's legislature opens the chamber vote. With no seated legislature, an operator of this
 * node decides on the board. The operator asks a linked node for the place, sends a waiting step
 * again, or undoes a handover the other node has not confirmed. Shown in the one frame
 * (CivicPage + FrameCards); every endpoint is unchanged.
 */
import { computed, ref } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Btn from '@/Components/Ui/Btn.vue';

defineOptions({ layout: AppShellV2 });
const { t, te } = useI18n({ useScope: 'global' });

const props = defineProps({
    view: { type: Object, required: true },
});

const page = usePage();
const status = computed(() => page.props.flash?.status ?? null);
const problem = computed(() => page.props.errors?.handover ?? page.props.errors?.reasons ?? page.props.errors?.peer_id ?? null);
const place = computed(() => props.view.place);

const asking = ref(false);
const ask = useForm({ peer_id: props.view.links?.[0]?.peer_id ?? '', reasons: '' });
const sendAsk = () => ask.post(`/jurisdictions/${place.value.slug}/handover/ask`, { preserveScroll: true, onSuccess: () => { asking.value = false; ask.reset('reasons'); } });

const busy = ref('');
const act = (id, what, data = {}) => {
    busy.value = id + what;
    router.post(`/handovers/${id}/${what}`, data, { preserveScroll: true, onFinish: () => { busy.value = ''; } });
};

const stateText = h => (te(`c_personal.ahv_state_${h.side}_${h.status}`) ? t(`c_personal.ahv_state_${h.side}_${h.status}`) : t('c_civic_frame.stage_unknown'));
const sideText = h => (h.side === 'holder' ? t('c_personal.ahv_side_holder', { node: h.node }) : t('c_personal.ahv_side_seeker', { node: h.node }));
const day = v => (v ? String(v).slice(0, 16).replace('T', ' ') : '');

/* The path of a handover: asked, decided, confirmed by the other node. */
const steps = computed(() => [
    { key: 'asked', label: t('c_civic_frame.rd_ho_step_asked') },
    { key: 'deciding', label: t('c_civic_frame.rd_ho_step_deciding') },
    { key: 'confirming', label: t('c_civic_frame.rd_ho_step_confirming') },
]);
const STEP = { asked: 'asked', deciding: 'deciding', sending: 'confirming', refused: 'deciding', failed: 'confirming', undone: 'confirming' };
const stepOf = h => STEP[h.status] ?? null;
const isDone = h => ['confirmed', 'held'].includes(h.status);
const isStopped = h => ['refused', 'failed', 'undone'].includes(h.status);
const tone = h => (isDone(h) ? 'ok' : isStopped(h) ? 'bad' : 'info');
</script>

<template>
    <CivicPage :title="t('c_personal.ahv_title', { name: place.name })" :area="t('c_civic_frame.area_places')">
        <template #intro>{{ t('c_personal.ahv_intro') }}</template>

        <p v-if="status" class="civ-note" role="status">{{ status }}</p>
        <p v-if="problem" class="field-error" role="alert">{{ problem }}</p>

        <FrameCard v-if="!view.ready" :title="t('c_personal.ahv_holder_title')">
            <EmptyState icon="info" :title="t('c_personal.ahv_not_ready')" />
        </FrameCard>

        <FrameCard :title="t('c_personal.ahv_holder_title')">
            <p>
                <CivicChip v-if="view.holder.here" tone="ok" icon="check">{{ t('c_civic_frame.rd_ho_here') }}</CivicChip>
                <CivicChip v-else tone="info" icon="globe">{{ t('c_civic_frame.rd_ho_elsewhere') }}</CivicChip>
            </p>
            <p class="frame-card-foot">{{ view.holder.here ? t('c_personal.ahv_holder_here', { node: view.holder.name }) : t('c_personal.ahv_holder_there', { node: view.holder.name }) }}</p>
            <p v-if="view.moving" class="civ-note">{{ t('c_personal.ahv_moving', { node: view.moving.to }) }}</p>
            <p class="civ-note">{{ view.decider === 'legislature' ? t('c_personal.ahv_decider_legislature') : t('c_personal.ahv_decider_board') }}</p>
        </FrameCard>

        <FrameCard :title="t('c_personal.ahv_ask_title')">
            <template v-if="view.can.ask">
                <p class="civ-note">{{ t('c_personal.ahv_ask_note') }}</p>
                <div v-if="!asking" class="civ-actions frame-card-foot">
                    <Btn variant="secondary" size="sm" @click="asking = true">{{ t('c_personal.ahv_ask_open') }}</Btn>
                </div>
                <div v-else class="civ-form ho-form frame-card-foot">
                    <label class="field-label" for="ahv-peer">{{ t('c_personal.ahv_ask_node') }}</label>
                    <select id="ahv-peer" v-model="ask.peer_id" class="field-input">
                        <option v-for="l in view.links" :key="l.peer_id" :value="l.peer_id">{{ l.name }}</option>
                    </select>
                    <label class="field-label" for="ahv-reasons">{{ t('c_personal.ahv_ask_reasons') }}</label>
                    <textarea id="ahv-reasons" v-model="ask.reasons" class="field-input" rows="4" maxlength="1000"></textarea>
                    <div class="civ-actions">
                        <Btn variant="primary" :disabled="ask.processing || !ask.peer_id || !ask.reasons.trim()" @click="sendAsk">{{ t('c_personal.ahv_ask_send') }}</Btn>
                        <Btn variant="ghost" @click="asking = false">{{ t('c_civic_frame.rd_cancel') }}</Btn>
                    </div>
                </div>
            </template>
            <p v-else class="civ-note">{{ t('c_civic_frame.rd_ho_ask_who') }}</p>
        </FrameCard>

        <FrameCard :title="t('c_personal.ahv_list_title')">
            <EmptyState v-if="!view.handovers.length" icon="info" :title="t('c_personal.ahv_list_empty')" />
            <ul v-else class="frame-list">
                <li v-for="h in view.handovers" :key="h.id" class="frame-row ho-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ sideText(h) }}</span>
                        <CivicSteps class="ho-steps" :steps="steps" :current="stepOf(h)" :finished="isDone(h)" :stopped="isStopped(h)" :label="t('c_civic_frame.rd_ho_steps_label')" />
                        <span class="frame-row-s">{{ t('c_personal.ahv_reasons', { reasons: h.reasons }) }}</span>
                        <span v-if="h.reason" class="frame-row-s">{{ h.reason }}</span>
                        <span class="frame-row-s">{{ t('c_personal.ahv_asked_at', { at: day(h.asked_at) }) }}</span>
                        <span v-if="h.decided_by" class="frame-row-s">{{ h.decided_by === 'legislature' ? t('c_personal.ahv_by_legislature') : t('c_personal.ahv_by_board') }}</span>
                        <span v-if="h.vote_open" class="frame-row-s">{{ t('c_personal.ahv_vote_open') }}</span>
                        <span v-if="h.board" class="frame-row-s">{{ t('c_personal.ahv_board_tally', h.board) }}</span>
                        <span v-if="h.waiting" class="frame-row-s">{{ t('c_personal.ahv_waiting') }}</span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip :tone="tone(h)">{{ stateText(h) }}</CivicChip>
                        <Btn v-if="h.can_vote" variant="primary" size="sm" :disabled="busy !== ''" @click="act(h.id, 'vote')">{{ t('c_personal.ahv_open_vote') }}</Btn>
                        <Btn v-if="h.can_board" variant="primary" size="sm" :disabled="busy !== ''" @click="act(h.id, 'board', { decision: 'yes' })">{{ t('c_personal.ahv_board_yes') }}</Btn>
                        <Btn v-if="h.can_board" variant="secondary" size="sm" :disabled="busy !== ''" @click="act(h.id, 'board', { decision: 'no' })">{{ t('c_personal.ahv_board_no') }}</Btn>
                        <Btn v-if="h.can_complete" variant="secondary" size="sm" :disabled="busy !== ''" @click="act(h.id, 'complete')">{{ t('c_personal.ahv_complete') }}</Btn>
                        <Btn v-if="h.can_undo" variant="secondary" size="sm" :disabled="busy !== ''" @click="act(h.id, 'undo')">{{ t('c_personal.ahv_undo') }}</Btn>
                    </span>
                </li>
            </ul>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.ho-row { flex-wrap: wrap; align-items: flex-start; }
.ho-steps { margin-block: var(--space-2); }
.ho-form { max-inline-size: 40rem; }
</style>
