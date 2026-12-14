<script setup>
/**
 * Learn/LearnHome — every track, open to everyone (contract
 * mockups/v3/learn/learn-home.html; K-2, ruling A5).
 *
 * §5.0.2 rendered plainly: the page RECOMMENDS tracks by the roles you
 * hold; it never hides or refuses one. The recommendation banner is the
 * standing form of the acquisition notice — informational, gating nothing.
 */
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Card from '@/Components/Ui/Card.vue';
import Icon from '@/Components/Ui/Icon.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
// Lane owner-guide (W-0616): the guide for a new node owner opens on this page at ?guide=new-owner.
import { usePage } from '@inertiajs/vue3';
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

const recommendedTracks = computed(() =>
    props.tracks.filter((tr) => props.recommended.includes(tr.key)));
const otherTracks = computed(() =>
    props.tracks.filter((tr) => !props.recommended.includes(tr.key)));

// Lane owner-guide (W-0616): true when the address asks for the guide for a new node owner.
const inertiaPage = usePage();
const ownerGuideOpen = computed(() => isOwnerGuideUrl(inertiaPage.url));
// Lane learn-text (W-0520): the set-up guide the address asks for, or null.
const setupGuide = computed(() => setupGuideForUrl(inertiaPage.url));
</script>

<template>
    <PageScaffold :surface="surface" :title="t('c_learn.ui.title')">
        <template #intro>{{ t('c_learn.ui.intro') }}</template>

        <!-- Lane owner-guide (W-0616): the guide for a new node owner replaces the track list. -->
        <template v-if="ownerGuideOpen">
            <Link href="/learn" class="btn"><Icon name="graduation-cap" size="sm" />{{ t('c_personal.ogd_back') }}</Link>
            <OwnerGuide />
        </template>
        <!-- Lane learn-text (W-0520): a set-up guide of the assistant replaces the track list. -->
        <template v-else-if="setupGuide">
            <Link href="/learn" class="btn"><Icon name="graduation-cap" size="sm" />{{ t('c_personal.lrn_g_back') }}</Link>
            <AssistantSetupGuide :guide="setupGuide" />
        </template>
        <template v-else>
        <nav class="learning-paths" :aria-label="t('c_learn.ui.learning_paths', 'Ways to learn')">
            <Link href="/explore" class="btn"><Icon name="users" size="sm" />{{ t('c_navigation.role-explorer', 'Explore civic roles') }}</Link>
            <Link href="/journeys" class="btn"><Icon name="list-checks" size="sm" />{{ t('c_learn.ui.guided_journeys', 'Guided journeys') }}</Link>
            <Link href="/videos" class="btn"><Icon name="play" size="sm" />{{ t('c_learn.ui.watch_videos', 'Watch videos') }}</Link>
            <Link :href="OWNER_GUIDE_HREF" class="btn" :title="t('c_personal.ogd_open_hint')"><Icon name="sliders" size="sm" />{{ t('c_personal.ogd_open') }}</Link>
        </nav>
        <!-- Lane learn-text (W-0520): the set-up guides of the assistant. -->
        <nav class="learning-paths" :aria-label="t('c_personal.lrn_g_list')">
            <Link v-for="g in SETUP_GUIDES" :key="g.id" :href="setupGuideHref(g)" class="btn"><Icon name="message-square" size="sm" />{{ t(`c_personal.lrn_g_${g.id}_title`) }}</Link>
        </nav>

        <section v-if="recommendedTracks.length" aria-labelledby="rec-h" class="stack">
            <h2 id="rec-h">{{ t('c_learn.ui.recommended') }}</h2>
            <Banner tone="info">{{ t('c_learn.ui.notice') }}</Banner>
            <Card v-for="track in recommendedTracks" :key="track.key">
                <h3>
                    <Link :href="`/learn/${track.key}`">{{ t(track.title) }}</Link>
                </h3>
                <ul class="lesson-list">
                    <li v-for="m in track.modules" :key="m.key" class="lesson-row">
                        <Link :href="`/learn/${track.key}/${m.key}`" class="lesson-title">{{ t(m.title) }}</Link>
                        <span v-if="m.minutes" class="lesson-meta">{{ m.minutes }} {{ t('c_learn.ui.minutes') }}</span>
                        <StatusBadge v-if="m.completed" tone="success">{{ t('c_learn.ui.completed') }}</StatusBadge>
                    </li>
                </ul>
            </Card>
        </section>

        <section aria-labelledby="tracks-h" class="stack">
            <h2 id="tracks-h">{{ t('c_learn.ui.all_tracks') }}</h2>
            <p v-if="!tracks.length" class="gloss">
                {{ t('c_learn.ui.nothing_published', 'Nothing is published yet — training content arrives with the world\'s curriculum.') }}
            </p>
            <Card v-for="track in otherTracks" :key="track.key">
                <h3>
                    <Link :href="`/learn/${track.key}`">{{ t(track.title) }}</Link>
                </h3>
                <ul class="lesson-list">
                    <li v-for="m in track.modules" :key="m.key" class="lesson-row">
                        <Link :href="`/learn/${track.key}/${m.key}`" class="lesson-title">{{ t(m.title) }}</Link>
                        <span v-if="m.minutes" class="lesson-meta">{{ m.minutes }} {{ t('c_learn.ui.minutes') }}</span>
                        <StatusBadge v-if="m.completed" tone="success">{{ t('c_learn.ui.completed') }}</StatusBadge>
                    </li>
                </ul>
            </Card>
        </section>
        </template>

    </PageScaffold>
</template>

<style scoped>
.learning-paths { display: flex; flex-wrap: wrap; gap: .75rem; }
</style>
