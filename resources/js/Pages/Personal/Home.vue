<script setup>
/**
 * The one home page (W-0593). Every sign-in opens it, on every kind of screen.
 * In order: what is on right now, the Continue card, the person's main places as tiles,
 * and the community block when the community has something for this person.
 * The device mode sets the layout: one column on a phone, large tiles on a television and in a car.
 */
import { computed, onBeforeUnmount, onMounted } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import ContinueCard from '@/Components/Continue/ContinueCard.vue';
import FinishCard from '@/Components/Setup/FinishCard.vue';
import ContinueWatching from '@/Components/Jarvis/ContinueWatching.vue';
// Lane F1 (the one frame): this page is the home of the Me space.
import AccountsCard from '@/Components/Frame/AccountsCard.vue';
import SpacePages from '@/Components/Frame/SpacePages.vue';
import { useDeviceMode } from '@/lib/deviceMode';
import { homeLargeTiles, homeShowsCommunity, homeTilesFor } from '@/lib/homeTiles';
import { nextPollDelay } from '@/lib/pollBackoff';
import { parseTs } from '@/lib/workspaceApi';
import { WORKSPACE_TILES, pageHref } from '@/registry/surfaces.js';

const props = defineProps({
    /** The person's own values: events, tasks_open, mail_unread, questions. */
    now: { type: Object, default: null },
    /** What the community has for this person. Null hides the block. */
    community: { type: Object, default: null },
});

const { t, locale } = useI18n();
const page = usePage();
const { mode } = useDeviceMode();

/* The tiles and every address come from the page registry (registry/surfaces.js, TILE_MENU). */
const tiles = computed(() => homeTilesFor(mode.value, WORKSPACE_TILES, page.props.nodeKits?.off_paths));
const large = computed(() => homeLargeTiles(mode.value));
const showCommunity = computed(() => !!props.community && homeShowsCommunity(mode.value));
const todayHref = pageHref('home');
const residencyHref = pageHref('residency');
const here = pageHref('workspace-home');

const tm = v => parseTs(v).toLocaleTimeString(locale.value, { hour: 'numeric', minute: '2-digit' });
const day = v => parseTs(v).toLocaleDateString(locale.value, { weekday: 'short', day: 'numeric', month: 'short' });
const phaseText = phase => (phase === 'ranked_open' ? t('c_personal.ohm_vote_ranked') : t('c_personal.ohm_vote_approval'));

/* The page asks for its two values again while it is open. An answer that did not change, a slow
   answer or no answer makes the next wait longer (lib/pollBackoff.js). A hidden page does not ask. */
const BASE_MS = 30000;
let timer = null, wait = BASE_MS, seen = '', stopped = false;
function plan(ms) { clearTimeout(timer); if (!stopped) timer = setTimeout(ask, ms); }
function ask() {
    if (document.hidden) { plan(wait); return; }
    const started = Date.now();
    let ok = false;
    router.reload({
        only: ['now', 'community'], async: true, showProgress: false, preserveScroll: true,
        onSuccess: () => { ok = true; },
        onFinish: () => {
            const next = JSON.stringify([props.now, props.community]);
            wait = nextPollDelay(BASE_MS, wait, { ok, changed: next !== seen, tookMs: Date.now() - started });
            seen = next;
            plan(wait);
        },
    });
}
onMounted(() => { seen = JSON.stringify([props.now, props.community]); plan(BASE_MS); });
onBeforeUnmount(() => { stopped = true; clearTimeout(timer); });
</script>

<template>
    <PageScaffold :title="t('c_personal.ohm_title')">
        <template #intro>{{ t('c_personal.ohm_intro') }}</template>

        <div class="ohm" :class="{ 'ohm--large': large }" :data-home-mode="mode">
            <!-- W-0774: the Finish setting up card. It fetches its own state and hides when every step is done or skipped. -->
            <FinishCard />

            <section v-if="now" class="app-setting-card ohm-now" aria-labelledby="ohm-now">
                <h2 id="ohm-now">{{ t('c_personal.home_now') }}</h2>
                <p v-if="!now.events.length">{{ t('c_personal.home_free') }}</p>
                <ul v-else>
                    <li v-for="e in now.events" :key="e.id"><strong>{{ tm(e.starts_at) }}</strong> {{ e.title }}<span v-if="e.location" class="muted"> · {{ e.location }}</span></li>
                </ul>
                <p class="ohm-counts">
                    <span>{{ t('c_personal.home_tasks', { n: now.tasks_open }) }}</span>
                    <span>{{ t('c_personal.home_mail', { n: now.mail_unread }) }}</span>
                    <span>{{ t('c_personal.home_questions', { n: now.questions }) }}</span>
                </p>
            </section>

            <!-- The Continue card mounts here. The block takes no room while it is empty. -->
            <div class="ohm-continue" data-home-slot="continue"><ContinueCard /></div>
            <ContinueWatching :limit="6" />

            <nav class="ohm-tiles" :aria-label="t('c_personal.ohm_tiles')">
                <Link v-for="tile in tiles" :key="tile.id" :href="tile.href" class="ohm-tile">{{ t(tile.labelKey, tile.label) }}</Link>
            </nav>

            <AccountsCard />

            <section v-if="showCommunity" class="app-setting-card ohm-community" aria-labelledby="ohm-community">
                <h2 id="ohm-community">{{ t('c_personal.ohm_community') }}</h2>
                <p v-if="community.place">{{ t('c_personal.ohm_place', { place: community.place.name }) }}</p>
                <p v-else>{{ t('c_personal.ohm_claim_open') }} <Link :href="residencyHref">{{ t('c_personal.ohm_claim_link') }}</Link></p>
                <ul v-if="community.items.length">
                    <li v-for="item in community.items" :key="item.type + item.id">
                        <Link :href="item.href">
                            <template v-if="item.type === 'election'">{{ phaseText(item.phase) }}</template>
                            <template v-else>{{ t('c_personal.ohm_petition', { title: item.title }) }}</template>
                        </Link>
                        <span v-if="item.place" class="muted"> · {{ item.place }}</span>
                        <span v-if="item.type === 'election' && item.closes_at" class="muted"> · {{ t('c_personal.ohm_closes', { day: day(item.closes_at) }) }}</span>
                    </li>
                </ul>
                <p v-else-if="community.place">{{ t('c_personal.ohm_nothing_open') }}</p>
                <p><Link :href="todayHref" class="btn btn--secondary">{{ t('c_personal.ohm_community_more') }}</Link></p>
            </section>

            <p v-if="!large">
                <a v-if="!page.props.jarvis" class="btn btn--secondary" :href="'/jarvis/bar/on?to=' + here">{{ t('c_personal.jbar_on') }}</a>
                <a v-else class="btn btn--secondary" :href="'/jarvis/bar/off?to=' + here">{{ t('c_personal.jbar_off') }}</a>
            </p>

            <SpacePages space="me" />
        </div>
    </PageScaffold>
</template>

<style scoped>
.ohm { display: grid; gap: 1rem; }
.ohm-continue:empty { display: none; }
.ohm-counts { display: flex; flex-wrap: wrap; gap: 0.25rem 1.25rem; }
.ohm-tiles { display: grid; grid-template-columns: repeat(auto-fill, minmax(11rem, 1fr)); gap: 1rem; }
.ohm-tile { display: flex; align-items: center; justify-content: center; min-height: 7rem; border-radius: 1rem; border: 1px solid var(--gov-border, currentColor);
    background: var(--gov-surface, Canvas); color: inherit; text-decoration: none; font-size: 1.2rem; text-align: center; padding: 0.75rem; }
.ohm-tile:hover { border-color: var(--gov-primary, currentColor); }
.ohm-tile:focus-visible { outline: 3px solid var(--gov-focus, Highlight); outline-offset: 2px; }
/* A phone: one column, and a tile is a wide row a thumb reaches. */
.ohm[data-home-mode='phone'] .ohm-tiles { grid-template-columns: 1fr; gap: 0.5rem; }
.ohm[data-home-mode='phone'] .ohm-tile { min-height: 3.5rem; justify-content: flex-start; padding-inline: 1rem; }
/* A television and a car: a few large tiles. */
.ohm--large .ohm-tiles { grid-template-columns: repeat(auto-fit, minmax(16rem, 1fr)); gap: 1.5rem; }
.ohm--large .ohm-tile { min-height: 11rem; font-size: 1.8rem; border-width: 2px; }
.ohm[data-home-mode='car'] .ohm-tiles { grid-template-columns: repeat(2, 1fr); }
</style>
