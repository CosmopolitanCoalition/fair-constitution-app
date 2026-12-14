<script setup>
/**
 * Jurisdictions/Handover (authority-handover lane, W-0690): which node holds write authority over
 * one place, and the requests to move it. Anyone may read the page. A serving member of the
 * place's legislature opens the chamber vote (F-LEG-049). With no seated legislature, an operator
 * of this node decides on the board (F-LEG-050). The operator asks a linked node for the place,
 * sends a waiting step again, or undoes a handover the other node has not confirmed.
 */
import { computed, ref } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Card from '@/Components/Ui/Card.vue';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n({ useScope: 'global' });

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

const stateText = h => t(`c_personal.ahv_state_${h.side}_${h.status}`);
const sideText = h => (h.side === 'holder' ? t('c_personal.ahv_side_holder', { node: h.node }) : t('c_personal.ahv_side_seeker', { node: h.node }));
const day = v => (v ? String(v).slice(0, 16).replace('T', ' ') : '');
</script>

<template>
    <Head :title="t('c_personal.ahv_title', { name: place.name })" />

    <div class="stack" style="gap: var(--space-4)">
        <header>
            <p class="eyebrow"><Link :href="`/jurisdictions/${place.slug}`">{{ place.name }}</Link></p>
            <h1>{{ t('c_personal.ahv_title', { name: place.name }) }}</h1>
            <p class="page-intro">{{ t('c_personal.ahv_intro') }}</p>
        </header>

        <p v-if="status" class="gloss" role="status">{{ status }}</p>
        <p v-if="problem" class="gloss" role="alert" style="color: var(--status-danger-fg)">{{ problem }}</p>

        <p v-if="!view.ready" class="muted">{{ t('c_personal.ahv_not_ready') }}</p>

        <Card as="section" :title="t('c_personal.ahv_holder_title')">
            <p>{{ view.holder.here ? t('c_personal.ahv_holder_here', { node: view.holder.name }) : t('c_personal.ahv_holder_there', { node: view.holder.name }) }}</p>
            <p v-if="view.moving" class="muted">{{ t('c_personal.ahv_moving', { node: view.moving.to }) }}</p>
            <p class="muted">{{ view.decider === 'legislature' ? t('c_personal.ahv_decider_legislature') : t('c_personal.ahv_decider_board') }}</p>
        </Card>

        <Card v-if="view.can.ask" as="section" :title="t('c_personal.ahv_ask_title')">
            <p class="muted">{{ t('c_personal.ahv_ask_note') }}</p>
            <Btn v-if="!asking" variant="secondary" size="sm" @click="asking = true">{{ t('c_personal.ahv_ask_open') }}</Btn>
            <div v-else class="stack" style="gap: var(--space-2)">
                <label class="field-label" for="ahv-peer">{{ t('c_personal.ahv_ask_node') }}</label>
                <select id="ahv-peer" v-model="ask.peer_id" class="field-input">
                    <option v-for="l in view.links" :key="l.peer_id" :value="l.peer_id">{{ l.name }}</option>
                </select>
                <label class="field-label" for="ahv-reasons">{{ t('c_personal.ahv_ask_reasons') }}</label>
                <textarea id="ahv-reasons" v-model="ask.reasons" class="field-input" rows="4" maxlength="1000"></textarea>
                <Btn variant="primary" :disabled="ask.processing || !ask.peer_id || !ask.reasons.trim()" @click="sendAsk">{{ t('c_personal.ahv_ask_send') }}</Btn>
            </div>
        </Card>

        <Card as="section" :title="t('c_personal.ahv_list_title')">
            <p v-if="!view.handovers.length" class="muted">{{ t('c_personal.ahv_list_empty') }}</p>
            <ul v-else class="stack" style="gap: var(--space-3); list-style: none; padding: 0">
                <li v-for="h in view.handovers" :key="h.id" class="stack" style="gap: var(--space-1)">
                    <strong>{{ sideText(h) }}</strong>
                    <span>{{ stateText(h) }}</span>
                    <span class="muted">{{ t('c_personal.ahv_reasons', { reasons: h.reasons }) }}</span>
                    <span v-if="h.reason" class="muted">{{ h.reason }}</span>
                    <span class="muted">{{ t('c_personal.ahv_asked_at', { at: day(h.asked_at) }) }}</span>
                    <span v-if="h.decided_by" class="muted">{{ h.decided_by === 'legislature' ? t('c_personal.ahv_by_legislature') : t('c_personal.ahv_by_board') }}</span>
                    <span v-if="h.vote_open" class="muted">{{ t('c_personal.ahv_vote_open') }}</span>
                    <span v-if="h.board" class="muted">{{ t('c_personal.ahv_board_tally', h.board) }}</span>
                    <span v-if="h.waiting" class="muted">{{ t('c_personal.ahv_waiting') }}</span>
                    <div class="row" style="gap: var(--space-2); flex-wrap: wrap">
                        <Btn v-if="h.can_vote" variant="primary" size="sm" :disabled="busy !== ''" @click="act(h.id, 'vote')">{{ t('c_personal.ahv_open_vote') }}</Btn>
                        <Btn v-if="h.can_board" variant="primary" size="sm" :disabled="busy !== ''" @click="act(h.id, 'board', { decision: 'yes' })">{{ t('c_personal.ahv_board_yes') }}</Btn>
                        <Btn v-if="h.can_board" variant="secondary" size="sm" :disabled="busy !== ''" @click="act(h.id, 'board', { decision: 'no' })">{{ t('c_personal.ahv_board_no') }}</Btn>
                        <Btn v-if="h.can_complete" variant="secondary" size="sm" :disabled="busy !== ''" @click="act(h.id, 'complete')">{{ t('c_personal.ahv_complete') }}</Btn>
                        <Btn v-if="h.can_undo" variant="secondary" size="sm" :disabled="busy !== ''" @click="act(h.id, 'undo')">{{ t('c_personal.ahv_undo') }}</Btn>
                    </div>
                </li>
            </ul>
        </Card>
    </div>
</template>
