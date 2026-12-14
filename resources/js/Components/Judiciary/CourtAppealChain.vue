<script setup>
/**
 * Court chain lane (W-0707). Where appeals from this court go, and the courts
 * whose appeals come here (one page at a time). The server sends the rows;
 * paging reloads only this block.
 */
import { Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Card from '@/Components/Ui/Card.vue';

defineProps({
    /** { goes_to: row|null, comes_from: [row], page, has_more, has_previous } | null */
    chain: { type: Object, default: null },
});

const { t } = useI18n();

function goToPage(page) {
    router.reload({ only: ['appealChain'], data: { appeals_page: page }, preserveScroll: true });
}
</script>

<template>
    <Card v-if="chain" as="section" :title="t('c_personal.cch_chain_title', 'Appeals')">
        <h3>{{ t('c_personal.cch_goes_to', 'Appeals go to') }}</h3>
        <p v-if="chain.goes_to">
            <Link :href="chain.goes_to.href">{{ chain.goes_to.name }}</Link>
            <span v-if="chain.goes_to.jurisdiction"> · {{ chain.goes_to.jurisdiction }}</span>
            <span v-if="!chain.goes_to.seated"> · {{ t('c_personal.cch_not_seated', 'not seated yet') }}</span>
        </p>
        <p v-else>{{ t('c_personal.cch_no_court_above', 'No seated court is above this one. An appeal is heard again here by the full bench.') }}</p>

        <h3>{{ t('c_personal.cch_comes_from', 'Appeals come from') }}</h3>
        <ul v-if="chain.comes_from.length > 0">
            <li v-for="row in chain.comes_from" :key="row.id">
                <Link :href="row.href">{{ row.name }}</Link>
                <span v-if="row.jurisdiction"> · {{ row.jurisdiction }}</span>
            </li>
        </ul>
        <p v-else>{{ t('c_personal.cch_none_below', 'No court sends its appeals here.') }}</p>

        <div v-if="chain.has_previous || chain.has_more" class="cluster" style="gap: var(--space-2)">
            <button v-if="chain.has_previous" type="button" @click="goToPage(chain.page - 1)">{{ t('c_personal.cch_prev', 'Previous') }}</button>
            <span>{{ t('c_personal.cch_page', 'Page {n}', { named: { n: chain.page } }) }}</span>
            <button v-if="chain.has_more" type="button" @click="goToPage(chain.page + 1)">{{ t('c_personal.cch_next', 'Next') }}</button>
        </div>
    </Card>
</template>
