<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Social/Achievements — the full catalog over the sealed append-only
 * ledger (K-2). Lane R1b drew it in the frame pattern of the Me space.
 *
 * The constitutional fence, rendered plainly: achievements DECORATE, they
 * never EMPOWER (CI-1). And this page never counts — no total, no
 * percentage, no "N of M", no progress ring (PI-6: a completion figure is
 * a per-person composite score wearing a different hat). Unearned entries
 * read "not yet earned" and nothing else (PI-2 — absence never names a
 * reason).
 *
 * Three scopes, three meanings: PERSONAL entries mark a person's own
 * civic firsts; JURISDICTION milestones celebrate a place (they carry no
 * user, ever — what makes a place leaderboard lawful while an individual
 * one never is, PI-1); SYSTEM milestones mark the whole instance.
 */
import { tail } from '@/lib/joinText.js';
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { achievementTitle } from '@/lib/achievementTitle';

defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, required: true },
    signedIn: { type: Boolean, default: false },
    catalog: {
        type: Object,
        default: () => ({ personal: [], jurisdiction: [], system: [] }),
    },
    earned: { type: Object, default: () => ({}) },
});

const { t } = useI18n({ useScope: 'global' });

const fmtDate = (iso) => (iso ? localeFmt.date(new Date(iso)) : '');

const earnedAt = (key) => props.earned[key]?.earned_at ?? null;

/* Personal entries split by tier: verified (server-proven) vs the guided
   journey arcs (self-reported walkthroughs — labeled so they can never
   borrow the verified tier's credibility). */
/* Lane R1b: an entry that no page can earn yet is left out, so the list shows only what a person can do. */
const verified = computed(() => props.catalog.personal.filter((e) => !e.is_arc && !e.awaiting_ui));
const arcs = computed(() => props.catalog.personal.filter((e) => e.is_arc));

const title = (entry) => achievementTitle(entry.title_key, t);
</script>

<template>
    <MePage :surface="surface" :title="t('c_gap_civic_social.achievements.title', 'Achievements')">
        <template #intro>{{ t('c_me.ach_intro') }}</template>
        <template #actions>
            <Btn :as="Link" href="/journeys" variant="secondary" size="sm"><Icon name="list-checks" size="sm" />{{ t('c_gap_civic_social.achievements.the_guided_journeys', 'The guided journeys') }}</Btn>
            <Btn v-if="signedIn" :as="Link" href="/civic/record?tab=achievements" variant="ghost" size="sm">{{ t('c_gap_civic_social.achievements.your_earned_list', 'Your earned list on My record') }}</Btn>
        </template>
        <template #about>{{ t('c_me.ach_about') }}</template>

        <EmptyState v-if="!signedIn" icon="lock" :title="t('c_me.ach_signed_out_title')">
            <p class="ach-signin"><Link href="/login" class="prose-link">{{ t('c_gap_civic_social.achievements.sign_in', 'Sign in') }}</Link>{{ tail(t('c_me.ach_signed_out_body')) }}</p>
        </EmptyState>

        <section class="frame-card" aria-labelledby="ach-verified">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="award" size="sm" /></span><h2 id="ach-verified">{{ t('c_me.ach_verified_title') }}</h2></div>
            <p class="frame-row-s">{{ t('c_me.ach_verified_body') }}</p>
            <EmptyState v-if="!verified.length" icon="award" :title="t('c_me.ach_none_title')" />
            <ul v-else class="frame-list">
                <li v-for="entry in verified" :key="entry.key" class="frame-row" :class="{ 'role-card--unearned': !earnedAt(entry.key) }">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ title(entry) }}</span>
                        <span v-if="earnedAt(entry.key)" class="frame-row-s">{{ t('c_gap_civic_social.achievements.earned', { date: fmtDate(earnedAt(entry.key)) }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span v-if="earnedAt(entry.key)" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_me.ach_earned') }}</span>
                        <span v-else class="frame-chip frame-chip--muted"><Icon name="minus" size="sm" />{{ t('c_me.ach_not_yet') }}</span>
                    </span>
                </li>
            </ul>
        </section>

        <section class="frame-card" aria-labelledby="ach-journeys">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="list-checks" size="sm" /></span><h2 id="ach-journeys">{{ t('c_me.ach_journeys_title') }}</h2></div>
            <p class="frame-row-s">{{ t('c_me.ach_journeys_body') }}</p>
            <EmptyState v-if="!arcs.length" icon="list-checks" :title="t('c_me.ach_none_title')" />
            <ul v-else class="frame-list">
                <li v-for="entry in arcs" :key="entry.key" class="frame-row" :class="{ 'role-card--unearned': !earnedAt(entry.key) }">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ title(entry) }}</span>
                        <span v-if="earnedAt(entry.key)" class="frame-row-s">{{ t('c_gap_civic_social.achievements.earned', { date: fmtDate(earnedAt(entry.key)) }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span v-if="earnedAt(entry.key)" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_me.ach_finished') }}</span>
                        <span v-else class="frame-chip frame-chip--muted"><Icon name="minus" size="sm" />{{ t('c_me.ach_not_yet') }}</span>
                        <Link :href="`/journeys/${entry.key}`" class="btn btn--ghost btn--sm">
                            {{ earnedAt(entry.key) ? t('c_gap_civic_social.achievements.revisit_journey', 'Revisit the journey') : t('c_gap_civic_social.achievements.start_journey', 'Start the journey') }}
                        </Link>
                    </span>
                </li>
            </ul>
        </section>

        <div class="frame-grid">
            <section v-if="catalog.jurisdiction.length" class="frame-card" aria-labelledby="ach-places">
                <div class="frame-card-head"><span class="frame-mk sp-community" aria-hidden="true"><Icon name="landmark" size="sm" /></span><h2 id="ach-places">{{ t('c_me.ach_places_title') }}</h2></div>
                <p class="frame-row-s">{{ t('c_me.ach_places_body') }}</p>
                <ul class="frame-list">
                    <li v-for="entry in catalog.jurisdiction" :key="entry.key" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ title(entry) }}</span></span>
                    </li>
                </ul>
            </section>

            <section v-if="catalog.system.length" class="frame-card" aria-labelledby="ach-system">
                <div class="frame-card-head"><span class="frame-mk sp-box" aria-hidden="true"><Icon name="globe" size="sm" /></span><h2 id="ach-system">{{ t('c_me.ach_system_title') }}</h2></div>
                <p class="frame-row-s">{{ t('c_me.ach_system_body') }}</p>
                <ul class="frame-list">
                    <li v-for="entry in catalog.system" :key="entry.key" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ title(entry) }}</span></span>
                    </li>
                </ul>
            </section>
        </div>
    </MePage>
</template>

<style scoped>
.ach-signin { margin: 0; }
</style>
