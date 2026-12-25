<script setup>
/**
 * Economy/HelpDetail — one request for help, in the one frame (CivicPage + FrameCards).
 * Endpoints unchanged: POST /economy/help/{id}/{publish|withdraw|resolve},
 * /responses, /responses/{response}/{accept|withdraw}.
 */
import { computed } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Field from '@/Components/Ui/Field.vue';
import Btn from '@/Components/Ui/Btn.vue';
import { formatWhen as formatWhenRaw } from '@/lib/money.js';

defineOptions({ layout: AppShellV2 });
const { t, locale } = useI18n();
const formatWhen = (iso) => formatWhenRaw(iso, locale.value);
const props = defineProps({
    surface: { type: Object, default: null },
    assistance: { type: Object, required: true },
    isOwner: { type: Boolean, default: false },
    canParticipate: { type: Boolean, default: false },
    participationNotice: { type: String, default: null },
    canPublish: { type: Boolean, default: false },
    canWithdraw: { type: Boolean, default: false },
    canResolve: { type: Boolean, default: false },
    canRespond: { type: Boolean, default: false },
    responses: { type: Object, default: () => ({ data: [], previous: null, next: null }) },
});
const page = usePage();
const reply = useForm(`help-response:${page.props.auth?.user?.id ?? 'session'}:${props.assistance.id}`, { message: '' });
const action = useForm({});
const busy = computed(() => action.processing || reply.processing);
const errors = computed(() => [...new Set(Object.values(page.props.errors ?? {}))]);
const status = computed(() => ({ open: t('c_economy.help_detail.status_open', 'Waiting for offers of help'), matched: t('c_economy.help_detail.status_matched', 'Helper selected'), resolved: t('c_economy.help_detail.status_resolved', 'Completed'), withdrawn: t('c_economy.help_detail.status_withdrawn', 'Withdrawn'), closed: t('c_economy.help_detail.status_closed', 'Closed') }[props.assistance.status] ?? t('c_economy.help_detail.status_recorded', 'Recorded')));
const statusTone = computed(() => ({ open: 'info', matched: 'ok', resolved: 'ok', withdrawn: 'muted', closed: 'muted' }[props.assistance.status] ?? 'muted'));
const responseStatus = value => ({ offered: t('c_economy.help_detail.resp_offered', 'Offer of help'), pending: t('c_economy.help_detail.resp_offered', 'Offer of help'), accepted: t('c_economy.help_detail.resp_accepted', 'Selected helper'), selected: t('c_economy.help_detail.resp_accepted', 'Selected helper'), withdrawn: t('c_economy.help_detail.resp_withdrawn', 'Offer withdrawn'), declined: t('c_economy.help_detail.resp_declined', 'Not selected') }[value] ?? t('c_economy.help_detail.resp_recorded', 'Response recorded'));
const responseTone = value => ({ offered: 'info', pending: 'info', accepted: 'ok', selected: 'ok', withdrawn: 'muted', declined: 'muted' }[value] ?? 'muted');

/* The life of a request: open, a helper chosen, completed. A withdrawn or closed request stops where it was. */
const steps = computed(() => [
    { key: 'open', label: t('c_economy.help_detail.status_open', 'Waiting for offers of help') },
    { key: 'matched', label: t('c_economy.help_detail.status_matched', 'Helper selected') },
    { key: 'resolved', label: t('c_economy.help_detail.status_resolved', 'Completed') },
]);
const stepCurrent = computed(() => (['open', 'matched'].includes(props.assistance.status) ? props.assistance.status : 'open'));
const stepFinished = computed(() => props.assistance.status === 'resolved');
const stepStopped = computed(() => ['withdrawn', 'closed'].includes(props.assistance.status));

function change(kind, response = null) {
    if (busy.value) return;
    const base = `/economy/help/${props.assistance.id}`;
    action.post(response ? `${base}/responses/${response.id}/${kind}` : `${base}/${kind}`, { preserveScroll: true });
}
function respond() {
    if (busy.value || !props.canRespond) return;
    reply.post(`/economy/help/${props.assistance.id}/responses`, { preserveScroll: true, onSuccess: () => reply.reset() });
}
</script>

<template>
    <CivicPage :surface="surface" :title="assistance.title" :area="t('c_civic_frame.area_market')">
        <template #intro>{{ status }}</template>
        <template #actions>
            <CivicChip :tone="statusTone">{{ status }}</CivicChip>
            <Link :href="isOwner ? '/economy/help?tab=mine' : '/economy/help'" class="btn btn--ghost btn--sm">{{ isOwner ? t('c_economy.help_detail.my_requests', 'My requests') : t('c_economy.help_detail.requests_for_help', 'Requests for help') }}</Link>
        </template>

        <Banner v-if="page.props.flash?.status" tone="info" role="status">{{ page.props.flash.status }}</Banner>
        <Banner v-if="errors.length" tone="emergency" role="alert"><p v-for="error in errors" :key="error">{{ error }}</p></Banner>
        <p v-if="busy" class="civ-note" role="status">{{ t('c_economy.help_detail.saving', 'Saving…') }}</p>

        <FrameCard :title="t('c_economy.help_detail.the_request', 'The request')">
            <CivicSteps :steps="steps" :current="stepCurrent" :finished="stepFinished" :stopped="stepStopped" :label="t('c_civic_frame.rd_help_steps_label')" />
            <p class="civ-note frame-card-foot">{{ assistance.privacy === 'public' ? t('c_economy.help_detail.vis_public', 'Public request') : assistance.privacy === 'private' ? t('c_economy.help_detail.vis_private', 'Private request') : t('c_economy.help_detail.vis_restricted', 'Restricted request') }}<template v-if="assistance.created_at"> · {{ formatWhen(assistance.created_at) }}</template></p>
            <p class="hd-body">{{ assistance.need }}</p>
            <p v-if="canPublish" class="civ-note">{{ t('c_economy.help_detail.publish_note', 'This draft is visible only to you. Publishing makes its title and description visible in the public market so people can offer help.') }}</p>
            <p v-if="canResolve" class="civ-note">{{ t('c_economy.help_detail.resolve_note', 'Mark completed when the help has been provided. This records the outcome; it does not transfer money or sign an agreement.') }}</p>
            <div v-if="canPublish || canResolve || canWithdraw" class="civ-actions frame-card-foot">
                <Btn v-if="canPublish" :disabled="busy" @click="change('publish')">{{ t('c_economy.help_detail.publish_publicly', 'Publish request publicly') }}</Btn>
                <Btn v-if="canResolve" :disabled="busy" @click="change('resolve')">{{ t('c_economy.help_detail.mark_completed', 'Mark completed') }}</Btn>
                <Btn v-if="canWithdraw" variant="secondary" :disabled="busy" @click="change('withdraw')">{{ t('c_economy.help_detail.withdraw_request', 'Withdraw request') }}</Btn>
            </div>
        </FrameCard>

        <FrameCard v-if="canRespond" :title="t('c_economy.help_detail.offer_to_help', 'Offer to help')">
            <form class="civ-form" @submit.prevent="respond">
                <Field :label="t('c_economy.help_detail.offer_label', 'Your offer of help')" required :error="reply.errors.message" :hint="t('c_economy.help_detail.offer_hint', 'Describe what you can do and when. Only you and the requester can read this reply.')">
                    <template #control="{ id, describedBy, invalid }"><textarea :id="id" v-model="reply.message" class="field-input" rows="4" maxlength="5000" required :aria-describedby="describedBy" :aria-invalid="invalid" /></template>
                </Field>
                <div class="civ-actions">
                    <Btn type="submit" :disabled="busy">{{ reply.processing ? t('c_economy.help_detail.sending', 'Sending…') : t('c_economy.help_detail.send_offer', 'Send offer of help') }}</Btn>
                </div>
            </form>
        </FrameCard>
        <FrameCard v-else-if="!isOwner && !canParticipate" :title="t('c_economy.help_detail.offer_to_help', 'Offer to help')">
            <p class="civ-note">
                {{ participationNotice || t('c_civic_frame.rd_help_who_may') }}
                <Link href="/economy/wallet" class="prose-link">{{ t('c_economy.help_detail.open_my_wallet', 'Open my wallet') }}</Link>
            </p>
        </FrameCard>

        <FrameCard :title="isOwner ? t('c_economy.help_detail.offers_of_help', 'Offers of help') : t('c_economy.help_detail.my_response', 'My response')">
            <EmptyState v-if="!responses.data.length" icon="info" :title="isOwner ? t('c_economy.help_detail.no_responses', 'No responses on this page.') : t('c_economy.help_detail.no_response_you', 'You have no response on this page.')" />
            <ul v-else class="frame-list">
                <li v-for="response in responses.data" :key="response.id" class="frame-row hd-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ responseStatus(response.status) }}</span>
                        <span v-if="response.created_at" class="frame-row-s">{{ formatWhen(response.created_at) }}</span>
                        <span class="hd-body">{{ response.message }}</span>
                        <span v-if="response.canAccept" class="civ-note">{{ t('c_economy.help_detail.accept_note', 'Selecting this offer closes the request to other helpers until it is completed or the selected helper withdraws.') }}</span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip :tone="responseTone(response.status)">{{ responseStatus(response.status) }}</CivicChip>
                        <Btn v-if="response.canAccept" size="sm" :disabled="busy" @click="change('accept', response)">{{ t('c_economy.help_detail.choose_helper', 'Choose this helper') }}</Btn>
                        <Btn v-if="response.canWithdraw" size="sm" variant="secondary" :disabled="busy" @click="change('withdraw', response)">{{ t('c_economy.help_detail.withdraw_my_offer', 'Withdraw my offer') }}</Btn>
                    </span>
                </li>
            </ul>
            <nav v-if="responses.previous || responses.next" class="civ-actions frame-card-foot" :aria-label="t('c_economy.help_detail.response_pages', 'Response pages')">
                <Link v-if="responses.previous" :href="responses.previous" rel="prev" class="btn btn--ghost btn--sm">{{ t('c_economy.help_detail.previous_responses', 'Previous responses') }}</Link>
                <Link v-if="responses.next" :href="responses.next" rel="next" class="btn btn--ghost btn--sm">{{ t('c_economy.help_detail.next_responses', 'Next responses') }}</Link>
            </nav>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.hd-body { white-space: pre-wrap; overflow-wrap: anywhere; }
.hd-row { flex-wrap: wrap; align-items: flex-start; }
</style>
