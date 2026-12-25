<script setup>
/**
 * Documents to sign (row W-1115): every document that waits for the own signature, the ones this person sent, and
 * the signed ones with their files. The signature itself is made in DocuSeal on the phone.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FlowStart from '@/Components/Flows/FlowStart.vue';
import SignatureCard from '@/Components/Signing/SignatureCard.vue';

const props = defineProps({ requests: { type: Array, default: () => [] } });
const { t } = useI18n({ useScope: 'global' });
const rows = ref([...props.requests]);
const groups = computed(() => {
    const mine = rows.value.filter((r) => r.my.link || r.my.needs_confirm);
    const out = rows.value.filter((r) => !mine.includes(r) && (r.status === 'open' || r.status === 'preparing'));
    return [
        { k: 'mine', rows: mine, title: t('c_personal.sgn_group_mine') },
        { k: 'out', rows: out, title: t('c_personal.sgn_group_out') },
        { k: 'done', rows: rows.value.filter((r) => !mine.includes(r) && !out.includes(r)), title: t('c_personal.sgn_group_done') },
    ].filter((g) => g.k === 'mine' || g.rows.length);
});
// A card that moves to another group is a new card, and its sentence goes with the old one. So the page says it.
const said = ref('');
const groupOf = (id) => groups.value.find((g) => g.rows.some((r) => r.id === id))?.k;
function changed(request, words = '') {
    const before = groupOf(request.id);
    rows.value = rows.value.map((r) => (r.id === request.id ? request : r));
    said.value = groupOf(request.id) === before ? '' : words;
}
</script>

<template>
    <MePage page="workspace-signatures" :title="t('c_personal.sgn_title')">
        <template #intro>{{ t('c_personal.sgn_intro') }}</template>
        <FlowStart surface="workspace.signatures" flow="sign-document" :label="t('c_personal.sgn_start')" />
        <div aria-live="polite"><p v-if="said" class="settings-notice">{{ said }}</p></div>
        <section v-for="g in groups" :key="g.k" class="frame-card" :aria-labelledby="'sgn-' + g.k">
            <div class="frame-card-head"><h2 :id="'sgn-' + g.k">{{ g.title }}</h2></div>
            <EmptyState v-if="!g.rows.length" icon="check" :title="t('c_personal.sgn_none')" :body="t('c_personal.sgn_none_note')">
                <a class="btn btn--secondary" href="/economy/agreements">{{ t('c_personal.sgn_to_agreements') }}</a>
            </EmptyState>
            <ul v-else class="sgn-list">
                <li v-for="r in g.rows" :key="r.id"><SignatureCard :request="r" @changed="changed" /></li>
            </ul>
        </section>
    </MePage>
</template>

<style scoped>
.sgn-list { display: grid; gap: var(--space-4); margin: 0; padding: 0; list-style: none; }
.sgn-list > li + li { padding-block-start: var(--space-4); border-block-start: 1px solid var(--gov-border); }
</style>
