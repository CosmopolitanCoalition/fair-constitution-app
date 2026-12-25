<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';

defineOptions({ layout: AppShellV2 });
const props = defineProps({
    surface: { type: Object, required: true },
    selectedPlace: { type: Object, default: null },
    legislature: { type: Object, default: null },
    legislatureChoices: { type: Object, required: true },
    lockstepTerms: { type: Object, required: true },
    civilTerms: { type: Object, required: true },
    refusals: { type: Object, required: true },
    appointmentYears: { type: Object, default: null },
});
const { t, locale } = useI18n();
const text = (key, values = {}) => t('c_term_sync.' + key, values);
const dateOf = (value) => value ? localeFmt.date(new Date(value.length === 10 ? value + 'T00:00:00' : value)) : text('not_recorded');
const termSections = computed(() => [
    { key: 'elected', title: text('elected_terms'), page: props.lockstepTerms, detail: props.legislature ? text('elected_scope') : text('place_elected_scope') },
    { key: 'appointed', title: text('appointed_terms'), page: props.civilTerms, detail: text('appointed_scope') },
]);
const kindLabel = (kind) => text('role_' + kind);
/* A legislature's status in words with an icon; never colour alone. */
const statusChip = (status) => ({ active: { tone: 'ok', icon: 'check' }, pending: { tone: 'info', icon: 'clock' } }[status] ?? { tone: 'muted', icon: 'minus' });
</script>

<template>
    <CivicPage :surface="surface">
        <template #intro>{{ text('intro') }}</template>
        <template #actions>
            <template v-if="selectedPlace">
                <Link class="btn btn--ghost" :href="`/jurisdictions/${selectedPlace.slug}`">{{ text('place_home') }}</Link>
                <Link class="btn btn--ghost" :href="`/jurisdictions?parent=${encodeURIComponent(selectedPlace.slug)}`">{{ text('places_inside') }}</Link>
            </template>
            <Link class="btn btn--ghost" href="/jurisdictions">{{ text('browse_world') }}</Link>
        </template>
        <template #about><p>{{ text('about') }}</p></template>

        <EmptyState v-if="!selectedPlace" icon="map-pin" :title="text('choose_place')" :body="text('choose_help')">
            <Link class="btn btn--primary btn--sm" href="/jurisdictions">{{ text('browse_world') }}</Link>
        </EmptyState>
        <template v-else>
            <FrameCard :title="`${text('legislatures_here')} · ${selectedPlace.name}`">
                <EmptyState v-if="!legislatureChoices.rows.length" icon="landmark" :title="text('no_legislature')" />
                <ul v-else class="frame-list" :aria-label="text('choose_legislature')">
                    <li>
                        <div class="frame-row">
                            <span class="frame-row-main">
                                <Link class="frame-row-t" :href="`/system/term-sync?jurisdiction=${encodeURIComponent(selectedPlace.slug)}`" :aria-current="!legislature ? 'page' : undefined">{{ text('all_place_terms') }}</Link>
                            </span>
                            <span class="frame-row-end"><CivicChip v-if="!legislature" tone="info" icon="check">{{ t('c_civic_frame.rc_ts_showing') }}</CivicChip></span>
                        </div>
                    </li>
                    <li v-for="choice in legislatureChoices.rows" :key="choice.id">
                        <div class="frame-row">
                            <span class="frame-row-main">
                                <Link class="frame-row-t" :href="choice.href" :aria-current="legislature?.id === choice.id ? 'page' : undefined">{{ text('legislature_term', { number: choice.term_number }) }}</Link>
                            </span>
                            <span class="frame-row-end civ-actions">
                                <CivicChip :tone="statusChip(choice.status).tone" :icon="statusChip(choice.status).icon">{{ text('status_' + choice.status) }}</CivicChip>
                                <CivicChip v-if="legislature?.id === choice.id" tone="info" icon="check">{{ t('c_civic_frame.rc_ts_showing') }}</CivicChip>
                            </span>
                        </div>
                    </li>
                </ul>
                <nav v-if="legislatureChoices.previous || legislatureChoices.next" class="civ-actions frame-card-foot" :aria-label="text('legislature_pages')">
                    <Link v-if="legislatureChoices.previous" class="btn btn--ghost btn--sm" :href="legislatureChoices.previous">{{ text('previous') }}</Link>
                    <Link v-if="legislatureChoices.next" class="btn btn--ghost btn--sm" :href="legislatureChoices.next">{{ text('next') }}</Link>
                </nav>
            </FrameCard>

            <FrameCard v-if="legislature" :title="text('election_clock')">
                <dl class="civ-stats">
                    <div><dt>{{ text('term_start') }}</dt><dd>{{ dateOf(legislature.term.starts_on) }}</dd></div>
                    <div><dt>{{ text('term_end') }}</dt><dd>{{ dateOf(legislature.term.ends_on) }}</dd></div>
                    <div><dt>{{ text('scheduled_election') }}</dt><dd>{{ dateOf(legislature.next_election.clock_due_at) }}</dd></div>
                    <div><dt>{{ text('configured_months') }}</dt><dd>{{ legislature.interval_months }}</dd></div>
                </dl>
                <p class="civ-note frame-card-foot">{{ text('clock_help') }}</p>
                <nav class="civ-actions frame-card-foot" :aria-label="text('legislature_navigation')">
                    <Link v-if="legislature.next_election.election_id" class="btn btn--primary btn--sm" :href="`/elections/${legislature.next_election.election_id}`">{{ text('open_election') }}</Link>
                    <Link class="btn btn--ghost btn--sm" :href="legislature.chamber_href">{{ text('chamber') }}</Link>
                    <Link class="btn btn--ghost btn--sm" :href="legislature.maps_href">{{ text('maps') }}</Link>
                    <Link class="btn btn--ghost btn--sm" :href="legislature.settings_href">{{ text('settings') }}</Link>
                </nav>
            </FrameCard>
            <p v-else class="civ-note">{{ text('select_clock') }}</p>

            <FrameCard v-for="section in termSections" :key="section.key" :title="section.title">
                <p class="civ-note">{{ section.detail }}</p>
                <p v-if="section.key === 'appointed' && appointmentYears" class="civ-note">
                    {{ text('appointment_settings', { ...appointmentYears, count: appointmentYears.civil }) }}
                </p>
                <ul v-if="section.page.rows.length" class="frame-list frame-card-foot">
                    <li v-for="(row, ri) in section.page.rows" :key="row.id ?? ri">
                        <div class="frame-row ts-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ kindLabel(row.kind) }}</span>
                                <span class="frame-row-s">{{ text('started') }}: {{ dateOf(row.starts_on) }} · {{ text('expires') }}: {{ dateOf(row.ends_on) }}</span>
                            </span>
                            <span class="frame-row-end">
                                <Link v-if="row.election_href" class="btn btn--ghost btn--sm" :href="row.election_href">{{ text('source_election') }}</Link>
                                <Link v-else-if="row.legislature_href" class="btn btn--ghost btn--sm" :href="row.legislature_href">{{ text('legislature_record') }}</Link>
                                <span v-else class="civ-note">{{ text('appointment_record') }}</span>
                            </span>
                        </div>
                    </li>
                </ul>
                <EmptyState v-else icon="clock" :title="text('no_terms')" />
                <nav v-if="section.page.previous || section.page.next" class="civ-actions frame-card-foot" :aria-label="text('record_pages', { section: section.title })">
                    <Link v-if="section.page.previous" class="btn btn--ghost btn--sm" :href="section.page.previous" preserve-scroll>{{ text('previous') }}</Link>
                    <Link v-if="section.page.next" class="btn btn--ghost btn--sm" :href="section.page.next" preserve-scroll>{{ text('next') }}</Link>
                </nav>
            </FrameCard>

            <FrameCard :title="text('recorded_refusals')">
                <p class="civ-note">{{ text('refusal_scope') }}</p>
                <ul v-if="refusals.rows.length" class="frame-list frame-card-foot">
                    <li v-for="refusal in refusals.rows" :key="refusal.audit_seq">
                        <div class="frame-row ts-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ refusal.attempt }}</span>
                                <span class="frame-row-s">{{ refusal.citation }} · {{ dateOf(refusal.at) }}</span>
                            </span>
                            <span class="frame-row-end civ-actions">
                                <CivicChip tone="bad" icon="x">{{ t('c_civic_frame.rc_ts_refused') }}</CivicChip>
                                <Link class="btn btn--ghost btn--sm" :href="`/system/audit-chain?seq=${refusal.audit_seq}`">{{ text('audit_entry', { number: refusal.audit_seq }) }}</Link>
                            </span>
                        </div>
                    </li>
                </ul>
                <EmptyState v-else icon="check" :title="text('no_refusals')" />
                <nav v-if="refusals.previous || refusals.next" class="civ-actions frame-card-foot" :aria-label="text('refusal_pages')">
                    <Link v-if="refusals.previous" class="btn btn--ghost btn--sm" :href="refusals.previous" preserve-scroll>{{ text('previous') }}</Link>
                    <Link v-if="refusals.next" class="btn btn--ghost btn--sm" :href="refusals.next" preserve-scroll>{{ text('next') }}</Link>
                </nav>
            </FrameCard>
        </template>
    </CivicPage>
</template>

<style scoped>
.ts-row { flex-wrap: wrap; align-items: flex-start; }
.ts-row .frame-row-main { flex: 1 1 16rem; min-inline-size: 0; overflow-wrap: anywhere; }
.ts-row .frame-row-end { flex-wrap: wrap; }
.frame-row-t[aria-current="page"] { text-decoration-thickness: 3px; }
</style>
