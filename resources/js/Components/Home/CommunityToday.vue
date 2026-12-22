<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Home/CommunityToday: the live "today" of a resident, the community part of the one start page
 * (/workspace?part=community, work row W-0579; the old address /civic leads there).
 *
 * Everything renders from server facts via the `feed` prop (TodayFeedService, a
 * deferred prop): live proceedings in the viewer's places, the community calendar
 * and the latest public-record heads. The residency card leads while the claim is
 * unsettled. The rights chips, the places the person belongs to and the record
 * counts follow. The elections and petitions props stay wired (the feed presents
 * them). Endpoints and props are unchanged; this is presentation only.
 */
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import AdmChip from '@/Components/Ui/AdmChip.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Icon from '@/Components/Ui/Icon.vue';
import ThresholdMeter from '@/Components/Ui/ThresholdMeter.vue';
// W-0828: the made-up government of the node's own place, while the display demo is active.
import DemoDisplayBands from '@/Components/Demo/DemoDisplayBands.vue';

defineOptions({ inheritAttrs: false }); // the start page hands over every page value; the undeclared ones stay off the page
const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    /** TodayFeedService — {rows, total, calendar, record}. */
    feed: {
        type: Object,
        default: () => ({ rows: [], total: 0, calendar: [], record: [] }),
    },
    claim: { type: Object, default: null },
    machine: { type: Array, default: () => [] },
    associations: { type: Array, default: () => [] },
    stats: { type: Object, required: true },
    /** Presented inside the feed now — props stay wired. */
    elections: { type: Array, default: () => [] },
    petitions: { type: Array, default: () => [] },
    /** Emergency banner slot — dormant (the shell-wide banner is the live one). */
    emergency: { type: Object, default: null },
    /** W-0828: {place, demo, load_href} while the display demo is active, else null. */
    demo: { type: Object, default: null },
});

const page = usePage();
/* The feed is a deferred prop: the page paints first, the feed arrives in a second request. */
const feedLoaded = computed(() => page.props.feed !== undefined);
const roles = computed(() => page.props.auth?.roles ?? []);
const flash = computed(() => page.props.flash?.status ?? null);

/* A role gates actions only; here it only picks which rights sentence to show. */
const isVoter = computed(() => roles.value.includes('R-04'));
const hasClaim = computed(() => props.claim !== null);
const claimActive = computed(() => props.claim?.status === 'active');

/** The residency card leads when a claim is open or nothing associates yet. */
const showResidencyCard = computed(() => hasClaim.value || props.associations.length === 0);

/* The claim's path in words (HomeController::claimMachine), as on the residency page. */
const CLAIM_WORD = {
    declared: () => t('c_civic_frame.res_declared'),
    ping_monitoring: () => t('c_civic_frame.res_monitoring'),
    threshold_met: () => t('c_civic_frame.res_threshold_met'),
    verified: () => t('c_civic_frame.res_verified'),
    active: () => t('c_civic_frame.res_active'),
};
const claimSteps = computed(() => props.machine.map((key) => ({ key, label: CLAIM_WORD[key] ? CLAIM_WORD[key]() : t('c_civic_frame.stage_unknown') })));
const claimCurrent = computed(() => (props.machine.includes(props.claim?.status) ? props.claim.status : null));

const feedRows = computed(() => props.feed?.rows ?? []);
const feedRecord = computed(() => props.feed?.record ?? []);
const total = computed(() => props.feed?.total ?? 0);
const pageTitle = computed(() =>
    total.value > 0
        ? t('c_civic.home.page_title_count', {
            count: total.value,
            unit: total.value === 1 ? t('c_civic.home.thing', 'thing') : t('c_civic.home.things', 'things'),
        })
        : t('c_civic.home.page_title', 'Home'),
);

/* Feed row icon by kind. */
const KIND_ICONS = {
    election: 'vote',
    session: 'landmark',
    hearing: 'users',
    petition: 'file-text',
    referendum: 'refresh-cw',
};
const kindIcon = (kind) => KIND_ICONS[kind] ?? 'landmark';

/* The server's pill tone as a chip tone and icon, so the state never rests on colour. */
const PILL = {
    live: { tone: 'ok', icon: 'play' },
    vote: { tone: 'info', icon: 'vote' },
    wait: { tone: 'muted', icon: 'clock' },
    info: { tone: 'info', icon: 'info' },
};
const pillOf = (pill) => PILL[pill?.tone] ?? { tone: 'muted', icon: 'minus' };

/**
 * Countdown text for a row target — computed once at render, no intervals:
 * 'closes in 2d 4h' / 'opens in 38m' / 'closing now'.
 */
const countdown = (target) => {
    if (!target?.iso) return null;
    const ms = new Date(target.iso).getTime() - Date.now();
    if (ms <= 0) return target.kind === 'opensAt' ? t('c_civic.home.opening_now', 'opening now') : t('c_civic.home.closing_now', 'closing now');
    const verb = target.kind === 'opensAt' ? t('c_civic.home.opens', 'opens') : t('c_civic.home.closes', 'closes');
    const totalMin = Math.floor(ms / 60000);
    const d = Math.floor(totalMin / 1440);
    const h = Math.floor((totalMin % 1440) / 60);
    const m = totalMin % 60;
    const parts = [];
    if (d) parts.push(`${d}d`);
    if (h) parts.push(`${h}h`);
    if (m || !parts.length) parts.push(`${m}m`);
    return t('c_civic.home.countdown', { verb, parts: parts.join(' ') });
};

/** Calendar rows grouped into their server-computed day buckets, in order. */
const calendarDays = computed(() => {
    const days = [];
    for (const event of props.feed?.calendar ?? []) {
        let bucket = days.find((d) => d.day === event.day);
        if (!bucket) {
            bucket = { day: event.day, events: [] };
            days.push(bucket);
        }
        bucket.events.push(event);
    }
    return days;
});

const eventTime = (iso) => {
    if (!iso) return '';
    return localeFmt.dateTime(new Date(iso), {
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
};

const recordDate = (iso) => {
    if (!iso) return '';
    return localeFmt.date(new Date(iso), { year: 'numeric', month: 'short', day: 'numeric' });
};

/* A public-record kind in words (the words of the public record page); an unknown kind reads "Record". */
const RECORD_KIND = {
    registration: () => t('c_system.public_records.kind_registration', 'Registration'),
    residency: () => t('c_system.public_records.kind_residency', 'Residency'),
    participation: () => t('c_system.public_records.kind_participation', 'Participation'),
    statement: () => t('c_system.public_records.kind_statement', 'Statement'),
    vote: () => t('c_system.public_records.kind_vote', 'Vote'),
    bill: () => t('c_system.public_records.kind_bill', 'Bill'),
    act: () => t('c_system.public_records.kind_act', 'Act'),
    minutes: () => t('c_system.public_records.kind_minutes', 'Minutes'),
    opinion: () => t('c_system.public_records.kind_opinion', 'Opinion'),
    certification: () => t('c_system.public_records.kind_certification', 'Certification'),
    testimony: () => t('c_system.public_records.kind_testimony', 'Testimony'),
    violation: () => t('c_system.public_records.kind_violation', 'Violation'),
    correction: () => t('c_system.public_records.kind_correction', 'Correction'),
};
const recordKind = (k) => (RECORD_KIND[k] ? RECORD_KIND[k]() : t('c_system.public_records.kind_other', 'Record'));
</script>

<template>
    <CivicPage :surface="surface" :title="pageTitle" :area="t('c_civic_frame.area_civic')">
        <template #intro>
            {{ t('c_civic.home.intro', 'Everything live in the places you live, each one a tap away.') }}
        </template>
        <template #actions>
            <Link href="/civic/petitions" class="btn btn--ghost">{{ t('c_civic_frame.ra_home_petitions') }}</Link>
            <Link href="/civic/record" class="btn btn--ghost">{{ t('c_civic.home.open_my_record', 'Open my record') }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_civic_frame.ra_home_about') }}</p>
        </template>

        <!-- The parts of the start page. -->
        <slot name="parts" />

        <!-- Emergency banner slot — dormant (the shell-wide banner is the live one). -->
        <Banner v-if="emergency" tone="emergency" :title="emergency.title">
            {{ emergency.body }}
        </Banner>

        <Banner v-if="flash" tone="info">{{ flash }}</Banner>

        <!-- W-0828: the display demo for the node's own place. -->
        <section v-if="demo" class="frame-card" aria-labelledby="demo-home-h" data-demo-display-home>
            <div class="frame-card-head">
                <h2 id="demo-home-h">{{ demo.place ? t('c_demo.demo_title_home', { place: demo.place.name }) : t('c_demo.demo_title_home_none') }}</h2>
            </div>
            <template v-if="!demo.place">
                <p>{{ t('c_demo.demo_home_no_place') }}</p>
                <p><Link :href="demo.load_href">{{ t('c_demo.demo_home_load_place') }}</Link></p>
            </template>
            <template v-else>
                <p v-if="!demo.demo">{{ t('c_demo.demo_home_real_legislature', { place: demo.place.name }) }}</p>
                <p v-if="demo.place.href">
                    <Link :href="demo.place.href">
                        {{ t('c_demo.demo_open_place', { place: demo.place.name }) }}
                        <Icon name="arrow-right" size="sm" />
                    </Link>
                </p>
                <DemoDisplayBands v-if="demo.demo" :demo="demo.demo" />
            </template>
        </section>

        <!-- Residency (the top card while unsettled) -->
        <FrameCard v-if="showResidencyCard" :title="t('c_civic.home.residency', 'Residency')" more="/civic/residency" :more-label="t('c_civic.home.open_residency', 'Open residency')">
            <EmptyState v-if="!hasClaim" icon="map-pin" :title="t('c_civic_frame.ra_home_no_claim_title')" :body="t('c_civic_frame.ra_home_no_claim_body')">
                <Link href="/civic/residency" class="btn btn--primary">{{ t('c_civic.home.say_where', 'Say where you live') }}</Link>
            </EmptyState>
            <template v-else>
                <CivicSteps :steps="claimSteps" :current="claimCurrent" :finished="claimActive" :stopped="['superseded', 'lapsed'].includes(claim.status)" :label="t('c_civic_frame.res_steps_label')" />
                <dl class="civ-facts ra-gap">
                    <dt>{{ t('c_civic_frame.ra_home_declared') }}</dt>
                    <dd>{{ claim.jurisdiction?.name ?? t('c_civic_frame.not_yet') }}</dd>
                </dl>
                <ThresholdMeter
                    v-if="!claimActive"
                    class="ra-gap"
                    :value="claim.qualifying_days"
                    :max="claim.threshold"
                    :threshold="claim.threshold"
                    :label="t('c_civic.home.qualifying_label', 'Qualifying days toward the residency threshold')"
                >
                    {{ t('c_civic.home.qualifying_days', { done: claim.qualifying_days, threshold: claim.threshold }) }}
                </ThresholdMeter>
                <p v-else class="ra-gap">
                    {{ t('c_civic.home.verified_associated', { count: associations.length, plural: associations.length === 1 ? '' : 's' }) }}
                </p>
            </template>
        </FrameCard>

        <!-- Live in your places -->
        <FrameCard :title="t('c_civic.home.live_here', 'Live in your places')">
            <p class="civ-note">{{ t('c_civic_frame.ra_home_rail') }}</p>
            <p v-if="!feedLoaded" class="civ-note ra-gap" role="status">{{ t('c_civic.home.feed_loading') }}</p>
            <ul v-else-if="feedRows.length" class="frame-list ra-gap">
                <li v-for="row in feedRows" :key="row.id">
                    <div class="frame-row ra-row">
                        <span class="civ-row-mark" aria-hidden="true"><Icon :name="kindIcon(row.kind)" size="sm" /></span>
                        <span class="frame-row-main">
                            <Link :href="row.href" class="frame-row-t">{{ row.title }}</Link>
                            <span class="frame-row-s">{{ row.what }}</span>
                            <span v-if="row.part" class="frame-row-s">{{ row.part }}</span>
                        </span>
                        <span class="frame-row-end ra-end">
                            <CivicChip :tone="pillOf(row.pill).tone" :icon="pillOf(row.pill).icon">{{ row.pill?.label }}</CivicChip>
                            <span v-if="countdown(row.target)" class="civ-note">{{ countdown(row.target) }}</span>
                        </span>
                    </div>
                </li>
            </ul>
            <EmptyState v-else icon="landmark" :title="t('c_civic.home.nothing_live', 'Nothing is live in your places right now')" :body="t('c_civic.home.galleries_open', 'The galleries stay open, and anything that starts will appear here.')">
                <Link href="/jurisdictions" class="btn btn--secondary">{{ t('c_civic_frame.ra_home_browse_places') }}</Link>
            </EmptyState>
        </FrameCard>

        <!-- Community calendar -->
        <FrameCard :title="t('c_civic.home.calendar_title', 'Community calendar')">
            <p class="civ-note">{{ t('c_civic.home.calendar_lede', "What's coming up in the places you belong to.") }}</p>
            <p v-if="!feedLoaded" class="civ-note ra-gap" role="status">{{ t('c_civic.home.feed_loading') }}</p>
            <EmptyState v-else-if="calendarDays.length === 0" icon="clock" :title="t('c_civic_frame.ra_home_cal_empty_title')" :body="t('c_civic_frame.ra_home_cal_empty_body')" />
            <div v-for="bucket in calendarDays" :key="bucket.day" class="ra-gap">
                <h3 class="ra-day">{{ bucket.day }}</h3>
                <ul class="frame-list">
                    <li v-for="event in bucket.events" :key="`${event.title}-${event.at}`">
                        <Link class="frame-row" :href="event.href">
                            <span class="civ-row-mark" aria-hidden="true"><Icon name="clock" size="sm" /></span>
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ event.title }}</span>
                                <span class="frame-row-s">{{ event.where }} · {{ eventTime(event.at) }}</span>
                            </span>
                            <Icon name="chevron-right" size="sm" class="civ-row-chev" />
                        </Link>
                    </li>
                </ul>
            </div>
        </FrameCard>

        <!-- On the record -->
        <FrameCard :title="t('c_civic.home.record_title', 'On the record')" more="/system/public-records" :more-label="t('c_civic.home.open_public_record', 'Open the public record')">
            <p v-if="!feedLoaded" class="civ-note" role="status">{{ t('c_civic.home.feed_loading') }}</p>
            <EmptyState v-else-if="feedRecord.length === 0" icon="file-text" :title="t('c_civic_frame.ra_home_record_empty_title')" :body="t('c_civic_frame.ra_home_record_empty_body')" />
            <ul v-else class="frame-list">
                <li v-for="entry in feedRecord" :key="entry.seq">
                    <Link class="frame-row" :href="entry.href || '/system/public-records'">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ entry.title }}</span>
                            <span class="frame-row-s">{{ recordDate(entry.published_at) }}</span>
                        </span>
                        <span class="frame-row-end"><CivicChip tone="muted" icon="file-text">{{ recordKind(entry.kind) }}</CivicChip></span>
                    </Link>
                </li>
            </ul>
        </FrameCard>

        <div class="civ-split">
            <!-- Your rights here -->
            <FrameCard :title="t('c_civic.home.rights_title', 'Your rights here')">
                <p class="civ-actions">
                    <template v-if="isVoter">
                        <CivicChip tone="ok" icon="check">{{ t('c_civic.home.voting_unlocked', 'Voting unlocked') }}</CivicChip>
                        <CivicChip tone="ok" icon="check">{{ t('c_civic.home.candidacy_unlocked', 'Candidacy unlocked') }}</CivicChip>
                    </template>
                    <template v-else>
                        <CivicChip tone="muted" icon="clock">{{ t('c_civic_frame.ra_home_voting_locked') }}</CivicChip>
                        <CivicChip tone="muted" icon="clock">{{ t('c_civic_frame.ra_home_candidacy_locked') }}</CivicChip>
                    </template>
                </p>
                <p class="ra-gap">
                    {{ isVoter ? t('c_civic_frame.ra_home_rights_voter') : t('c_civic_frame.ra_home_rights_nonvoter') }}
                </p>
                <template v-if="associations.length">
                    <h3 class="ra-day ra-gap">{{ t('c_civic_frame.ra_home_your_places') }}</h3>
                    <ul class="frame-list">
                        <li v-for="assoc in associations" :key="assoc.id">
                            <Link class="frame-row" :href="assoc.slug ? `/jurisdictions/${assoc.slug}` : '/jurisdictions'">
                                <span class="frame-row-main"><AdmChip :level="assoc.adm_level" :label="assoc.name" /></span>
                                <Icon name="chevron-right" size="sm" class="civ-row-chev" />
                            </Link>
                        </li>
                    </ul>
                </template>
            </FrameCard>

            <!-- My record -->
            <FrameCard :title="t('c_civic.home.my_record_title', 'My record')" more="/civic/record" :more-label="t('c_civic.home.open_my_record', 'Open my record')">
                <p class="civ-note">{{ t('c_civic_frame.ra_home_record_lede') }}</p>
                <dl class="civ-stats ra-gap">
                    <div><dt>{{ t('c_civic.home.stat_record_entries', 'record entries') }}</dt><dd>{{ localeFmt.number(stats.record_entries ?? 0) }}</dd></div>
                    <div><dt>{{ t('c_civic.home.stat_associations', 'associations') }}</dt><dd>{{ localeFmt.number(stats.associations ?? 0) }}</dd></div>
                    <div><dt>{{ t('c_civic.home.stat_ballots_cast', 'ballots cast') }}</dt><dd>{{ localeFmt.number(stats.ballots_cast ?? 0) }}</dd></div>
                </dl>
            </FrameCard>
        </div>
    </CivicPage>
</template>

<style scoped>
.ra-gap { margin-block-start: var(--space-3); }
.ra-row { flex-wrap: wrap; }
.ra-end { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); }
.ra-day { margin: 0 0 var(--space-2); font-size: var(--text-base); color: var(--gov-fg-muted); }
.frame-row-main { min-inline-size: 0; overflow-wrap: anywhere; }
</style>
