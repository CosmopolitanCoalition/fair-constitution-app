<script setup>
/**
 * Learn/LearnHome — every track, open to everyone (K-2, ruling A5), in the one frame.
 *
 * §5.0.2 rendered plainly: the page RECOMMENDS tracks by the roles you
 * hold; it never hides or refuses one. The recommendation note is the
 * standing form of the acquisition notice — informational, gating nothing.
 * Each track is one card: its progress (done of total) and its lessons as rows.
 */
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
// Lane owner-guide (W-0616): the guide for a new node owner opens on this page at ?guide=new-owner.
import OwnerGuide from '@/Components/Learn/OwnerGuide.vue';
import { OWNER_GUIDE_HREF, isOwnerGuideUrl } from '@/lib/ownerGuide.js';
// Lane learn-text (W-0520): the set-up guides of the assistant open on this page at ?guide=<slug>.
import AssistantSetupGuide from '@/Components/Learn/AssistantSetupGuide.vue';
import { SETUP_GUIDES, setupGuideForUrl, setupGuideHref } from '@/lib/assistantSetup.js';

defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, required: true },
    tracks: { type: Array, default: () => [] },
    recommended: { type: Array, default: () => [] },
});

const { t } = useI18n({ useScope: 'global' });

/* Recommended tracks first, then the rest; every track stays open to everyone. */
const orderedTracks = computed(() => [
    ...props.tracks.filter((tr) => props.recommended.includes(tr.key)),
    ...props.tracks.filter((tr) => !props.recommended.includes(tr.key)),
]);
const isRecommended = (track) => props.recommended.includes(track.key);
const doneCount = (track) => (track.modules ?? []).filter((m) => m.completed).length;
const firstOpen = (track) => (track.modules ?? []).find((m) => !m.completed) ?? null;

// Lane owner-guide (W-0616): true when the address asks for the guide for a new node owner.
const inertiaPage = usePage();
const ownerGuideOpen = computed(() => isOwnerGuideUrl(inertiaPage.url));
// Lane learn-text (W-0520): the set-up guide the address asks for, or null.
const setupGuide = computed(() => setupGuideForUrl(inertiaPage.url));
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_learn.ui.title')" :area="t('c_civic_frame.area_learning')">
        <template #intro>{{ t('c_learn.ui.intro') }}</template>
        <template v-if="ownerGuideOpen || setupGuide" #actions>
            <Link href="/learn" class="btn btn--ghost"><Icon name="graduation-cap" size="sm" />{{ t('c_civic_frame.rb_learn_all') }}</Link>
        </template>
        <template v-else #actions>
            <!-- Lane GF4: the guided flows, learnt by doing. -->
            <Link href="/learn/flows" class="btn btn--secondary"><Icon name="play" size="sm" />{{ t('c_flow_launch.link') }}</Link>
        </template>

        <!-- Lane owner-guide (W-0616): the guide for a new node owner replaces the track list. -->
        <FrameCard v-if="ownerGuideOpen" :title="t('c_personal.ogd_open')">
            <OwnerGuide />
        </FrameCard>
        <!-- Lane learn-text (W-0520): a set-up guide of the assistant replaces the track list. -->
        <FrameCard v-else-if="setupGuide" :title="t('c_personal.lrn_g_list')">
            <AssistantSetupGuide :guide="setupGuide" />
        </FrameCard>
        <template v-else>
            <FrameCard v-for="track in orderedTracks" :key="track.key" :title="t(track.title)" :more="`/learn/${track.key}`" :more-label="t('c_civic_frame.rb_learn_open_track')">
                <p class="civ-actions">
                    <CivicChip v-if="track.modules?.length && doneCount(track) === track.modules.length" tone="ok" icon="check">{{ t('c_civic_frame.rb_learn_track_done') }}</CivicChip>
                    <CivicChip v-else tone="info" icon="list-checks">{{ t('c_civic_frame.rb_learn_progress', { done: doneCount(track), total: track.modules?.length ?? 0 }) }}</CivicChip>
                    <CivicChip v-if="isRecommended(track)" tone="info" icon="award">{{ t('c_civic_frame.rb_learn_recommended') }}</CivicChip>
                </p>
                <p v-if="isRecommended(track)" class="civ-note">{{ t('c_learn.ui.notice') }}</p>
                <ul v-if="track.modules?.length" class="frame-list">
                    <li v-for="(m, i) in track.modules" :key="m.key">
                        <Link :href="`/learn/${track.key}/${m.key}`" class="frame-row">
                            <span class="civ-row-mark" aria-hidden="true">{{ i + 1 }}</span>
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ t(m.title) }}</span>
                                <span v-if="m.minutes" class="frame-row-s">{{ m.minutes }} {{ t('c_learn.ui.minutes') }}</span>
                            </span>
                            <span class="frame-row-end">
                                <CivicChip v-if="m.completed" tone="ok" icon="check">{{ t('c_learn.ui.completed') }}</CivicChip>
                                <CivicChip v-else-if="firstOpen(track)?.key === m.key" tone="info" icon="arrow-right">{{ t('c_civic_frame.rb_learn_next') }}</CivicChip>
                                <Icon name="chevron-right" size="sm" class="civ-row-chev" />
                            </span>
                        </Link>
                    </li>
                </ul>
                <EmptyState v-else icon="graduation-cap" :title="t('c_civic_frame.rb_learn_track_empty')" />
            </FrameCard>

            <FrameCard v-if="!tracks.length" :title="t('c_learn.ui.all_tracks')">
                <EmptyState icon="graduation-cap" :title="t('c_civic_frame.rb_learn_none_title')" :body="t('c_civic_frame.rb_learn_none_body')">
                    <Link href="/learn/manage" class="btn btn--secondary btn--sm">{{ t('c_civic_frame.rb_learn_manage') }}</Link>
                </EmptyState>
            </FrameCard>

            <FrameCard :title="t('c_learn.ui.learning_paths', 'Ways to learn')">
                <ul class="frame-list">
                    <li><Link href="/explore" class="frame-row"><span class="civ-row-mark" aria-hidden="true"><Icon name="users" size="sm" /></span><span class="frame-row-main"><span class="frame-row-t">{{ t('c_navigation.role-explorer', 'Explore civic roles') }}</span></span><Icon name="chevron-right" size="sm" class="civ-row-chev" /></Link></li>
                    <li><Link href="/journeys" class="frame-row"><span class="civ-row-mark" aria-hidden="true"><Icon name="list-checks" size="sm" /></span><span class="frame-row-main"><span class="frame-row-t">{{ t('c_learn.ui.guided_journeys', 'Guided journeys') }}</span></span><Icon name="chevron-right" size="sm" class="civ-row-chev" /></Link></li>
                    <li><Link href="/videos" class="frame-row"><span class="civ-row-mark" aria-hidden="true"><Icon name="play" size="sm" /></span><span class="frame-row-main"><span class="frame-row-t">{{ t('c_learn.ui.watch_videos', 'Watch videos') }}</span></span><Icon name="chevron-right" size="sm" class="civ-row-chev" /></Link></li>
                    <li><Link :href="OWNER_GUIDE_HREF" class="frame-row"><span class="civ-row-mark" aria-hidden="true"><Icon name="sliders" size="sm" /></span><span class="frame-row-main"><span class="frame-row-t">{{ t('c_personal.ogd_open') }}</span><span class="frame-row-s">{{ t('c_personal.ogd_open_hint') }}</span></span><Icon name="chevron-right" size="sm" class="civ-row-chev" /></Link></li>
                </ul>
            </FrameCard>

            <!-- Lane learn-text (W-0520): the set-up guides of the assistant. -->
            <FrameCard :title="t('c_personal.lrn_g_list')">
                <ul class="frame-list">
                    <li v-for="g in SETUP_GUIDES" :key="g.id">
                        <Link :href="setupGuideHref(g)" class="frame-row">
                            <span class="civ-row-mark" aria-hidden="true"><Icon name="message-square" size="sm" /></span>
                            <span class="frame-row-main"><span class="frame-row-t">{{ t(`c_personal.lrn_g_${g.id}_title`) }}</span></span>
                            <Icon name="chevron-right" size="sm" class="civ-row-chev" />
                        </Link>
                    </li>
                </ul>
            </FrameCard>
        </template>
    </CivicPage>
</template>
