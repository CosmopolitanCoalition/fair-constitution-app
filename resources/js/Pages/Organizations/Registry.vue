<script setup>
/**
 * Organizations/Registry — All organizations (lane R3, the Organizations space).
 * Find an organization, start one, or join one. Every person may read the list;
 * starting one needs a confirmed home place (the controller and engine decide).
 */
import { tail } from '@/lib/joinText.js';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { computed, nextTick, ref, watch } from 'vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import ReferenceText from '@/Components/Ui/ReferenceText.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';

defineOptions({ layout: AppShellV2 });
const localeFmt = useLocaleFormat();
const { t } = useI18n();
const props = defineProps({
    surface: { type: Object, required: true },
    directory: { type: Object, required: true },
    filters: { type: Object, required: true },
    createForm: { type: Object, required: true },
    isAssociated: { type: Boolean, default: false },
    // Lane people (W-0780, design S2.7): the organizations the person acts for and the saved plans.
    startCard: { type: Object, default: null },
});
const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

/* Plain words for the kinds and structures. A value with no label reads with spaces, never underscores. */
const KIND = {
    political_party: 'c_institutions.org_detail.type_political_party',
    business: 'c_institutions.org_detail.type_business',
    nonprofit: 'c_institutions.org_detail.type_nonprofit',
    common_good_corp: 'c_institutions.org_detail.type_common_good_corp',
    informal: 'c_institutions.org_detail.type_informal',
};
const STRUCT = {
    sole: 'c_institutions.org_detail.struct_sole',
    equal_partnership: 'c_institutions.org_detail.struct_equal_partnership',
    unequal_partnership: 'c_institutions.org_detail.struct_unequal_partnership',
    stock: 'c_institutions.org_detail.struct_stock',
    member_owned: 'c_institutions.org_detail.struct_member_owned',
    nonprofit: 'c_institutions.org_detail.struct_nonprofit',
    partnership: 'c_institutions.transfers_conversions.opt_partnership',
    worker_owned: 'c_institutions.transfers_conversions.opt_worker_owned',
    employee_owned: 'c_institutions.transfers_conversions.opt_employee_owned',
};
const plain = (s) => (s ? String(s).replaceAll('_', ' ') : '');
const kindLabel = (v) => (KIND[v] ? t(KIND[v]) : plain(v));
const structLabel = (v) => (STRUCT[v] ? t(STRUCT[v]) : plain(v));
const fmt = (n) => localeFmt.number(Number(n ?? 0));

const search = ref({ ...props.filters.selected });
const loading = ref(false);
watch(() => props.filters.selected, (value) => { search.value = { ...value }; });
function visit(url, data = {}) {
    router.get(url, data, {
        only: ['directory', 'filters', 'jurisdictionContext'], preserveState: true,
        onStart: () => { loading.value = true; },
        onFinish: () => { loading.value = false; },
    });
}
function applyFilters() {
    visit('/organizations', Object.fromEntries(Object.entries(search.value).filter(([, value]) => value !== '')));
}
function clearFilters() { search.value = { q: '', type: '', structure: '', jurisdiction: '' }; applyFilters(); }
const hasFilters = computed(() => Object.values(props.filters.selected).some(Boolean));

/* Start an organization (the registration act). The form id rides the request, as the shared form card did. */
/* ?start=1 (from My organizations and the space home) opens the registration at once. */
const registrationOpen = ref(props.isAssociated && new URL(String(page.url || '/'), 'http://page.invalid').searchParams.get('start') === '1');
const registration = ref(null);
async function startHere() {
    registrationOpen.value = true;
    await nextTick();
    registration.value?.scrollIntoView?.({ block: 'start' });
    registration.value?.querySelector?.('input')?.focus?.();
}
const registerForm = useForm({
    type: props.createForm.types[0] ?? 'business',
    structure: props.createForm.structures[0]?.value ?? null,
    name: '', jurisdiction_id: props.createForm.jurisdictionOptions[0]?.id ?? null, purpose: '',
});
watch(() => registerForm.type, (type) => {
    registerForm.structure = type === 'informal' ? null : registerForm.structure ?? props.createForm.structures[0]?.value ?? null;
});
const selectedStructureGloss = computed(() => props.createForm.structures.find((s) => s.value === registerForm.structure)?.rule_gloss ?? null);
function submitRegistration() {
    registerForm.transform((data) => ({ ...data, form_id: 'F-IND-012' })).post('/organizations', { preserveScroll: true });
}
const JOIN_HREF = '/setup/walk/S2.7';
</script>

<template>
    <div class="frame-page">
        <SpaceHead space="organizations" :title="t('c_orgspace.reg_title')" :intro="t('c_institutions.registry.intro')">
            <button v-if="isAssociated" type="button" class="btn btn--primary btn--sm" @click="startHere">{{ t('c_orgspace.start_org') }}</button>
            <Link v-else href="/workspace?part=community" class="btn btn--primary btn--sm">{{ t('c_orgspace.start_org') }}</Link>
            <Link :href="JOIN_HREF" class="btn btn--ghost btn--sm">{{ t('c_orgspace.join_org') }}</Link>
        </SpaceHead>

        <Banner v-if="flashStatus" tone="info" role="status"><ReferenceText>{{ flashStatus }}</ReferenceText></Banner>
        <Banner v-if="constitutionError" tone="emergency" role="alert"><ReferenceText>{{ constitutionError }}</ReferenceText></Banner>

        <!-- Lane GF6-B: the guided flow of founding an organization. -->
        <FlowLaunchCards surface="organizations.start" :level="2" />

        <!-- Start an organization: the real registration. Opens from the head button. -->
        <section v-if="isAssociated && registrationOpen" ref="registration" class="frame-card" aria-labelledby="reg-start-h">
            <div class="frame-card-head"><h2 id="reg-start-h">{{ t('c_institutions.registry.start_org') }}</h2></div>
            <p class="reg-muted">{{ t('c_institutions.registry.start_org_hint') }}</p>
            <form class="reg-form" novalidate @submit.prevent="submitRegistration">
                <input type="hidden" name="form_id" value="F-IND-012" />
                <Field :label="t('c_institutions.registry.name_label')" :error="registerForm.errors.name" required>
                    <template #control="{ id, describedBy, invalid }">
                        <input :id="id" v-model="registerForm.name" class="field-input" maxlength="160" :aria-invalid="invalid || undefined" :aria-describedby="describedBy" />
                    </template>
                </Field>
                <Field :label="t('c_institutions.registry.type_field_label')" :error="registerForm.errors.type">
                    <template #control="{ id }">
                        <select :id="id" v-model="registerForm.type" class="select">
                            <option v-for="type in createForm.types" :key="type" :value="type">{{ kindLabel(type) }}</option>
                        </select>
                    </template>
                </Field>
                <Field v-if="registerForm.type !== 'informal'" :label="t('c_institutions.registry.ownership_label')" :error="registerForm.errors.structure" :hint="selectedStructureGloss">
                    <template #control="{ id, describedBy }">
                        <select :id="id" v-model="registerForm.structure" class="select" :aria-describedby="describedBy">
                            <option v-for="s in createForm.structures" :key="s.value" :value="s.value">{{ s.label }}</option>
                        </select>
                    </template>
                </Field>
                <Field :label="t('c_orgspace.reg_home_place')" :error="registerForm.errors.jurisdiction_id">
                    <template #control="{ id }">
                        <select :id="id" v-model="registerForm.jurisdiction_id" class="select">
                            <option v-for="j in createForm.jurisdictionOptions" :key="j.id" :value="j.id">{{ j.name }}</option>
                        </select>
                    </template>
                </Field>
                <Field :label="t('c_institutions.registry.purpose_label')" :error="registerForm.errors.purpose">
                    <template #control="{ id }">
                        <textarea :id="id" v-model="registerForm.purpose" class="field-input" rows="2"></textarea>
                    </template>
                </Field>
                <p class="reg-muted">{{ t('c_orgspace.reg_cgc_note') }}</p>
                <div class="frame-card-foot">
                    <button type="submit" class="btn btn--primary" :disabled="registerForm.processing">
                        {{ registerForm.processing ? t('c_institutions.registry.registering') : t('c_institutions.registry.register_submit') }}
                    </button>
                    <button type="button" class="btn btn--ghost" @click="registrationOpen = false">{{ t('c_orgspace.cancel') }}</button>
                </div>
            </form>
        </section>

        <!-- A person with no home place yet: starting one waits on that step. Reading stays open. -->
        <EmptyState v-if="!isAssociated" icon="map-pin" :title="t('c_orgspace.reg_need_home_title')" :body="t('c_orgspace.reg_need_home_body')">
            <Link href="/workspace?part=community" class="btn btn--primary btn--sm">{{ t('c_orgspace.reg_need_home_action') }}</Link>
        </EmptyState>

        <FrameCard v-if="startCard" :title="t('c_institutions.registry.start_join_title')" data-card="start-or-join">
            <p class="reg-muted">{{ t('c_institutions.registry.start_join_line') }}</p>
            <template v-if="startCard.mine?.length">
                <h3 class="reg-sub">{{ t('c_institutions.registry.start_join_mine') }}</h3>
                <ul class="frame-list">
                    <li v-for="o in startCard.mine" :key="o.id">
                        <Link :href="'/organizations/' + o.id" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t">{{ o.name }}</span></span>
                            <Icon name="chevron-right" size="sm" />
                        </Link>
                    </li>
                </ul>
            </template>
            <template v-if="startCard.plans?.length">
                <h3 class="reg-sub">{{ t('c_institutions.registry.start_join_plans') }}</h3>
                <ul class="frame-list">
                    <li v-for="p in startCard.plans" :key="p.id" class="frame-row">
                        <span class="frame-row-main">
                            <Link v-if="p.organization_id" :href="'/organizations/' + p.organization_id" class="frame-row-t">{{ p.name }}</Link>
                            <span v-else class="frame-row-t">{{ p.name }}</span>
                            <span v-if="p.status === 'planned'" class="frame-row-s">{{ t('c_institutions.registry.start_join_plan_waits') }}</span>
                        </span>
                    </li>
                </ul>
            </template>
            <p class="reg-muted">{{ t('c_institutions.registry.start_join_join_note') }}</p>
            <div class="frame-card-foot">
                <button v-if="isAssociated" type="button" class="btn btn--ghost btn--sm" @click="startHere">{{ t('c_institutions.registry.start_join_start') }}</button>
                <Link class="btn btn--ghost btn--sm" href="/setup/walk/S2.7">{{ t('c_institutions.registry.start_join_guided') }}</Link>
            </div>
        </FrameCard>

        <FrameCard :title="t('c_institutions.registry.find_title')">
            <form class="reg-filters" role="search" @submit.prevent="applyFilters">
                <label>{{ t('c_institutions.registry.name_begins') }}<input v-model="search.q" type="search" maxlength="120" class="field-input" /></label>
                <label>{{ t('c_institutions.registry.type_label') }}<select v-model="search.type" class="select"><option value="">{{ t('c_institutions.registry.all_types') }}</option><option v-for="type in filters.types" :key="type" :value="type">{{ kindLabel(type) }}</option></select></label>
                <label>{{ t('c_institutions.registry.structure_label') }}<select v-model="search.structure" class="select"><option value="">{{ t('c_institutions.registry.all_structures') }}</option><option v-for="type in filters.structures" :key="type" :value="type">{{ structLabel(type) }}</option></select></label>
                <label>{{ t('c_institutions.registry.place_label') }}<select v-model="search.jurisdiction" class="select"><option value="">{{ t('c_institutions.registry.worldwide') }}</option><option v-for="place in filters.jurisdictions" :key="place.id" :value="place.id">{{ place.name }}</option></select></label>
                <div class="reg-filter-actions">
                    <button type="submit" class="btn btn--primary" :disabled="loading">{{ t('c_institutions.registry.search') }}</button>
                    <button v-if="hasFilters" type="button" class="btn btn--ghost" :disabled="loading" @click="clearFilters">{{ t('c_institutions.registry.clear_filters') }}</button>
                </div>
            </form>
            <p class="reg-muted">{{ t('c_institutions.registry.search_hint') }} <Link href="/jurisdictions">{{ t('c_institutions.registry.browse_places') }}</Link>{{ tail(t('c_institutions.registry.search_hint_after')) }}</p>

            <div :aria-busy="loading">
                <p class="reg-count" role="status" aria-live="polite">{{ loading ? t('c_institutions.registry.loading_orgs') : t('c_institutions.registry.orgs_on_page', { count: directory.organizations.length }) }}</p>
                <ul v-if="directory.organizations.length" class="frame-list" :aria-label="t('c_institutions.registry.orgs_caption')">
                    <li v-for="row in directory.organizations" :key="row.id" class="frame-row">
                        <span class="frame-row-main">
                            <Link :href="row.href" class="frame-row-t">{{ row.name }}</Link>
                            <span class="frame-row-s">
                                {{ kindLabel(row.type) }}<template v-if="row.structure"> · {{ structLabel(row.structure) }}</template><template v-if="row.jurisdiction"> · {{ row.jurisdiction.name }}</template>
                            </span>
                            <span class="frame-row-s">
                                {{ t('c_orgspace.reg_workers', { n: fmt(row.workers) }) }} · {{ t('c_orgspace.reg_endorsements', { n: fmt(row.endorsement_count) }) }} ·
                                <Link v-if="row.board" :href="'/organizations/co-determination?org=' + row.id">{{ t('c_institutions.registry.worker_seats_required', { n: fmt(row.board.worker_seats) }) }}</Link>
                                <template v-else>{{ t('c_institutions.registry.no_board') }}</template>
                            </span>
                        </span>
                        <span class="frame-row-end">
                            <span v-if="row.carried_by === 'template'" class="frame-chip frame-chip--muted"><Icon name="building" size="sm" />{{ t('c_orgspace.reg_carried_by_template') }}</span>
                            <span v-if="row.monopoly_pending" class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t('c_institutions.registry.acquisition_review') }}</span>
                            <Link :href="row.href" class="btn btn--ghost btn--sm" :aria-label="t('c_orgspace.open_named', { name: row.name })">{{ t('c_orgspace.open') }}</Link>
                        </span>
                    </li>
                </ul>
                <EmptyState v-else icon="search" :title="t('c_institutions.registry.no_match_title')" :body="hasFilters ? t('c_institutions.registry.no_match_body') : t('c_orgspace.reg_none_body')">
                    <button v-if="hasFilters" type="button" class="btn btn--ghost btn--sm" @click="clearFilters">{{ t('c_institutions.registry.clear_filters') }}</button>
                    <button v-else-if="isAssociated" type="button" class="btn btn--primary btn--sm" @click="startHere">{{ t('c_orgspace.start_org') }}</button>
                </EmptyState>
                <nav v-if="directory.previous || directory.next" class="frame-card-foot" :aria-label="t('c_institutions.registry.pages_aria')">
                    <Link v-if="directory.previous" :href="directory.previous" :only="['directory','filters','jurisdictionContext']" rel="prev" class="btn btn--ghost btn--sm">{{ t('c_institutions.registry.previous_orgs') }}</Link>
                    <Link v-if="directory.next" :href="directory.next" :only="['directory','filters','jurisdictionContext']" rel="next" class="btn btn--ghost btn--sm">{{ t('c_institutions.registry.next_orgs') }}</Link>
                </nav>
            </div>
        </FrameCard>
    </div>
</template>

<style scoped>
.reg-muted, .reg-count { margin: 0 0 var(--space-2); color: var(--gov-fg-muted); overflow-wrap: anywhere; }
.reg-sub { margin: var(--space-3) 0 var(--space-1); font-size: var(--text-base); }
.reg-form { display: flex; flex-direction: column; gap: var(--space-3); max-inline-size: 40rem; }
.reg-filters { display: flex; flex-wrap: wrap; align-items: end; gap: var(--space-3); margin-block-end: var(--space-2); }
.reg-filters label { display: grid; gap: var(--space-1); flex: 1 1 12rem; min-inline-size: 0; font-weight: 600; }
.reg-filters input, .reg-filters select { inline-size: 100%; min-inline-size: 0; }
.reg-filter-actions { display: flex; flex-wrap: wrap; gap: var(--space-2); }
.reg-filters :is(input, select), .reg-form :is(input, select), .frame-page :is(.btn) { min-block-size: var(--frame-target, 2.75rem); }
.btn:focus-visible, a:focus-visible, select:focus-visible, input:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: 2px; }
</style>
