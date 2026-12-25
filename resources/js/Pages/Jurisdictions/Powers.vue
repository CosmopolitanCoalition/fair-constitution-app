<script setup>
/**
 * Jurisdictions/Powers (powers-age lane, W-0715 and W-0716): the joint and reserved powers of
 * one place. Each row says whether this place may use the power and why. Anyone may read the
 * page. A serving member of the place's legislature sees the forms that file the acts:
 * a declaration of war (F-LEG-045), a military allocation (F-LEG-046) and the age of majority
 * (F-LEG-047). The engine refuses an act the place may not use.
 */
import { computed, ref } from 'vue';
import { useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Btn from '@/Components/Ui/Btn.vue';
import { formatMoney } from '@/lib/money.js';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n({ useScope: 'global' });
const localeFmt = useLocaleFormat();

const props = defineProps({
    place: { type: Object, required: true },
    features: { type: Object, required: true },
    powers: { type: Array, default: () => [] },
    age_of_majority: { type: Object, required: true },
    legislature: { type: Object, default: null },
    declarations: { type: Array, default: () => [] },
    allocations: { type: Array, default: () => [] },
    can: { type: Object, default: () => ({ file: false }) },
});

const page = usePage();
const status = computed(() => page.props.flash?.status ?? null);
const problem = computed(() => page.props.errors?.constitution ?? null);
const joint = computed(() => props.powers.filter(p => p.kind === 'joint'));
const reserved = computed(() => props.powers.filter(p => p.kind === 'reserved'));
const mayUse = key => !!props.powers.find(p => p.key === key)?.may_use;

const levelText = level => t(`c_personal.pwa_level_${level}`);
const reasonText = reason => t(`c_personal.pwa_reason_${reason}`);
const placeKind = computed(() => {
    if (props.features.is_root) return t('c_personal.pwa_kind_top');
    return props.features.has_constituents ? t('c_personal.pwa_kind_encompassing') : t('c_personal.pwa_kind_leaf');
});

const open = ref('');
const war = useForm({ title: '', statement: '' });
const allocation = useForm({ purpose: '', amount: '', ends_on: '' });
const age = useForm({ value: props.age_of_majority.value });
const fileAct = (act, form) => form.post(`/legislatures/${props.legislature.id}/powers/${act}`, { preserveScroll: true, onSuccess: () => { open.value = ''; } });
</script>

<template>
    <CivicPage :title="t('c_personal.pwa_title', { name: place.name })" :area="t('c_civic_frame.area_places')">
        <template #intro>{{ t('c_personal.pwa_intro') }}</template>
        <template #actions>
            <CivicChip tone="info" icon="globe">{{ placeKind }}</CivicChip>
        </template>

        <p v-if="status" class="civ-note" role="status">{{ status }}</p>
        <p v-if="problem" class="field-error" role="alert">{{ problem }}</p>

        <FrameCard :title="t('c_personal.pwa_age_title')">
            <p>{{ t('c_personal.pwa_age_value', { years: age_of_majority.value }) }}</p>
            <p class="civ-note">{{ age_of_majority.set_here ? t('c_personal.pwa_age_set_here') : t('c_personal.pwa_age_inherited', { years: age_of_majority.default }) }}</p>
            <p class="civ-note">{{ t('c_personal.pwa_age_never_votes') }}</p>
            <!-- age-and-article lane (ruling 2026-12-14): the default and who changes it. -->
            <p class="civ-note">{{ t('c_personal.aaa_age_rule', { years: age_of_majority.default }) }}</p>
        </FrameCard>

        <FrameCard v-for="group in [{ id: 'reserved', rows: reserved }, { id: 'joint', rows: joint }]" :key="group.id" :title="t(`c_personal.pwa_group_${group.id}`)">
            <p class="civ-note">{{ t(`c_personal.pwa_group_${group.id}_note`) }}</p>
            <EmptyState v-if="!group.rows.length" icon="info" :title="t('c_civic_frame.rd_pw_none')" />
            <ul v-else class="frame-list">
                <li v-for="p in group.rows" :key="p.key" class="frame-row pw-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ p.name }}</span>
                        <span class="frame-row-s">{{ p.description }}</span>
                        <span class="frame-row-s">{{ t('c_personal.pwa_col_levels') }}: {{ levelText(p.levels) }}</span>
                        <span class="frame-row-s">{{ reasonText(p.reason) }}</span>
                        <span v-if="p.citation" class="civ-note" data-no-i18n>{{ p.citation }}</span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip v-if="p.may_use" tone="ok" icon="check">{{ t('c_personal.pwa_col_here') }}: {{ t('c_personal.pwa_yes') }}</CivicChip>
                        <CivicChip v-else tone="muted" icon="minus">{{ t('c_personal.pwa_col_here') }}: {{ t('c_personal.pwa_no') }}</CivicChip>
                    </span>
                </li>
            </ul>
        </FrameCard>

        <FrameCard :title="t('c_personal.pwa_record_title')">
            <EmptyState v-if="!declarations.length && !allocations.length" icon="info" :title="t('c_personal.pwa_record_none')" />
            <ul v-else class="frame-list">
                <li v-for="d in declarations" :key="'d' + d.id" class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-t">{{ t('c_personal.pwa_record_war', { title: d.title, date: localeFmt.day(d.declared_at) }) }}</span></span>
                </li>
                <li v-for="a in allocations" :key="'a' + a.id" class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-t">{{ t('c_personal.pwa_record_allocation', { purpose: a.purpose, amount: formatMoney(a.amount), date: localeFmt.day(a.ends_on) }) }}</span></span>
                    <span class="frame-row-end">
                        <CivicChip v-if="a.status === 'ended'" tone="muted" icon="minus">{{ t('c_personal.pwa_status_ended') }}</CivicChip>
                        <CivicChip v-else tone="info" icon="clock">{{ t('c_personal.pwa_status_open') }}</CivicChip>
                    </span>
                </li>
            </ul>
        </FrameCard>

        <FrameCard :title="t('c_personal.pwa_act_title')">
            <template v-if="can.file && legislature">
                <p class="civ-note">{{ t('c_personal.pwa_act_note') }}</p>
                <div class="civ-actions frame-card-foot">
                    <Btn variant="secondary" size="sm" :pressed="open === 'war'" :disabled="!mayUse('war_declaration')" @click="open = 'war'">{{ t('c_personal.pwa_act_war') }}</Btn>
                    <Btn variant="secondary" size="sm" :pressed="open === 'allocation'" :disabled="!mayUse('military_allocation')" @click="open = 'allocation'">{{ t('c_personal.pwa_act_allocation') }}</Btn>
                    <Btn variant="secondary" size="sm" :pressed="open === 'age'" :disabled="!mayUse('age_of_majority')" @click="open = 'age'">{{ t('c_personal.pwa_act_age') }}</Btn>
                </div>
                <p v-if="!mayUse('war_declaration') || !mayUse('military_allocation') || !mayUse('age_of_majority')" class="civ-note">{{ t('c_civic_frame.rd_pw_disabled_why') }}</p>

                <div v-if="open === 'war'" class="civ-form pw-form frame-card-foot">
                    <p class="civ-note">{{ t('c_personal.pwa_war_note') }}</p>
                    <label class="field-label" for="pwa-war-title">{{ t('c_personal.pwa_war_title') }}</label>
                    <input id="pwa-war-title" v-model="war.title" class="field-input" maxlength="200" />
                    <label class="field-label" for="pwa-war-statement">{{ t('c_personal.pwa_war_statement') }}</label>
                    <textarea id="pwa-war-statement" v-model="war.statement" class="field-input" rows="4" maxlength="10000"></textarea>
                    <div class="civ-actions"><Btn variant="primary" :disabled="war.processing || !war.title || !war.statement" @click="fileAct('war', war)">{{ t('c_personal.pwa_file') }}</Btn></div>
                </div>

                <div v-if="open === 'allocation'" class="civ-form pw-form frame-card-foot">
                    <p class="civ-note">{{ legislature.term_ends_on ? t('c_personal.pwa_alloc_note', { date: legislature.term_ends_on }) : t('c_personal.pwa_alloc_no_term') }}</p>
                    <label class="field-label" for="pwa-alloc-purpose">{{ t('c_personal.pwa_alloc_purpose') }}</label>
                    <input id="pwa-alloc-purpose" v-model="allocation.purpose" class="field-input" maxlength="160" />
                    <label class="field-label" for="pwa-alloc-amount">{{ t('c_personal.pwa_alloc_amount') }}</label>
                    <input id="pwa-alloc-amount" v-model="allocation.amount" class="field-input" inputmode="decimal" />
                    <label class="field-label" for="pwa-alloc-ends">{{ t('c_personal.pwa_alloc_ends') }}</label>
                    <input id="pwa-alloc-ends" v-model="allocation.ends_on" type="date" class="field-input" :max="legislature.term_ends_on || undefined" />
                    <div class="civ-actions"><Btn variant="primary" :disabled="allocation.processing || !allocation.purpose || !allocation.amount || !allocation.ends_on" @click="fileAct('allocation', allocation)">{{ t('c_personal.pwa_file') }}</Btn></div>
                </div>

                <div v-if="open === 'age'" class="civ-form pw-form frame-card-foot">
                    <!-- age-and-article lane: no fixed bound (ruling 2026-12-14). -->
                    <p class="civ-note">{{ t('c_personal.aaa_age_rule', { years: age_of_majority.default }) }}</p>
                    <label class="field-label" for="pwa-age-value">{{ t('c_personal.pwa_age_new') }}</label>
                    <input id="pwa-age-value" v-model.number="age.value" type="number" class="field-input pw-age" :min="age_of_majority.min" :max="age_of_majority.max" step="1" />
                    <div class="civ-actions"><Btn variant="primary" :disabled="age.processing" @click="fileAct('age', age)">{{ t('c_personal.pwa_file') }}</Btn></div>
                </div>
            </template>
            <p v-else class="civ-note">{{ t('c_civic_frame.rd_pw_who_may') }}</p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.pw-row { flex-wrap: wrap; align-items: flex-start; }
.pw-form { max-inline-size: 40rem; }
.pw-age { inline-size: 8rem; }
</style>
