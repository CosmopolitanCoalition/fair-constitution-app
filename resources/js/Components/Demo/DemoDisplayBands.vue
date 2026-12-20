<script setup>
/**
 * Demo/DemoDisplayBands - the made-up government of one place (W-0828).
 *
 * The node sends `demo` only while the display-only demo is active and the place has no real
 * legislature. Every band says in its heading that the data is made up, so a screen reader hears
 * it too. The made-up offices have no real legislature, executive or court page. W-0828: their
 * detail pages are /demo/legislature, /demo/executive and /demo/court (Pages/Demo/Institution.vue),
 * which show one band each through the `only` prop. The full member and district lists open with
 * a "show all" button, the executive lists its departments and the court lists its judges.
 * Colours come from the theme tokens, so the bands read in both themes.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Card from '@/Components/Ui/Card.vue';
import { activityLine, daysAgoText, demoText, districtsLeftOut, listView, moreText, organizationName, organizationType, toggleText } from '@/lib/demoDisplay.js';

const props = defineProps({
    demo: { type: Object, required: true },
    /** W-0828: null shows every band; 'legislature', 'executive' or 'court' shows that band only. */
    only: { type: String, default: null },
});
const shows = (band) => !props.only || props.only === band;

const { t } = useI18n({ useScope: 'global' });
const localeFmt = useLocaleFormat();
const num = (n) => localeFmt.number(Number(n ?? 0));

const leg = computed(() => props.demo.legislature ?? { seats: 0, districts: [], district_count: 0, members: [], more: 0 });
const residents = computed(() => props.demo.people?.residents ?? null);
const head = computed(() => props.demo.executive?.head ?? null);
const ministers = computed(() => props.demo.executive?.ministers ?? []);
const judges = computed(() => props.demo.court?.judges ?? []);
const organizations = computed(() => props.demo.organizations ?? []);
const activity = computed(() => props.demo.activity ?? []);
const notes = computed(() => props.demo.notes ?? []);
const districtsOpen = ref(false);
const membersOpen = ref(false);
const districtList = computed(() => listView(leg.value.districts, districtsOpen.value, districtsLeftOut(leg.value)));
const memberList = computed(() => listView(leg.value.members, membersOpen.value, leg.value.more));
const flag = computed(() => t('c_demo.demo_label_band_made_up'));
</script>

<template>
    <div class="stack demo-bands" data-demo-display-bands>
        <!-- people -->
        <Card v-if="shows('people')" as="section" class="demo-band">
            <template #title><h2>{{ t('c_demo.demo_title_people') }} <span class="demo-flag">({{ flag }})</span></h2></template>
            <p v-if="residents !== null" class="demo-figure">{{ t('c_demo.demo_label_residents', { n: num(residents) }) }}</p>
            <p v-else class="gloss">{{ t('c_demo.demo_note_population_not_measured') }}</p>
        </Card>

        <!-- chamber -->
        <Card v-if="shows('legislature')" as="section" class="demo-band" data-demo-band="legislature">
            <template #title><h2>{{ t('c_demo.demo_title_legislature') }} <span class="demo-flag">({{ flag }})</span></h2></template>
            <p class="demo-figure">{{ leg.district_count === 1 ? t('c_demo.demo_label_chamber_one', { seats: num(leg.seats) }) : t('c_demo.demo_label_chamber', { seats: num(leg.seats), districts: num(leg.district_count) }) }}</p>
            <div class="grid-2 demo-lists">
                <div>
                    <h3>{{ t('c_demo.demo_title_districts') }}</h3>
                    <ul id="demo-district-list" class="demo-list">
                        <li v-for="d in districtList.shown" :key="`d-${d.n}`">{{ t('c_demo.demo_label_district_seats', { n: num(d.n), seats: num(d.seats) }) }}</li>
                    </ul>
                    <p v-if="districtList.more > 0" class="gloss">{{ moreText(districtList.more, t, num) }}</p>
                    <button v-if="districtList.canToggle" type="button" class="demo-toggle" aria-controls="demo-district-list" :aria-expanded="districtsOpen ? 'true' : 'false'" @click="districtsOpen = !districtsOpen">{{ toggleText(districtsOpen, leg.districts.length, t, num) }}</button>
                </div>
                <div>
                    <h3>{{ t('c_demo.demo_title_members') }}</h3>
                    <ul id="demo-member-list" class="demo-list">
                        <li v-for="(m, i) in memberList.shown" :key="`m-${i}`">{{ m.name }} <span class="gloss">{{ t('c_demo.demo_label_member_district', { n: num(m.district) }) }}</span></li>
                    </ul>
                    <p v-if="memberList.more > 0" class="gloss">{{ moreText(memberList.more, t, num) }}</p>
                    <button v-if="memberList.canToggle" type="button" class="demo-toggle" aria-controls="demo-member-list" :aria-expanded="membersOpen ? 'true' : 'false'" @click="membersOpen = !membersOpen">{{ toggleText(membersOpen, leg.members.length, t, num) }}</button>
                </div>
            </div>
        </Card>

        <div :class="{ 'grid-2': !only }">
            <!-- executive -->
            <Card v-if="shows('executive')" as="section" class="demo-band" data-demo-band="executive">
                <template #title><h2>{{ t('c_demo.demo_title_executive') }} <span class="demo-flag">({{ flag }})</span></h2></template>
                <dl v-if="head" class="demo-facts">
                    <dt>{{ demoText(t, head.role_key) }}</dt><dd>{{ head.name }}</dd>
                </dl>
                <h3 class="demo-sub">{{ t('c_demo.demo_title_departments') }}</h3>
                <dl class="demo-facts">
                    <template v-for="(m, i) in ministers" :key="`x-${i}`"><dt>{{ demoText(t, m.department_key) }}</dt><dd>{{ m.name }} <span class="gloss">{{ demoText(t, m.role_key) }}</span></dd></template>
                </dl>
            </Card>

            <!-- court -->
            <Card v-if="shows('court')" as="section" class="demo-band" data-demo-band="court">
                <template #title><h2>{{ t('c_demo.demo_title_court') }} <span class="demo-flag">({{ flag }})</span></h2></template>
                <p class="demo-figure">{{ t('c_demo.demo_label_judges', { n: num(judges.length) }) }}</p>
                <ul class="demo-list">
                    <li v-for="(j, i) in judges" :key="`j-${i}`">{{ j.name }}</li>
                </ul>
            </Card>

            <!-- organizations -->
            <Card v-if="shows('organizations')" as="section" class="demo-band">
                <template #title><h2>{{ t('c_demo.demo_title_organizations') }} <span class="demo-flag">({{ flag }})</span></h2></template>
                <ul class="demo-list">
                    <li v-for="(o, i) in organizations" :key="`o-${i}`">{{ organizationName(o, t) }} <span class="gloss">{{ organizationType(o, t) }}</span></li>
                </ul>
            </Card>

            <!-- activity -->
            <Card v-if="shows('activity')" as="section" class="demo-band">
                <template #title><h2>{{ t('c_demo.demo_title_activity') }} <span class="demo-flag">({{ flag }})</span></h2></template>
                <ul class="demo-list">
                    <li v-for="(a, i) in activity" :key="`a-${i}`">{{ activityLine(a, t, num) }} <span class="gloss">{{ daysAgoText(a.days_ago, t, num) }}</span></li>
                </ul>
            </Card>
        </div>

        <!-- notes -->
        <Card v-if="notes.length && shows('notes')" as="section" class="demo-band">
            <template #title><h2>{{ t('c_demo.demo_title_notes') }} <span class="demo-flag">({{ flag }})</span></h2></template>
            <ul class="demo-list">
                <li v-for="k in notes" :key="k">{{ demoText(t, k) }}</li>
            </ul>
        </Card>
    </div>
</template>

<style scoped>
.demo-bands { gap: var(--space-6); }
.demo-band { border-inline-start: 3px dashed var(--gov-border-strong); }
.demo-flag { color: var(--gov-fg-muted); font-weight: normal; font-size: 0.85em; }
.demo-figure { color: var(--gov-fg); font-weight: 600; margin: 0 0 var(--space-3); }
.demo-lists h3, .demo-sub { color: var(--gov-fg); margin: 0 0 var(--space-2); font-size: 1rem; }
.demo-sub { margin-block-start: var(--space-4); }
.demo-toggle {
    margin-block-start: var(--space-2);
    padding: 0;
    border: 0;
    background: none;
    color: var(--gov-link);
    font: inherit;
    text-decoration: underline;
    cursor: pointer;
}
.demo-list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: grid;
    gap: var(--space-1);
    color: var(--gov-fg);
}
.demo-facts { display: grid; grid-template-columns: max-content minmax(0, 1fr); gap: var(--space-1) var(--space-4); margin: 0; }
.demo-facts dt { color: var(--gov-fg-muted); }
.demo-facts dd { margin: 0; color: var(--gov-fg); }
</style>
