<script setup>
/**
 * Civic/CivicEndorsementsGiven — lane civic-endorse (W-0700).
 *
 * What one person or one organization publicly endorses now: bills, laws, referendum questions,
 * petitions and chamber votes, newest first, 20 to a page. Anyone may read it.
 */
import { ref, onMounted } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';

const props = defineProps({
    // user | organization
    endorserType: { type: String, required: true },
    endorserId: { type: String, required: true },
});

const { t } = useI18n();
const loading = ref(false);
const error = ref('');
const page = ref({ rows: [], next: null, previous: null });

async function load(at = null) {
    loading.value = true;
    error.value = '';
    try {
        const { data } = await window.axios.get(`/civic-endorsements/given/${props.endorserType}/${props.endorserId}`, { params: at ? { cursor: at } : {} });
        page.value = data;
    } catch (e) {
        error.value = e?.response?.data?.message || t('c_personal.cen_load_failed');
    } finally {
        loading.value = false;
    }
}

const KIND_KEYS = {
    bill: 'c_personal.cen_subject_bill',
    law: 'c_personal.cen_subject_law',
    referendum: 'c_personal.cen_subject_referendum',
    petition: 'c_personal.cen_subject_petition',
    chamber_vote: 'c_personal.cen_subject_chamber_vote',
};

onMounted(() => load(null));
</script>

<template>
    <section class="civic-endorsements-given" :aria-label="t('c_personal.cen_given_title')">
        <h3>{{ t('c_personal.cen_given_title') }}</h3>
        <p v-if="loading" role="status">{{ t('c_personal.cen_loading') }}</p>
        <p v-if="error" role="alert">{{ error }}</p>
        <ul v-if="page.rows.length" class="civic-endorsements-given__list">
            <li v-for="row in page.rows" :key="row.id">
                <span class="citation">{{ t(KIND_KEYS[row.subject_type] || 'c_personal.cen_subject_bill') }}</span>
                <a v-if="row.href" :href="row.href">{{ row.title || t('c_personal.cen_unnamed') }}</a>
                <span v-else>{{ row.title || t('c_personal.cen_unnamed') }}</span>
            </li>
        </ul>
        <p v-else-if="!loading" class="gloss">{{ t('c_personal.cen_given_none') }}</p>
        <div v-if="page.previous || page.next" class="cluster" style="gap: var(--space-2)">
            <Btn v-if="page.previous" variant="ghost" size="sm" :disabled="loading" @click="load(page.previous)">{{ t('c_personal.cen_newer') }}</Btn>
            <Btn v-if="page.next" variant="ghost" size="sm" :disabled="loading" @click="load(page.next)">{{ t('c_personal.cen_older') }}</Btn>
        </div>
    </section>
</template>

<style scoped>
.civic-endorsements-given__list { padding-inline-start: 1.25rem; }
.civic-endorsements-given__list li { margin-block: var(--space-2); display: flex; gap: var(--space-2); flex-wrap: wrap; }
</style>
