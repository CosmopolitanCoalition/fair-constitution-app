<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Civic/MyRecord — my civic profile, in the one frame (lane R4b).
 *
 * One person, one profile: Overview · Record · Candidacy (only while standing) · Office
 * (only while holding one) · Representatives · Achievements · Wallet · Settings, as tabs
 * of this page (arrow keys move between them). The record is the audit chain filtered to
 * my own filings; it never holds a ballot choice or a raw location, because those are
 * never written. Dates are stored in UTC and shown in my time zone. The Settings tab
 * files the profile change through the constitutional engine, so the change and its
 * record entry commit together. The account settings live in the frame's Settings space;
 * this page links there once and has no second bar.
 */
import { computed, nextTick, ref } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { ALL_LOCALES } from '@/i18n/index.js';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FormCard from '@/Components/Surface/FormCard.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import FormChip from '@/Components/Ui/FormChip.vue';
import ConfirmedByMark from '@/Components/Ui/ConfirmedByMark.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { achievementTitle } from '@/lib/achievementTitle.js';
import { referenceLabel } from '@/lib/referenceLabels.js';
import { civicWords } from '@/Components/Community/civicWords.js';
import CarriedFilings from '@/Components/Civic/CarriedFilings.vue'; // lane node-block-receipts

defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, required: true },
    /** Laravel paginator over the user's own audit_log slice. */
    entries: { type: Object, required: true },
    associations: { type: Array, default: () => [] },
    stats: { type: Object, required: true },
    profile: { type: Object, required: true },
    localeOptions: { type: Array, default: () => [] },
    languageOptions: { type: Array, default: () => [] },
    /** RepresentativesResolver rows — most-local jurisdiction first. */
    representatives: { type: Array, default: () => [] },
    /** Chambers above you whose district could not be resolved: {legislature_id, members, href, jurisdiction}. */
    representativeChambers: { type: Array, default: () => [] },
    /** OfficesHeldResolver rows — seats this user holds; the Office tab shows only when > 0. */
    offices: { type: Array, default: () => [] },
    /** The user's candidacies; the Candidacy tab shows only when > 0. */
    candidacies: { type: Array, default: () => [] },
    /** Earned achievements — {id, award_key, title, earned_at}. */
    achievements: { type: Array, default: () => [] },
    /** Server-validated ?tab= (invalid values already fell back). */
    tab: { type: String, default: 'overview' },
    // Lane record-translation (W-0705): whether this node translates public records.
    recordTranslation: { type: Object, default: null },
});

const { t } = useI18n({ useScope: 'global' });
const words = civicWords(t);
// Lane record-translation (W-0705): the languages hint says only what this node does.
const langHint = computed(() => (props.recordTranslation?.active ? t('c_personal.rtr_promise_active') : t('c_personal.rtr_promise_none')));
const page = usePage();
const flash = computed(() => page.props.flash?.status ?? null);
const errors = computed(() => page.props.errors ?? {});
const roles = computed(() => page.props.auth?.roles ?? []);

const roleLabel = (role) => referenceLabel(role, { translate: (key, fallback) => t(key, fallback) });

/* ──────────────────────────────────────────────────────────── the tabs */

const tabs = computed(() => {
    const list = [
        { key: 'overview', label: t('c_civic.my_record.tab_overview', 'Overview'), icon: 'user' },
        { key: 'record', label: t('c_civic.my_record.tab_record', 'Record'), icon: 'file-text' },
    ];
    /* A candidacy is a tab of this same profile, only while one exists. */
    if (props.candidacies.length) {
        list.push({ key: 'candidacy', label: t('c_civic.my_record.tab_candidacy', 'Candidacy'), icon: 'vote' });
    }
    if (props.offices.length) {
        list.push({ key: 'office', label: t('c_civic.my_record.tab_office', 'Office'), icon: 'landmark' });
    }
    list.push(
        { key: 'representatives', label: t('c_civic.my_record.tab_representatives', 'Representatives'), icon: 'users' },
        { key: 'achievements', label: t('c_civic.my_record.tab_achievements', 'Achievements'), icon: 'award' },
        { key: 'wallet', label: t('c_civic.my_record.tab_wallet', 'Wallet'), icon: 'lock' },
        { key: 'settings', label: t('c_civic.my_record.tab_settings', 'Settings'), icon: 'sliders' },
    );
    return list;
});

const validKeys = computed(() => tabs.value.map((x) => x.key));

/* ?tab=candidacy with nothing standing falls back to overview. */
const activeTab = ref(validKeys.value.includes(props.tab) ? props.tab : 'overview');

const tablistEl = ref(null);

function selectTab(key, focus = false) {
    activeTab.value = key;
    /* Keep the URL shareable without a server round-trip; keep Inertia's history state. */
    try {
        const url = new URL(window.location.href);
        if (key === 'overview') url.searchParams.delete('tab');
        else url.searchParams.set('tab', key);
        window.history.replaceState(window.history.state, '', url.toString());
    } catch {
        /* URL/History unavailable — tab state is local anyway. */
    }
    if (focus) {
        nextTick(() => tablistEl.value?.querySelector(`#ptab-${key}`)?.focus());
    }
}

/* Roving tabindex + arrow keys (TV remote, keyboard). */
function onTabKeydown(event) {
    if (!['ArrowRight', 'ArrowLeft', 'Home', 'End'].includes(event.key)) return;
    event.preventDefault();
    const keys = validKeys.value;
    let index = keys.indexOf(activeTab.value);
    if (event.key === 'ArrowRight') index = (index + 1) % keys.length;
    else if (event.key === 'ArrowLeft') index = (index + keys.length - 1) % keys.length;
    else if (event.key === 'Home') index = 0;
    else index = keys.length - 1;
    selectTab(keys[index], true);
}

/* ───────────────────────────────────────────────────────────── the head */

function initialsOf(name) {
    return (
        String(name || '')
            .split(/\s+/)
            .filter(Boolean)
            .map((word) => word.charAt(0))
            .slice(0, 2)
            .join('')
            .toUpperCase() || '?'
    );
}
const initials = computed(() => initialsOf(props.profile.display_name));

/* Associations arrive ordered adm_level ASC — the most local is last. */
const mostLocal = computed(() =>
    props.associations.length ? props.associations[props.associations.length - 1] : null,
);

/* ─────────────────────────── dates: stored UTC, shown in the user's tz */

const browserTimezone = (() => {
    try {
        return Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
    } catch {
        return 'UTC';
    }
})();

const displayTimezone = computed(() => props.profile.timezone || browserTimezone);

const entryFormatOptions = computed(() => {
    const base = { dateStyle: 'medium', timeStyle: 'short' };
    try {
        localeFmt.dateTime(new Date(), { ...base, timeZone: displayTimezone.value });
        return { ...base, timeZone: displayTimezone.value };
    } catch {
        return base;
    }
});

function formatWhen(iso) {
    if (!iso) return noneWord();
    try {
        return localeFmt.dateTime(new Date(iso), entryFormatOptions.value);
    } catch {
        return iso;
    }
}

function formatDate(iso) {
    if (!iso) return noneWord();
    try {
        return localeFmt.date(new Date(iso), { dateStyle: 'medium', timeZone: displayTimezone.value });
    } catch {
        return iso;
    }
}

const isFormRef = (ref2) => typeof ref2 === 'string' && ref2.startsWith('F-');
/* A record line in words: the module and event codes, with the separators read as spaces. */
function eventWords(entry) {
    const raw = [entry.module, entry.event].filter(Boolean).join(' ').replace(/[._]+/g, ' ').trim();
    return raw ? raw.charAt(0).toUpperCase() + raw.slice(1) : t('c_civic_frame.stage_unknown');
}

/* Pagination lives inside the Record tab — keep ?tab=record on its links. */
function pageHref(url) {
    if (!url) return url;
    try {
        const u = new URL(url, window.location.origin);
        u.searchParams.set('tab', 'record');
        return u.pathname + u.search;
    } catch {
        return url;
    }
}

/* ──────────────────────────────────────────────────── candidacy words */

const CAND_TONE = {
    registered: 'info', validated: 'info', in_pool: 'info', finalist: 'ok', non_finalist: 'warn',
    elected: 'ok', defeated: 'muted', withdrawn: 'muted', rejected: 'bad',
};

const SEAT_KIND = computed(() => ({
    a: t('c_civic_frame.ch_district_seat'),
    b: t('c_civic_frame.ch_panel_seat'),
}));

const OFFICE_KIND = computed(() => ({
    legislature: t('c_civic_leg.mr_kind_legislature'),
    executive: t('c_civic_leg.mr_kind_executive'),
    judicial: t('c_civic_leg.mr_kind_judicial'),
}));
const OFFICE_STATUS = computed(() => ({
    elected: t('c_civic_leg.mr_office_elected'),
    seated: t('c_civic_leg.mr_office_seated'),
}));

/* ───────────────────────────────── the profile settings panel */

/* Each language by its own name, from the registry of the languages. */
const LANGUAGE_LABELS = Object.fromEntries(ALL_LOCALES.map((l) => [l.code, `${l.endonym} (${l.code})`]));

const timezones =
    typeof Intl.supportedValuesOf === 'function' ? Intl.supportedValuesOf('timeZone') : null;

const settingsForm = useForm({
    display_name: props.profile.display_name ?? '',
    locale: props.profile.locale ?? 'en',
    timezone: props.profile.timezone ?? browserTimezone,
    languages: [...(props.profile.languages ?? [])],
});

function submitSettings() {
    settingsForm.post('/civic/record/profile', { preserveScroll: true });
}

const formMeta = (id) => props.surface.forms.find((f) => f.id === id);
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_civic.my_record.page_title', 'My profile')" :area="t('c_civic_frame.area_civic')">
        <template #intro>{{ t('c_civic_leg.mr_intro') }}</template>
        <template #actions>
            <Link v-if="$page.props.auth?.user" href="/settings" class="btn btn--ghost">{{ t('c_civic_leg.mr_account') }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_civic_leg.mr_about') }}</p>
        </template>

        <Banner v-if="flash" tone="info" role="status">{{ flash }}</Banner>
        <Banner v-if="errors.constitution" tone="warning" :title="t('c_civic_frame.refused_title')">{{ errors.constitution }}</Banner>

        <!-- ──────────────────────────────────────────────────── the head -->
        <section class="frame-card mr-head">
            <span class="profile-avatar" aria-hidden="true">{{ initials }}</span>
            <span class="mr-head-main">
                <span class="mr-name">{{ profile.display_name || t('c_civic.my_record.your_profile', 'Your profile') }}</span>
                <span class="frame-row-s">{{ mostLocal ? t('c_civic.my_record.resident_of', { name: mostLocal.name }) : t('c_civic.my_record.no_residency', 'No verified residency yet') }}</span>
            </span>
            <Link v-if="!mostLocal" href="/civic/residency" class="btn btn--primary btn--sm">{{ t('c_civic_leg.pt_residency') }}</Link>
        </section>

        <!-- ──────────────────────────────────────────────────── tab strip -->
        <div ref="tablistEl" class="profile-tabs mr-tabs" role="tablist" :aria-label="t('c_civic.my_record.tablist_label', 'Profile sections')">
            <button
                v-for="tb in tabs"
                :id="`ptab-${tb.key}`"
                :key="tb.key"
                type="button"
                role="tab"
                class="profile-tab mr-tab"
                :class="{ 'is-active': activeTab === tb.key }"
                :aria-selected="activeTab === tb.key ? 'true' : 'false'"
                :aria-controls="`ppanel-${tb.key}`"
                :tabindex="activeTab === tb.key ? 0 : -1"
                @click="selectTab(tb.key)"
                @keydown="onTabKeydown"
            >
                <Icon :name="tb.icon" size="sm" />
                <span>{{ tb.label }}</span>
            </button>
        </div>

        <!-- ═══════════════════════════════════════════════ TAB: overview -->
        <div v-show="activeTab === 'overview'" id="ppanel-overview" role="tabpanel" aria-labelledby="ptab-overview" class="mr-panel">
            <FrameCard :title="t('c_civic_leg.mr_numbers')">
                <dl class="civ-stats">
                    <div><dt>{{ t('c_civic.my_record.stat_record_entries', 'record entries') }}</dt><dd>{{ localeFmt.number(stats.record_entries) }}</dd></div>
                    <div><dt>{{ t('c_civic_leg.mr_places') }}</dt><dd>{{ localeFmt.number(stats.associations) }}</dd></div>
                    <div><dt>{{ t('c_civic.my_record.stat_qualifying_days', 'qualifying days') }}</dt><dd>{{ localeFmt.number(stats.qualifying_days) }}</dd></div>
                    <div><dt>{{ t('c_civic.my_record.stat_ballots_cast', 'ballots cast') }}</dt><dd>{{ localeFmt.number(stats.ballots_cast) }}</dd></div>
                </dl>
                <p class="civ-note">{{ t('c_civic_leg.mr_secret') }}</p>
            </FrameCard>

            <FrameCard :title="t('c_civic.my_record.roles_held', 'Roles held')">
                <p v-if="roles.length" class="mr-chips">
                    <CivicChip v-for="role in roles" :key="role" tone="info" icon="user">{{ roleLabel(role) }}</CivicChip>
                </p>
                <p v-else>{{ t('c_civic_leg.mr_no_roles') }}</p>
                <p class="civ-note">{{ t('c_references.roles_explained', 'Your roles follow your residency, elections, and appointments. Residency determines where you can vote and stand for office.') }}</p>
            </FrameCard>
        </div>

        <!-- ═════════════════════════════════════════════════ TAB: record -->
        <div v-show="activeTab === 'record'" id="ppanel-record" role="tabpanel" aria-labelledby="ptab-record" class="mr-panel">
            <FrameCard :title="t('c_civic.my_record.record_entries_title', 'Record entries')">
                <p class="civ-note">{{ t('c_civic_leg.mr_record_note', { tz: displayTimezone }) }}</p>
                <ul v-if="entries.data.length" class="frame-list">
                    <li v-for="entry in entries.data" :key="entry.seq" class="frame-row mr-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t"><FormChip v-if="isFormRef(entry.ref)" :form-id="entry.ref" /><template v-else>{{ eventWords(entry) }}</template></span>
                            <span class="frame-row-s">{{ formatWhen(entry.occurred_at) }} · {{ t('c_civic_leg.mr_entry_no', { n: entry.seq }) }}</span>
                            <span v-if="entry.rejected && entry.blocked_reason" class="frame-row-s">{{ entry.blocked_reason }}</span>
                        </span>
                        <span class="frame-row-end">
                            <ConfirmedByMark :level="entry.confirmed_by" />
                            <CivicChip v-if="entry.made_by === 'command_line'" tone="warn">{{ t('c_civic.my_record.made_by_command_line', 'Made by the command line of this box') }}</CivicChip>
                            <CivicChip v-if="entry.rejected" tone="bad" icon="x">{{ t('c_civic_leg.mr_refused') }}</CivicChip>
                            <CivicChip v-else tone="ok" icon="check">{{ t('c_civic_leg.mr_recorded') }}</CivicChip>
                        </span>
                    </li>
                </ul>
                <EmptyState v-else icon="file-text" :title="t('c_civic_leg.mr_no_entries')" :body="t('c_civic_leg.mr_no_entries_body')" />
                <nav v-if="entries.prev_page_url || entries.next_page_url" class="civ-actions frame-card-foot" :aria-label="t('c_civic_leg.mr_pages')">
                    <Btn v-if="entries.prev_page_url" :as="Link" :href="pageHref(entries.prev_page_url)" preserve-scroll variant="secondary" size="sm">{{ t('c_civic.my_record.newer', 'Newer') }}</Btn>
                    <Btn v-if="entries.next_page_url" :as="Link" :href="pageHref(entries.next_page_url)" preserve-scroll variant="secondary" size="sm">{{ t('c_civic.my_record.older', 'Older') }}</Btn>
                    <span class="civ-note">{{ t('c_civic_leg.mr_page_of', { current: entries.current_page, last: entries.last_page, total: entries.total }) }}</span>
                </nav>
            </FrameCard>

            <!-- Lane node-block-receipts (W-0695): filings carried to the node that holds their place. -->
            <CarriedFilings />

            <FrameCard :title="t('c_civic_leg.mr_places_title')">
                <ul v-if="associations.length" class="frame-list">
                    <li v-for="assoc in associations" :key="assoc.id" class="frame-row">
                        <span class="civ-row-mark" aria-hidden="true"><Icon name="map-pin" size="sm" /></span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ assoc.name }}</span>
                            <span class="frame-row-s">{{ t('c_civic_leg.mr_place_line', { days: assoc.days_confirmed ?? noneWord(), date: formatDate(assoc.confirmed_at) }) }}</span>
                        </span>
                    </li>
                </ul>
                <EmptyState v-else icon="map-pin" :title="t('c_civic_leg.mr_no_places')" :body="t('c_civic_leg.mr_no_places_body')">
                    <Link href="/civic/residency" class="btn btn--primary btn--sm">{{ t('c_civic_leg.pt_residency') }}</Link>
                </EmptyState>
            </FrameCard>
        </div>

        <!-- ══════════════════════════════ TAB: candidacy (when standing) -->
        <div v-if="candidacies.length" v-show="activeTab === 'candidacy'" id="ppanel-candidacy" role="tabpanel" aria-labelledby="ptab-candidacy" class="mr-panel">
            <p class="civ-note">{{ t('c_civic.my_record.candidacy_not_separate', 'A candidacy is not a separate identity: it is this same profile, carried onto the ballot.') }}</p>
            <FrameCard v-for="candidacy in candidacies" :key="candidacy.id" :title="candidacy.race_label">
                <p><CivicChip :tone="CAND_TONE[candidacy.status] ?? 'info'" icon="vote">{{ words.candidacy(candidacy.status) }}</CivicChip></p>
                <p v-if="candidacy.platform_statement">{{ candidacy.platform_statement }}</p>
                <p v-else class="civ-note">{{ t('c_civic.my_record.no_statement', 'No platform statement published yet.') }}</p>
                <p v-if="candidacy.position_tags.length" class="mr-chips">
                    <CivicChip v-for="tag in candidacy.position_tags" :key="tag" tone="muted">{{ tag }}</CivicChip>
                </p>
                <div class="civ-actions">
                    <Link href="/elections" class="btn btn--secondary btn--sm">{{ t('c_civic.my_record.open_election', 'Open the election') }}</Link>
                </div>
            </FrameCard>
        </div>

        <!-- ══════════════════════════════════════════════ TAB: office -->
        <div v-if="offices.length" v-show="activeTab === 'office'" id="ppanel-office" role="tabpanel" aria-labelledby="ptab-office" class="mr-panel">
            <FrameCard :title="t('c_civic_leg.mr_offices_title')">
                <ul class="frame-list">
                    <li v-for="(office, i) in offices" :key="i" class="frame-row mr-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ office.title }}</span>
                            <span class="frame-row-s">{{ office.jurisdiction }} · {{ OFFICE_KIND[office.kind] ?? office.kind }}</span>
                            <span class="frame-row-s">
                                <template v-if="office.since">{{ t('c_civic_leg.mr_since', { date: formatDate(office.since) }) }}</template>
                                <template v-if="office.until"> · {{ t('c_civic_leg.mr_until', { date: formatDate(office.until) }) }}</template>
                            </span>
                            <span class="mr-chips">
                                <CivicChip tone="ok" icon="check">{{ OFFICE_STATUS[office.status] ?? t('c_civic_frame.stage_unknown') }}</CivicChip>
                                <CivicChip v-if="office.is_speaker" tone="info" icon="landmark">{{ t('c_civic_leg.sp_speaker') }}</CivicChip>
                            </span>
                        </span>
                        <span v-if="office.href" class="frame-row-end"><Link :href="office.href" class="btn btn--secondary btn--sm">{{ t('c_civic_leg.mr_open_office') }}</Link></span>
                    </li>
                </ul>
                <p class="civ-note frame-card-foot">{{ t('c_civic_leg.mr_office_note') }}</p>
            </FrameCard>
        </div>

        <!-- ══════════════════════════════════════ TAB: representatives -->
        <div v-show="activeTab === 'representatives'" id="ppanel-representatives" role="tabpanel" aria-labelledby="ptab-representatives" class="mr-panel">
            <FrameCard :title="t('c_civic.my_record.reps_title', 'Your representatives')">
                <p class="civ-note">{{ t('c_civic_leg.mr_reps_note') }}</p>
                <ul v-if="representatives.length" class="frame-list">
                    <li v-for="rep in representatives" :key="rep.member_id" class="frame-row mr-row">
                        <span class="profile-avatar profile-avatar--sm" aria-hidden="true">{{ initialsOf(rep.name) }}</span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ rep.name ?? noneWord() }}</span>
                            <span class="frame-row-s">{{ rep.jurisdiction.name ?? noneWord() }} · {{ SEAT_KIND[rep.seat_type] ?? t('c_civic_frame.stage_unknown') }}</span>
                            <span v-if="rep.term_ends_on" class="frame-row-s">{{ t('c_civic_leg.mr_until', { date: formatDate(rep.term_ends_on) }) }}</span>
                        </span>
                        <span v-if="rep.is_speaker" class="frame-row-end"><CivicChip tone="info" icon="landmark">{{ t('c_civic_leg.sp_speaker') }}</CivicChip></span>
                    </li>
                </ul>
                <ul v-if="representativeChambers.length" class="frame-list frame-card-foot">
                    <li v-for="chamber in representativeChambers" :key="chamber.legislature_id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ chamber.jurisdiction.name ?? noneWord() }}</span>
                            <span class="frame-row-s">{{ t('c_civic.my_record.reps_chamber_count', { count: chamber.members }) }}</span>
                        </span>
                        <span class="frame-row-end"><Link :href="chamber.href" class="btn btn--ghost btn--sm">{{ t('c_civic.my_record.reps_chamber_link') }}</Link></span>
                    </li>
                </ul>
                <EmptyState v-if="!representatives.length && !representativeChambers.length" icon="users" :title="t('c_civic_leg.mr_no_reps')" :body="mostLocal ? t('c_civic_leg.mr_no_reps_body') : t('c_civic_leg.mr_no_reps_body_nores')">
                    <Link v-if="!mostLocal" href="/civic/residency" class="btn btn--primary btn--sm">{{ t('c_civic_leg.pt_residency') }}</Link>
                </EmptyState>
            </FrameCard>
        </div>

        <!-- ═══════════════════════════════════════ TAB: achievements -->
        <div v-show="activeTab === 'achievements'" id="ppanel-achievements" role="tabpanel" aria-labelledby="ptab-achievements" class="mr-panel">
            <FrameCard :title="t('c_civic.my_record.achievements', 'Achievements')">
                <ul v-if="achievements.length" class="frame-list">
                    <li v-for="medal in achievements" :key="medal.id" class="frame-row">
                        <span class="civ-row-mark" aria-hidden="true"><Icon name="award" size="sm" /></span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ achievementTitle(medal.title, t) }}</span>
                            <span class="frame-row-s">{{ t('c_civic.my_record.earned', { date: formatDate(medal.earned_at) }) }}</span>
                        </span>
                        <!-- Only the guided arcs have a journey page; catalogue awards (ACH-*) have nowhere to revisit. -->
                        <span v-if="medal.award_key && !medal.award_key.startsWith('ACH-')" class="frame-row-end">
                            <Link :href="`/journeys/${medal.award_key}`" class="btn btn--ghost btn--sm">{{ t('c_civic.my_record.revisit_journey', 'Revisit the journey') }}</Link>
                        </span>
                    </li>
                </ul>
                <EmptyState v-else icon="award" :title="t('c_civic_leg.mr_no_awards')" :body="t('c_civic_leg.mr_no_awards_body')">
                    <Link href="/journeys" class="btn btn--primary btn--sm">{{ t('c_civic_leg.mr_journeys') }}</Link>
                </EmptyState>
                <p class="civ-note frame-card-foot">{{ t('c_civic.my_record.achievements_note', 'Earned records of the journeys you complete and your civic firsts. None ever changes a vote, a seat, or what you are allowed to do.') }}</p>
            </FrameCard>
        </div>

        <!-- ═════════════════════════════════════════════ TAB: wallet -->
        <div v-show="activeTab === 'wallet'" id="ppanel-wallet" role="tabpanel" aria-labelledby="ptab-wallet" class="mr-panel">
            <FrameCard :title="t('c_civic.my_record.wallet', 'Wallet')">
                <p>{{ t('c_civic.my_record.wallet_gloss', 'Your balance, transfers, and holdings live on the wallet page.') }}</p>
                <p class="civ-note"><Icon name="lock" size="sm" /> {{ t('c_civic.my_record.wallet_private', 'Private. Like a ballot, only you can read it.') }}</p>
                <div class="civ-actions">
                    <a href="/economy/wallet" class="btn btn--primary btn--sm">{{ t('c_civic.my_record.open_wallet', 'Open my wallet') }}</a>
                </div>
            </FrameCard>
        </div>

        <!-- ═══════════════════════════════════════════ TAB: settings -->
        <div v-show="activeTab === 'settings'" id="ppanel-settings" role="tabpanel" aria-labelledby="ptab-settings" class="mr-panel">
            <FormCard
                v-if="formMeta('F-IND-002')"
                :form="formMeta('F-IND-002')"
                :inertia-form="settingsForm"
                :submit-label="t('c_civic.my_record.save_settings', 'Save settings')"
                :processing-label="t('c_civic_leg.mr_saving')"
                @submit="submitSettings"
            >
                <p class="civ-note">{{ t('c_civic_leg.mr_settings_note') }}</p>

                <Field :label="t('c_civic.my_record.display_name', 'Display name')" :error="settingsForm.errors.display_name">
                    <template #control="{ id, invalid, describedBy }">
                        <input :id="id" v-model="settingsForm.display_name" class="field-input" type="text" name="display_name" autocomplete="name" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                    </template>
                </Field>

                <div class="civ-split">
                    <Field :label="t('c_civic.my_record.interface_language', 'Interface language')" :error="settingsForm.errors.locale">
                        <template #control="{ id, invalid, describedBy }">
                            <select :id="id" v-model="settingsForm.locale" class="select" name="locale" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy">
                                <option v-for="loc in localeOptions" :key="loc" :value="loc">{{ LANGUAGE_LABELS[loc] ?? loc }}</option>
                            </select>
                        </template>
                    </Field>

                    <Field :label="t('c_civic.my_record.timezone_label', 'Timezone')" :hint="t('c_civic_leg.mr_tz_hint')" :error="settingsForm.errors.timezone">
                        <template #control="{ id, invalid, describedBy }">
                            <select v-if="timezones" :id="id" v-model="settingsForm.timezone" class="select" name="timezone" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy">
                                <option v-for="tz in timezones" :key="tz" :value="tz">{{ tz }}</option>
                            </select>
                            <input v-else :id="id" v-model="settingsForm.timezone" class="field-input" type="text" name="timezone" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                        </template>
                    </Field>
                </div>

                <Field :label="t('c_civic.my_record.languages_label', 'Languages')" :hint="langHint" :error="settingsForm.errors.languages">
                    <template #control="{ id, invalid, describedBy }">
                        <select :id="id" v-model="settingsForm.languages" class="select" name="languages" multiple size="5" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy">
                            <option v-for="lang in languageOptions" :key="lang" :value="lang">{{ LANGUAGE_LABELS[lang] ?? lang }}</option>
                        </select>
                    </template>
                </Field>
            </FormCard>
            <FrameCard :title="t('c_civic_leg.mr_more_settings')">
                <ul class="frame-list">
                    <li>
                        <Link href="/settings" class="frame-row">
                            <span class="civ-row-mark" aria-hidden="true"><Icon name="sliders" size="sm" /></span>
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ t('c_civic_leg.mr_account') }}</span>
                                <span class="frame-row-s">{{ t('c_civic_leg.mr_account_s') }}</span>
                            </span>
                            <span class="civ-row-chev" aria-hidden="true">›</span>
                        </Link>
                    </li>
                </ul>
            </FrameCard>
        </div>
    </CivicPage>
</template>

<style scoped>
.mr-head { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-3); }
.mr-head-main { display: flex; flex-direction: column; flex: 1 1 12rem; min-inline-size: 0; }
.mr-name { font-size: var(--text-xl); font-weight: 700; overflow-wrap: anywhere; }
.mr-tabs { margin-block-start: 0; }
.mr-tab { min-block-size: var(--frame-target, 2.75rem); }
.mr-tab:focus-visible { outline: 3px solid var(--gov-focus); outline-offset: 2px; }
.mr-panel { display: flex; flex-direction: column; gap: var(--space-4); }
.mr-row { align-items: flex-start; }
.mr-chips { display: flex; flex-wrap: wrap; gap: var(--space-1); margin: var(--space-1) 0 0; }
</style>
