<script setup>
/**
 * The one home page (W-0593). Every sign-in opens it, on every kind of screen.
 * In order: what is on right now, the Continue card, the person's main places as tiles,
 * and the community block when the community has something for this person.
 * Work row W-0579: this is the one start page. It has three parts: my day (this file), my community
 * (?part=community) and this screen (?part=display). A car shows my day only.
 * The device mode sets the layout: one column on a phone, large tiles on a television and in a car.
 */
import { computed, onBeforeUnmount, onMounted } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import ContinueCard from '@/Components/Continue/ContinueCard.vue';
import SetupRow from '@/Components/Setup/SetupRow.vue';
import ContinueWatching from '@/Components/Jarvis/ContinueWatching.vue';
// Lane F1 (the one frame): this page is the home of the Me space.
import AccountsCard from '@/Components/Frame/AccountsCard.vue';
import SpacePages from '@/Components/Frame/SpacePages.vue';
import { useDeviceMode } from '@/lib/deviceMode';
import { homeLargeTiles, homeShowsCommunity, homeTilesFor } from '@/lib/homeTiles';
import { nextPollDelay } from '@/lib/pollBackoff';
import { parseTs } from '@/lib/workspaceApi';
import { WORKSPACE_TILES, pageHref } from '@/registry/surfaces.js';
import Icon from '@/Components/Ui/Icon.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { spaceOfUrl } from '@/lib/spaces.js';
// Lane GF8: the guides offered to the person now (Learn by doing, at most three).
import FlowOffers from '@/Components/Flows/FlowOffers.vue';
import PageParts from '@/Components/Frame/PageParts.vue';
import CommunityToday from '@/Components/Home/CommunityToday.vue';
import DisplayToday from '@/Components/Home/DisplayToday.vue';
import { HOME_PARTS } from '@/lib/pageParts.js';
import CarSayIt from '@/Components/Ui/CarSayIt.vue'; // lane F29-W3: "Say it" in a car, through the frame's voice button

/* The values of the community part and of the screen part go to the part as they come. */
defineOptions({ inheritAttrs: false });
const props = defineProps({
    /** 'me', 'community' or 'display'. */
    part: { type: String, default: 'me' },
    /** The person's own values: events, tasks_open, mail_unread, questions. */
    now: { type: Object, default: null },
    /** What the community has for this person. Null hides the block. */
    community: { type: Object, default: null },
});

const { t, locale } = useI18n();
const page = usePage();
const { mode } = useDeviceMode();

/* The tiles and every address come from the page registry (registry/surfaces.js, TILE_MENU). */
const tiles = computed(() => homeTilesFor(mode.value, WORKSPACE_TILES, page.props.nodeKits?.off_paths)
    .map((tile) => ({ ...tile, space: spaceOfUrl(tile.href) === 'none' ? 'me' : spaceOfUrl(tile.href) })));
/* Lane R1: the three counts of "Right now", each a row that opens its page. */
const counts = computed(() => props.now ? [
    { key: 'tasks', n: props.now.tasks_open, label: t('c_personal.home_tasks', { n: props.now.tasks_open }), href: pageHref('workspace-tasks'), icon: 'list-checks' },
    { key: 'mail', n: props.now.mail_unread, label: t('c_personal.home_mail', { n: props.now.mail_unread }), href: pageHref('workspace-inbox'), icon: 'mail' },
    { key: 'questions', n: props.now.questions, label: t('c_personal.home_questions', { n: props.now.questions }), href: pageHref('workspace-questions'), icon: 'info' },
] : []);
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
onMounted(() => { if (props.part !== 'me') return; seen = JSON.stringify([props.now, props.community]); plan(BASE_MS); });
onBeforeUnmount(() => { stopped = true; clearTimeout(timer); });
</script>

<template>
    <CommunityToday v-if="part === 'community'" v-bind="$attrs"><template #parts><PageParts :parts="HOME_PARTS" current="community" /></template></CommunityToday>
    <DisplayToday v-else-if="part === 'display'" v-bind="$attrs"><template #parts><PageParts :parts="HOME_PARTS" current="display" /></template></DisplayToday>
    <MePage v-else :title="t('c_frame.pg_me_home', 'Today')">
        <template #intro>{{ t('c_personal.ohm_intro') }}</template>
        <template v-if="mode !== 'car'" #tabs><PageParts :parts="HOME_PARTS" current="me" /></template>
        <template v-if="!large" #actions>
            <a v-if="!page.props.jarvis" class="btn btn--ghost btn--sm" :href="'/jarvis/bar/on?to=' + here"><Icon name="message-square" size="sm" />{{ t('c_me.voice_layer_on') }}</a>
            <a v-else class="btn btn--ghost btn--sm" :href="'/jarvis/bar/off?to=' + here" aria-pressed="true"><Icon name="message-square" size="sm" />{{ t('c_me.voice_layer_off') }}</a>
        </template>

        <div class="ohm" :class="{ 'ohm--large': large }" :data-home-mode="mode">
            <!-- Lane F29-W3: in a car the home is today and the voice: "Say it" first, no video, no account or setup lists. -->
            <CarSayIt :example="t('c_me.car_ex_today')" />
            <div class="frame-grid">
                <section v-if="now" class="frame-card ohm-now" aria-labelledby="ohm-now">
                    <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="clock" size="sm" /></span><h2 id="ohm-now">{{ t('c_personal.home_now') }}</h2>
                        <Link :href="pageHref('workspace-calendar')" class="frame-card-more">{{ t('c_frame.open') }}<span class="visually-hidden"> {{ t('c_personal.home_now') }}</span></Link></div>
                    <EmptyState v-if="!now.events.length" icon="clock" :title="t('c_personal.home_free')" :body="t('c_me.home_free_body')">
                        <Link :href="pageHref('workspace-calendar')" class="btn btn--ghost btn--sm">{{ t('c_me.home_add_event') }}</Link>
                    </EmptyState>
                    <ul v-else class="frame-list">
                        <li v-for="e in now.events" :key="e.id" class="frame-row">
                            <span class="frame-chip"><Icon name="clock" size="sm" />{{ tm(e.starts_at) }}</span>
                            <span class="frame-row-main"><span class="frame-row-t">{{ e.title }}</span><span v-if="e.location" class="frame-row-s">{{ e.location }}</span></span>
                        </li>
                    </ul>
                    <ul class="frame-list ohm-counts">
                        <li v-for="c in counts" :key="c.key">
                            <Link :href="c.href" class="frame-row">
                                <Icon :name="c.icon" size="sm" />
                                <span class="frame-row-main"><span class="frame-row-t">{{ c.label }}</span></span>
                                <span class="frame-chip" :class="c.n > 0 ? 'frame-chip--info' : 'frame-chip--muted'"><Icon :name="c.n > 0 ? 'arrow-right' : 'check'" size="sm" />{{ c.n > 0 ? t('c_frame.open') : t('c_me.none_now') }}</span>
                            </Link>
                        </li>
                    </ul>
                </section>

                <!-- The Continue card mounts here. The block takes no room while it is empty. -->
                <div class="ohm-continue" data-home-slot="continue"><ContinueCard /></div>

                <AccountsCard class="car-hide" />

                <section v-if="showCommunity" class="frame-card ohm-community" aria-labelledby="ohm-community">
                    <div class="frame-card-head"><span class="frame-mk sp-community" aria-hidden="true"><Icon name="landmark" size="sm" /></span><h2 id="ohm-community">{{ t('c_personal.ohm_community') }}</h2></div>
                    <p v-if="community.place">{{ t('c_personal.ohm_place', { place: community.place.name }) }}</p>
                    <p v-else>{{ t('c_personal.ohm_claim_open') }} <Link :href="residencyHref">{{ t('c_personal.ohm_claim_link') }}</Link></p>
                    <ul v-if="community.items.length" class="frame-list">
                        <li v-for="item in community.items" :key="item.type + item.id">
                            <Link :href="item.href" class="frame-row">
                                <span class="frame-row-main">
                                    <span class="frame-row-t">
                                        <template v-if="item.type === 'election'">{{ phaseText(item.phase) }}</template>
                                        <template v-else>{{ t('c_personal.ohm_petition', { title: item.title }) }}</template>
                                    </span>
                                    <span v-if="item.place || (item.type === 'election' && item.closes_at)" class="frame-row-s">
                                        <template v-if="item.place">{{ item.place }}</template><template v-if="item.place && item.type === 'election' && item.closes_at"> · </template><template v-if="item.type === 'election' && item.closes_at">{{ t('c_personal.ohm_closes', { day: day(item.closes_at) }) }}</template>
                                    </span>
                                </span>
                                <Icon name="chevron-right" size="sm" />
                            </Link>
                        </li>
                    </ul>
                    <p v-else-if="community.place" class="muted">{{ t('c_personal.ohm_nothing_open') }}</p>
                    <div class="frame-card-foot"><Link :href="todayHref" class="btn btn--secondary btn--sm">{{ t('c_personal.ohm_community_more') }}</Link></div>
                </section>
            </div>

            <!-- Lane GF8: Learn by doing. The guides the box offers for what the person does now. Nothing offered: nothing drawn. -->
            <FlowOffers />

            <!-- The home is for today: what is on now comes first. Setup is one compact row below it
                 (W-0774 count). It hides when every step is closed, when the person hides it, and
                 while the About you notice shows. The full list is the overview /setup/stage/all. -->
            <SetupRow class="car-hide" />

            <ContinueWatching class="car-hide" :limit="6" />

            <section class="ohm-places" aria-labelledby="ohm-tiles">
                <h2 id="ohm-tiles" class="ohm-h2">{{ t('c_personal.ohm_tiles') }}</h2>
                <ul class="me-tiles ohm-tiles">
                    <li v-for="tile in tiles" :key="tile.id">
                        <Link :href="tile.href" class="me-tile ohm-tile">
                            <span class="frame-mk" :class="'sp-' + tile.space" aria-hidden="true"><Icon :name="tile.icon" size="sm" /></span>
                            <span>{{ t(tile.labelKey, tile.label) }}</span>
                        </Link>
                    </li>
                </ul>
            </section>

            <SpacePages class="car-hide" space="me" />
        </div>
    </MePage>
</template>

<style scoped>
.ohm { display: grid; gap: var(--space-5); }
.ohm-continue:empty { display: none; }
.ohm-now .frame-list + .ohm-counts { margin-block-start: var(--space-3); border-block-start: 1px solid var(--gov-border); }
.ohm-h2 { margin: 0 0 var(--space-3); font-size: var(--text-lg); }
/* A television and a car: a few large tiles, read across the room or at a glance. */
.ohm--large .ohm-tile { min-block-size: calc(var(--frame-target, 3rem) * 2.5); font-size: var(--text-xl); border-width: 2px; }
.ohm[data-home-mode='car'] .ohm-tiles { grid-template-columns: repeat(2, minmax(0, 1fr)); }
.ohm[data-home-mode='phone'] .ohm-tiles { grid-template-columns: minmax(0, 1fr); }
</style>
