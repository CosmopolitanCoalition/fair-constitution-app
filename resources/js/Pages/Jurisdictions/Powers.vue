<script setup>
/**
 * Jurisdictions/Powers (powers-age lane, W-0715 and W-0716): the joint and reserved powers of
 * one place. Each row says whether this place may use the power and why. Anyone may read the
 * page. A serving member of the place's legislature sees the forms that file the acts:
 * a declaration of war (F-LEG-045), a military allocation (F-LEG-046) and the age of majority
 * (F-LEG-047). The engine refuses an act the place may not use.
 */
import { computed, ref } from 'vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Card from '@/Components/Ui/Card.vue';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n({ useScope: 'global' });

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
    <Head :title="t('c_personal.pwa_title', { name: place.name })" />

    <div class="stack" style="gap: var(--space-4)">
        <header>
            <p class="eyebrow"><Link :href="`/jurisdictions/${place.slug}`">{{ place.name }}</Link></p>
            <h1>{{ t('c_personal.pwa_title', { name: place.name }) }}</h1>
            <p class="page-intro">{{ t('c_personal.pwa_intro') }}</p>
            <p>{{ placeKind }}</p>
        </header>

        <p v-if="status" class="gloss" role="status">{{ status }}</p>
        <p v-if="problem" class="gloss" role="alert" style="color: var(--status-danger-fg)">{{ problem }}</p>

        <Card as="section" :title="t('c_personal.pwa_age_title')">
            <p>{{ t('c_personal.pwa_age_value', { years: age_of_majority.value }) }}</p>
            <p class="muted">{{ age_of_majority.set_here ? t('c_personal.pwa_age_set_here') : t('c_personal.pwa_age_inherited', { years: age_of_majority.default }) }}</p>
            <p class="muted">{{ t('c_personal.pwa_age_never_votes') }}</p>
            <!-- age-and-article lane (ruling 2026-12-14): the default and who changes it. -->
            <p class="muted">{{ t('c_personal.aaa_age_rule', { years: age_of_majority.default }) }}</p>
        </Card>

        <Card v-for="group in [{ id: 'reserved', rows: reserved }, { id: 'joint', rows: joint }]" :key="group.id" as="section" :title="t(`c_personal.pwa_group_${group.id}`)">
            <p class="muted">{{ t(`c_personal.pwa_group_${group.id}_note`) }}</p>
            <div class="table-wrap"><table class="table">
                <caption class="visually-hidden">{{ t(`c_personal.pwa_group_${group.id}`) }}</caption>
                <thead>
                    <tr>
                        <th scope="col">{{ t('c_personal.pwa_col_power') }}</th>
                        <th scope="col">{{ t('c_personal.pwa_col_levels') }}</th>
                        <th scope="col">{{ t('c_personal.pwa_col_here') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="p in group.rows" :key="p.key">
                        <td>
                            <strong>{{ p.name }}</strong>
                            <p class="muted" style="margin: 0">{{ p.description }}</p>
                            <span class="citation" data-no-i18n>{{ p.citation }}<template v-if="p.form"> · {{ p.form }}</template></span>
                        </td>
                        <td>{{ levelText(p.levels) }}</td>
                        <td>
                            <strong>{{ p.may_use ? t('c_personal.pwa_yes') : t('c_personal.pwa_no') }}</strong>
                            <p class="muted" style="margin: 0">{{ reasonText(p.reason) }}</p>
                        </td>
                    </tr>
                </tbody>
            </table></div>
        </Card>

        <Card as="section" :title="t('c_personal.pwa_record_title')">
            <p v-if="!declarations.length && !allocations.length" class="muted">{{ t('c_personal.pwa_record_none') }}</p>
            <ul v-if="declarations.length">
                <li v-for="d in declarations" :key="d.id">{{ t('c_personal.pwa_record_war', { title: d.title, date: d.declared_at.slice(0, 10) }) }}</li>
            </ul>
            <ul v-if="allocations.length">
                <li v-for="a in allocations" :key="a.id">
                    {{ t('c_personal.pwa_record_allocation', { purpose: a.purpose, amount: a.amount, date: a.ends_on }) }}
                    <span class="muted"> · {{ a.status === 'ended' ? t('c_personal.pwa_status_ended') : t('c_personal.pwa_status_open') }}</span>
                </li>
            </ul>
        </Card>

        <Card v-if="can.file && legislature" as="section" :title="t('c_personal.pwa_act_title')">
            <p class="muted">{{ t('c_personal.pwa_act_note') }}</p>
            <div class="cluster">
                <Btn variant="secondary" size="sm" :disabled="!mayUse('war_declaration')" @click="open = 'war'">{{ t('c_personal.pwa_act_war') }}</Btn>
                <Btn variant="secondary" size="sm" :disabled="!mayUse('military_allocation')" @click="open = 'allocation'">{{ t('c_personal.pwa_act_allocation') }}</Btn>
                <Btn variant="secondary" size="sm" :disabled="!mayUse('age_of_majority')" @click="open = 'age'">{{ t('c_personal.pwa_act_age') }}</Btn>
            </div>

            <div v-if="open === 'war'" class="stack" style="gap: var(--space-2)">
                <p class="muted">{{ t('c_personal.pwa_war_note') }}</p>
                <label class="field-label" for="pwa-war-title">{{ t('c_personal.pwa_war_title') }}</label>
                <input id="pwa-war-title" v-model="war.title" class="field-input" maxlength="200" />
                <label class="field-label" for="pwa-war-statement">{{ t('c_personal.pwa_war_statement') }}</label>
                <textarea id="pwa-war-statement" v-model="war.statement" class="field-input" rows="4" maxlength="10000"></textarea>
                <Btn variant="primary" :disabled="war.processing || !war.title || !war.statement" @click="fileAct('war', war)">{{ t('c_personal.pwa_file') }}</Btn>
            </div>

            <div v-if="open === 'allocation'" class="stack" style="gap: var(--space-2)">
                <p class="muted">{{ legislature.term_ends_on ? t('c_personal.pwa_alloc_note', { date: legislature.term_ends_on }) : t('c_personal.pwa_alloc_no_term') }}</p>
                <label class="field-label" for="pwa-alloc-purpose">{{ t('c_personal.pwa_alloc_purpose') }}</label>
                <input id="pwa-alloc-purpose" v-model="allocation.purpose" class="field-input" maxlength="160" />
                <label class="field-label" for="pwa-alloc-amount">{{ t('c_personal.pwa_alloc_amount') }}</label>
                <input id="pwa-alloc-amount" v-model="allocation.amount" class="field-input" inputmode="decimal" />
                <label class="field-label" for="pwa-alloc-ends">{{ t('c_personal.pwa_alloc_ends') }}</label>
                <input id="pwa-alloc-ends" v-model="allocation.ends_on" type="date" class="field-input" :max="legislature.term_ends_on || undefined" />
                <Btn variant="primary" :disabled="allocation.processing || !allocation.purpose || !allocation.amount || !allocation.ends_on" @click="fileAct('allocation', allocation)">{{ t('c_personal.pwa_file') }}</Btn>
            </div>

            <div v-if="open === 'age'" class="stack" style="gap: var(--space-2)">
                <!-- age-and-article lane: no fixed bound (ruling 2026-12-14). -->
                <p class="muted">{{ t('c_personal.aaa_age_rule', { years: age_of_majority.default }) }}</p>
                <label class="field-label" for="pwa-age-value">{{ t('c_personal.pwa_age_new') }}</label>
                <input id="pwa-age-value" v-model.number="age.value" type="number" class="field-input" :min="age_of_majority.min" :max="age_of_majority.max" step="1" style="inline-size: 8rem" />
                <Btn variant="primary" :disabled="age.processing" @click="fileAct('age', age)">{{ t('c_personal.pwa_file') }}</Btn>
            </div>
        </Card>
    </div>
</template>
