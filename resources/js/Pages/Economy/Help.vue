<script setup>
/**
 * Economy/Help — give and find help, in the one frame (CivicPage + FrameCards).
 * Endpoints unchanged: GET /economy/help?tab=…, POST /economy/help.
 */
import { computed } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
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
    tab: { type: String, default: 'public' },
    requests: { type: Object, default: () => ({ data: [], previous: null, next: null }) },
    canParticipate: { type: Boolean, default: false },
    participationNotice: { type: String, default: null },
});
const page = usePage();
const form = useForm(`help-request:${page.props.auth?.user?.id ?? 'session'}`, { title: '', need: '', privacy: 'private' });
const tabs = computed(() => [{ key: 'public', label: t('c_economy.help.tab_public', 'Find a request') }, { key: 'mine', label: t('c_economy.help.tab_mine', 'My requests') }, { key: 'responding', label: t('c_economy.help.tab_responding', 'My offers of help') }]);
const errors = computed(() => [...new Set(Object.values(page.props.errors ?? {}))]);
const statusLabel = value => ({ open: t('c_economy.help.status_open', 'Open'), matched: t('c_economy.help.status_matched', 'Helper selected'), resolved: t('c_economy.help.status_resolved', 'Completed'), withdrawn: t('c_economy.help.status_withdrawn', 'Withdrawn'), closed: t('c_economy.help.status_closed', 'Closed') }[value] ?? t('c_economy.help.status_recorded', 'Recorded'));
const statusTone = value => ({ open: 'info', matched: 'ok', resolved: 'ok', withdrawn: 'muted', closed: 'muted' }[value] ?? 'muted');
const visLabel = value => (value === 'public' ? t('c_economy.help.vis_public', 'Public') : value === 'private' ? t('c_economy.help.vis_private', 'Private') : t('c_economy.help.vis_restricted', 'Restricted'));
const activeLabel = computed(() => tabs.value.find(item => item.key === props.tab)?.label ?? t('c_economy.help.requests_fallback', 'Requests'));
function create() {
    if (!props.canParticipate || form.processing) return;
    form.post('/economy/help', { onSuccess: () => form.reset() });
}
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_economy.help.title', 'Give & find help')" :area="t('c_civic_frame.area_market')">
        <template #intro>{{ t('c_economy.help.intro', 'Ask for support, offer your time or skills, and agree with someone on the help they need.') }}</template>
        <template #actions>
            <Link href="/economy/market?tab=assistance" class="btn btn--ghost btn--sm">{{ t('c_economy.help.back_label', 'Market requests') }}</Link>
        </template>

        <Banner v-if="page.props.flash?.status" tone="info" role="status">{{ page.props.flash.status }}</Banner>
        <Banner v-if="errors.length" tone="emergency" role="alert"><p v-for="error in errors" :key="error">{{ error }}</p></Banner>

        <FrameCard :title="t('c_economy.help.ask_for_help', 'Ask for help')">
            <template v-if="canParticipate">
                <details class="hp-details">
                    <summary>{{ t('c_economy.help.write_a_request', 'Write a request') }}</summary>
                    <form class="civ-form" @submit.prevent="create">
                        <Field :label="t('c_economy.help.request_title_label', 'Request title')" required :error="form.errors.title">
                            <template #control="{ id, describedBy, invalid }"><input :id="id" v-model="form.title" class="field-input" maxlength="160" required :aria-describedby="describedBy" :aria-invalid="invalid" /></template>
                        </Field>
                        <Field :label="t('c_economy.help.need_label', 'What help do you need?')" required :error="form.errors.need" :hint="t('c_economy.help.need_hint', 'Describe the task, timing and what a helper should know.')">
                            <template #control="{ id, describedBy, invalid }"><textarea :id="id" v-model="form.need" class="field-input" rows="5" maxlength="10000" required :aria-describedby="describedBy" :aria-invalid="invalid" /></template>
                        </Field>
                        <Field :label="t('c_economy.help.privacy_label', 'Who can see this request?')" :error="form.errors.privacy">
                            <template #control="{ id, describedBy }"><select :id="id" v-model="form.privacy" class="field-input" :aria-describedby="describedBy"><option value="private">{{ t('c_economy.help.privacy_private', 'Only me — save a draft') }}</option><option value="public">{{ t('c_economy.help.privacy_public', 'Public — people can offer help') }}</option></select></template>
                        </Field>
                        <p class="civ-note">{{ t('c_economy.help.privacy_note', 'Public requests are visible in the market. Replies are private between the requester and each person offering help. You can publish a draft later.') }}</p>
                        <div class="civ-actions">
                            <Btn type="submit" :disabled="form.processing">{{ form.processing ? t('c_economy.help.saving', 'Saving…') : form.privacy === 'public' ? t('c_economy.help.publish_request', 'Publish request') : t('c_economy.help.save_private_draft', 'Save private draft') }}</Btn>
                        </div>
                    </form>
                </details>
            </template>
            <template v-else>
                <p class="civ-note">
                    <template v-if="participationNotice">{{ participationNotice }} </template>
                    <template v-else>{{ t('c_civic_frame.rd_help_who_may') }} </template>
                    <Link href="/economy/wallet" class="prose-link">{{ t('c_economy.help.open_my_wallet', 'Open my wallet') }}</Link>
                </p>
            </template>
        </FrameCard>

        <FrameCard :title="activeLabel">
            <nav class="civ-actions hp-tabs" :aria-label="t('c_economy.help.workspace_nav', 'Help workspace')">
                <Link v-for="item in tabs" :key="item.key" :href="`/economy/help?tab=${item.key}`" class="btn btn--sm" :class="tab === item.key ? 'btn--primary' : 'btn--ghost'" :aria-current="tab === item.key ? 'page' : undefined">{{ item.label }}</Link>
            </nav>
            <EmptyState v-if="!requests.data.length" icon="info" :title="t('c_economy.help.no_requests', 'No requests on this page.')" :body="tab === 'responding' ? t('c_civic_frame.rd_help_responding_empty') : ''">
                <Link v-if="tab !== 'public'" href="/economy/help?tab=public" class="btn btn--secondary btn--sm">{{ t('c_economy.help.tab_public', 'Find a request') }}</Link>
            </EmptyState>
            <ul v-else class="frame-list">
                <li v-for="request in requests.data" :key="request.id" class="frame-row">
                    <span class="frame-row-main">
                        <Link :href="request.href" class="frame-row-t">{{ request.title }}</Link>
                        <span class="frame-row-s">{{ visLabel(request.privacy) }}<template v-if="request.created_at"> · {{ formatWhen(request.created_at) }}</template></span>
                        <span class="frame-row-s hp-need">{{ request.need }}</span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip :tone="statusTone(request.status)">{{ statusLabel(request.status) }}</CivicChip>
                    </span>
                </li>
            </ul>
            <nav v-if="requests.previous || requests.next" class="civ-actions frame-card-foot" :aria-label="t('c_economy.help.request_pages', 'Request pages')">
                <Link v-if="requests.previous" :href="requests.previous" rel="prev" class="btn btn--ghost btn--sm">{{ t('c_economy.help.previous_requests', 'Previous requests') }}</Link>
                <Link v-if="requests.next" :href="requests.next" rel="next" class="btn btn--ghost btn--sm">{{ t('c_economy.help.next_requests', 'Next requests') }}</Link>
            </nav>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.hp-details > summary { cursor: pointer; font-weight: 600; min-block-size: var(--frame-target); display: flex; align-items: center; }
.hp-details > summary:focus-visible { outline: 3px solid var(--gov-accent); outline-offset: 3px; }
.hp-tabs { margin-block-end: var(--space-3); }
.hp-need { white-space: pre-wrap; overflow-wrap: anywhere; display: -webkit-box; -webkit-line-clamp: 3; line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; }
</style>
