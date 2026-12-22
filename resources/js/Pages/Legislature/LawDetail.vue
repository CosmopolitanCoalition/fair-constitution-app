<script setup>
/**
 * Legislature/LawDetail: the page of one law (GET /laws/{law}, work row W-0700).
 * The text in force, its versions, where the law came from, and its public endorsements. A law that
 * came from a bill also lists the endorsements given to the bill (the server marks them).
 */
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import CivicEndorsements from '@/Components/Civic/CivicEndorsements.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, required: true },
    law: { type: Object, required: true },
    /* [{ no, source, created_at }], newest first. */
    versions: { type: Array, default: () => [] },
});

const { t } = useI18n();
const lf = useLocaleFormat(); // dates in the app language
const day = (iso) => (iso ? lf.date(new Date(iso)) : '');

const STATUS = {
    in_force: () => t('c_bill.law_status_in_force'),
    amended: () => t('c_bill.law_status_amended'),
    repealed: () => t('c_bill.law_status_repealed'),
    superseded: () => t('c_bill.law_status_superseded'),
    struck: () => t('c_bill.law_status_struck'),
};
const ORIGIN = {
    bill: () => t('c_bill.law_origin_bill'),
    referendum: () => t('c_bill.law_origin_referendum'),
    petition_initiative: () => t('c_bill.law_origin_petition'),
    judicial_remedy: () => t('c_bill.law_origin_court'),
    founding: () => t('c_bill.law_origin_founding'),
};
const SOURCE = {
    enactment: () => t('c_bill.law_source_enactment'),
    legislative_amendment: () => t('c_bill.law_source_amendment'),
    judicial_remedy: () => t('c_bill.law_source_court'),
    referendum_modification: () => t('c_bill.law_source_referendum'),
    merge_incorporation: () => t('c_bill.law_source_merge'),
};
/* A word this page does not know reads as plain text, never as a code. */
const word = (map, key) => (Object.prototype.hasOwnProperty.call(map, key) ? map[key]() : String(key || '').replace(/_/g, ' '));
const inForce = computed(() => ['in_force', 'amended'].includes(props.law.status));
</script>

<template>
    <CivicPage :surface="surface" :title="law.title">
        <template #intro>{{ t('c_bill.law_intro', { number: law.act_number, place: law.place ? law.place.name : '' }) }}</template>
        <template #about>
            <p>{{ t('c_bill.law_about') }}</p>
        </template>

        <FrameCard :title="t('c_bill.law_where')">
            <p><CivicChip :tone="inForce ? 'ok' : 'bad'" :icon="inForce ? 'check' : 'x'">{{ word(STATUS, law.status) }}</CivicChip></p>
            <dl class="civ-facts frame-card-foot">
                <dt>{{ t('c_bill.law_number') }}</dt>
                <dd data-no-i18n>{{ law.act_number }}</dd>
                <dt>{{ t('c_bill.law_from') }}</dt>
                <dd>{{ word(ORIGIN, law.origin) }}</dd>
                <template v-if="law.enacted_at"><dt>{{ t('c_bill.law_enacted') }}</dt><dd>{{ day(law.enacted_at) }}</dd></template>
                <template v-if="law.effective_at"><dt>{{ t('c_bill.law_effective') }}</dt><dd>{{ day(law.effective_at) }}</dd></template>
            </dl>
            <div class="civ-actions frame-card-foot">
                <Link v-if="law.bill_href" :href="law.bill_href" class="btn btn--secondary btn--sm">{{ t('c_bill.law_open_bill') }}</Link>
                <Link v-if="law.place" :href="law.place.href" class="btn btn--ghost btn--sm">{{ law.place.name }}</Link>
                <a :href="law.record_href" class="btn btn--ghost btn--sm">{{ t('c_bill.law_record') }}</a>
            </div>
        </FrameCard>

        <FrameCard id="law-text" :title="t('c_bill.law_text', { version: law.version })">
            <div v-if="law.text" class="civ-scroll" tabindex="0" role="region" :aria-label="t('c_bill.law_text', { version: law.version })"><pre class="law-text" data-no-i18n>{{ law.text }}</pre></div>
            <p v-else class="civ-note">{{ t('c_bill.law_no_text') }}</p>
        </FrameCard>

        <FrameCard v-if="versions.length" :title="t('c_bill.law_versions')">
            <ul class="frame-list" :aria-label="t('c_bill.law_versions')">
                <li v-for="v in versions" :key="v.no" class="frame-row">
                    <span class="civ-row-mark" aria-hidden="true">{{ v.no }}</span>
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t('c_civic_frame.bill_version', { n: v.no }) }} · {{ word(SOURCE, v.source) }}</span>
                        <span class="frame-row-s">{{ day(v.created_at) }}</span>
                    </span>
                </li>
            </ul>
        </FrameCard>

        <section class="frame-card">
            <CivicEndorsements kind="law" :subject-id="law.id" />
        </section>
    </CivicPage>
</template>

<style scoped>
.law-text { white-space: pre-wrap; overflow-wrap: anywhere; margin: 0; font-size: var(--text-sm); }
</style>
