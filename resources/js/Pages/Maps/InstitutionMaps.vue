<script setup>
/**
 * Maps/InstitutionMaps: the maps one institution holds (GET /institution-maps/{type}/{id}, work row W-0711).
 * A legislature, a court, a municipal area of a place and an organization may each hold maps. A map has a
 * purpose and named areas; each area is a list of whole places. No boundary is drawn here, and a map
 * changes no election district.
 * A member of the legislature files a map for a vote. The agent of an organization records it at once.
 */
import { computed, ref } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, required: true },
    /* { type: 'legislature'|'judiciary'|'place'|'organization', id, name, href, subject } */
    holder: { type: Object, required: true },
    maps: { type: Array, default: () => [] },
    canFile: { type: Boolean, default: false },
    postUrl: { type: String, required: true },
});

const { t } = useI18n();
const lf = useLocaleFormat(); // dates in the app language
const page = usePage();
const w = (key, named) => t('c_institutions.maps.' + key, named || {});
const flash = computed(() => page.props.flash?.status ?? null);
const isOrg = computed(() => props.holder.type === 'organization');

const STATUS = {
    active: () => w('status_active'),
    proposed: () => w('status_proposed'),
    archived: () => w('status_archived'),
    rejected: () => w('status_rejected'),
};
const statusWord = (s) => (STATUS[s] ? STATUS[s]() : '');
const statusTone = (s) => (s === 'active' ? 'ok' : s === 'rejected' ? 'bad' : 'muted');

/* The form: each area holds { name, places: [{ id, name }] }. Only the ids are sent. */
const form = useForm({ name: '', purpose: props.holder.subject || '', description: '', areas: [{ name: '', places: [] }] });
const addArea = () => form.areas.push({ name: '', places: [] });
const dropArea = (i) => form.areas.splice(i, 1);

/* One search field; a found place goes to the area the person chose. */
const target = ref(0);
const q = ref('');
const found = ref([]);
const searched = ref(false);
let timer = null;
let asked = 0;
const label = (p) => (p.parent_name ? w('place_in', { place: p.name, parent: p.parent_name }) : p.name);
const used = (id) => form.areas.some((a) => a.places.some((p) => p.id === id));
async function search() {
    const text = q.value.trim();
    const mine = ++asked;
    if (text.length < 2) { found.value = []; searched.value = false; return; }
    let rows = [];
    try {
        const r = await fetch('/civic/jurisdictions/search?q=' + encodeURIComponent(text), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        rows = r.ok ? (await r.json()).results || [] : [];
    } catch { rows = []; }
    if (mine !== asked) return;
    found.value = rows;
    searched.value = true;
}
function typed() { clearTimeout(timer); timer = setTimeout(search, 300); }
function addPlace(p) {
    const area = form.areas[target.value] || form.areas[0];
    if (!area || used(p.id)) return;
    area.places.push({ id: p.id, name: label(p) });
}
const dropPlace = (area, id) => { area.places = area.places.filter((p) => p.id !== id); };
const ready = computed(() => form.name.trim() !== '' && form.purpose.trim() !== '' && form.areas.length > 0
    && form.areas.every((a) => a.name.trim() !== '' && a.places.length > 0));
const errors = computed(() => [...new Set([...Object.values(form.errors), page.props.errors?.constitution].flat().filter(Boolean))].join(' '));
function submit() {
    if (!ready.value || form.processing) return;
    form.transform((d) => ({ ...d, areas: d.areas.map((a) => ({ name: a.name, places: a.places.map((p) => p.id) })) }))
        .post(props.postUrl, { preserveScroll: true, onSuccess: () => { form.reset(); form.areas = [{ name: '', places: [] }]; target.value = 0; found.value = []; q.value = ''; } });
}
</script>

<template>
    <CivicPage :surface="surface" :area="false" :title="w('title', { name: holder.name })">
        <template #intro>{{ w('intro') }}</template>
        <template #actions><Link :href="holder.href" class="btn btn--ghost btn--sm">{{ holder.name }}</Link></template>
        <template #about><p>{{ w('about') }}</p></template>

        <Banner v-if="flash" tone="info" role="status">{{ flash }}</Banner>

        <FrameCard v-for="m in maps" :key="m.id" :title="m.name" :data-map-status="m.status">
            <p class="im-chips">
                <CivicChip :tone="statusTone(m.status)" :icon="m.status === 'active' ? 'check' : 'landmark'">{{ statusWord(m.status) }}</CivicChip>
                <CivicChip tone="muted" icon="flag">{{ w('purpose_is', { purpose: m.purpose }) }}</CivicChip>
            </p>
            <p v-if="m.adopted_at" class="civ-note">{{ w('since', { date: lf.date(new Date(m.adopted_at)) }) }}</p>
            <p v-if="m.description" class="im-text">{{ m.description }}</p>
            <dl class="civ-facts frame-card-foot">
                <template v-for="a in m.areas" :key="a.id">
                    <dt>{{ a.name }}</dt>
                    <dd class="im-places"><Link v-for="p in a.places" :key="p.id" :href="p.href" class="frame-chip frame-chip--muted">{{ p.name }}</Link></dd>
                </template>
            </dl>
        </FrameCard>
        <EmptyState v-if="maps.length === 0" icon="landmark" :title="w('none')" :body="w('none_body')" />

        <FrameCard v-if="canFile" :title="isOrg ? w('new_org') : w('new')">
            <p class="civ-note">{{ isOrg ? w('new_org_note') : w('new_note') }}</p>
            <form class="civ-form" novalidate @submit.prevent="submit">
                <Field :label="w('f_name')" required>
                    <template #control="{ id }"><input :id="id" v-model="form.name" class="field-input" maxlength="160" required /></template>
                </Field>
                <Field :label="w('f_purpose')" :hint="w('f_purpose_hint')" required>
                    <template #control="{ id, describedBy }"><input :id="id" v-model="form.purpose" class="field-input" maxlength="120" required :aria-describedby="describedBy" /></template>
                </Field>
                <Field :label="w('f_description')">
                    <template #control="{ id }"><textarea :id="id" v-model="form.description" class="field-input" rows="2" maxlength="4000" /></template>
                </Field>

                <fieldset v-for="(a, i) in form.areas" :key="i" class="im-area">
                    <legend>{{ w('area_n', { n: i + 1 }) }}</legend>
                    <Field :label="w('f_area')" required>
                        <template #control="{ id }"><input :id="id" v-model="a.name" class="field-input" maxlength="160" required /></template>
                    </Field>
                    <ul v-if="a.places.length" class="im-places" :aria-label="w('places_of', { n: i + 1 })">
                        <li v-for="p in a.places" :key="p.id">
                            <Btn size="sm" variant="ghost" type="button" :aria-label="w('drop_place', { place: p.name })" @click="dropPlace(a, p.id)">{{ p.name }} ×</Btn>
                        </li>
                    </ul>
                    <p v-else class="civ-note">{{ w('area_empty') }}</p>
                    <Btn v-if="form.areas.length > 1" size="sm" variant="ghost" type="button" @click="dropArea(i); target = 0">{{ w('drop_area') }}</Btn>
                </fieldset>
                <div class="civ-actions"><Btn size="sm" variant="secondary" type="button" @click="addArea">{{ w('add_area') }}</Btn></div>

                <Field v-if="form.areas.length > 1" :label="w('f_target')">
                    <template #control="{ id }">
                        <select :id="id" v-model.number="target" class="select">
                            <option v-for="(a, i) in form.areas" :key="i" :value="i">{{ a.name || w('area_n', { n: i + 1 }) }}</option>
                        </select>
                    </template>
                </Field>
                <Field :label="w('f_search')" :hint="isOrg ? w('f_search_org') : w('f_search_hint')">
                    <template #control="{ id, describedBy }"><input :id="id" v-model="q" type="search" class="field-input" autocomplete="off" :aria-describedby="describedBy" @input="typed" @keydown.enter.prevent="search" /></template>
                </Field>
                <ul v-if="found.length" class="im-places" :aria-label="w('found')">
                    <li v-for="p in found" :key="p.id"><Btn size="sm" variant="secondary" type="button" :disabled="used(p.id)" @click="addPlace(p)">{{ label(p) }}</Btn></li>
                </ul>
                <p v-else-if="searched" class="civ-note" role="status">{{ w('found_none') }}</p>

                <p v-if="errors" class="field-error" role="alert">{{ errors }}</p>
                <div class="civ-actions"><Btn type="submit" variant="primary" :disabled="!ready || form.processing">{{ isOrg ? w('send_org') : w('send') }}</Btn></div>
            </form>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.im-chips, .im-places { display: flex; flex-wrap: wrap; gap: var(--space-2); margin: 0; padding: 0; list-style: none; }
.im-text { white-space: pre-line; overflow-wrap: anywhere; }
.im-area { border: 1px solid var(--border); border-radius: var(--radius-md); padding: var(--space-3); min-inline-size: 0; }
</style>
