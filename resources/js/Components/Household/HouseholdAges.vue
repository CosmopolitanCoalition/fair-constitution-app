<script setup>
/**
 * powers-age lane (W-0716): birth dates in one household. A member with a birth date is marked a
 * minor until they reach the age of majority of the place they live in. The head sets any
 * member's birth date. A member who is not a minor sets their own. Only the head and the member see a birth date.
 */
import { ref, onMounted } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';

const props = defineProps({ householdId: { type: String, required: true } });
const emit = defineEmits(['state']);
const { t } = useI18n();
const data = ref({ ready: false, may_edit_all: false, members: [] });
const draft = ref({});
const loaded = ref(false), busy = ref(false), error = ref(''), notice = ref('');
const base = `/household/${props.householdId}/ages`;

function take(j) {
    data.value = j;
    draft.value = Object.fromEntries((j.members || []).map(m => [m.user_id, m.birth_date || '']));
}
async function load() {
    try {
        const r = await csrfFetch(base, { headers: { Accept: 'application/json' } });
        if (r.ok) take(await r.json());
    } finally { loaded.value = true; }
}
async function save(m) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`${base}/${m.user_id}`, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ birth_date: draft.value[m.user_id] || null }) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        take(j.ages);
        if (j.state) emit('state', j.state);
        notice.value = t('c_personal.pwa_hh_saved');
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
// A member marked a minor does not set their own birth date. The head sets it.
const mayEdit = m => data.value.may_edit_all || (m.me && !m.is_minor);
onMounted(load);
</script>

<template>
    <section v-if="loaded && data.ready" class="stack" style="gap: var(--space-2)" :aria-label="t('c_personal.pwa_hh_title')">
        <h3>{{ t('c_personal.pwa_hh_title') }}</h3>
        <p class="muted">{{ t('c_personal.pwa_hh_intro') }}</p>
        <ul class="stack" style="gap: var(--space-2); list-style: none; padding: 0">
            <li v-for="m in data.members" :key="m.user_id" class="cluster">
                <span>{{ m.name }}</span>
                <span class="muted">{{ m.is_minor ? t('c_personal.pwa_hh_minor', { years: m.age_of_majority }) : t('c_personal.pwa_hh_age', { years: m.age_of_majority }) }}</span>
                <template v-if="mayEdit(m)">
                    <label class="visually-hidden" :for="`pwa-bd-${m.user_id}`">{{ t('c_personal.pwa_hh_birth_date', { name: m.name }) }}</label>
                    <input :id="`pwa-bd-${m.user_id}`" v-model="draft[m.user_id]" type="date" class="field-input" style="inline-size: 11rem" />
                    <Btn variant="secondary" size="sm" :disabled="busy" @click="save(m)">{{ t('c_personal.pwa_hh_save') }}</Btn>
                </template>
            </li>
        </ul>
        <p v-if="notice" class="gloss" role="status">{{ notice }}</p>
        <p v-if="error" class="gloss" role="alert" style="color: var(--status-danger-fg)">{{ error }}</p>
    </section>
</template>
