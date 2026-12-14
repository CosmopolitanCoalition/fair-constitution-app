<script setup>
/**
 * Lane node-block-receipts (W-0695): the person's filings carried to another node, on the Record
 * tab of their own page. Each one shows "Filed, carried to <node>" with its reference, then
 * accepted or refused when that node answers. While there is no answer it shows the time it waits
 * since; after the set time it shows "no answer yet" with a retry. A retry sends the same filing
 * under the same reference, so the other node never files it twice.
 */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const { t } = useI18n();
const localeFmt = useLocaleFormat();
const filings = ref([]), loaded = ref(false), busy = ref(false), error = ref('');
const when = iso => (iso ? localeFmt.dateTime(new Date(iso)) : '');
const tone = s => ({ accepted: 'success', refused: 'danger', no_answer: 'warning' }[s] || 'neutral');

async function load() {
    try {
        const r = await fetch('/civic/carried-filings', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok) filings.value = (await r.json()).filings || [];
    } catch { /* The list stays as it was. */ } finally { loaded.value = true; }
}
async function retry(f) {
    busy.value = true; error.value = '';
    try {
        const r = await csrfFetch(`/civic/carried-filings/${f.id}/retry`, { method: 'POST', headers: { Accept: 'application/json' } });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        filings.value = j.filings || [];
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
onMounted(load);
</script>

<template>
    <section v-if="loaded && filings.length" class="card nbr-filings" aria-labelledby="nbr-filings-title">
        <h3 id="nbr-filings-title">{{ t('c_personal.nbr_filings_title') }}</h3>
        <p class="muted">{{ t('c_personal.nbr_filings_intro') }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <ul class="nbr-list">
            <li v-for="f in filings" :key="f.id">
                <p>
                    <strong>{{ f.form_id }}</strong>
                    <span v-if="f.place"> · {{ f.place }}</span>
                </p>
                <p v-if="f.shown === 'not_carried'">{{ t('c_personal.nbr_not_carried', { node: f.node }) }}</p>
                <p v-else>{{ t('c_personal.nbr_carried_to', { node: f.node }) }}</p>
                <p class="muted">{{ t('c_personal.nbr_reference', { code: f.reference }) }}</p>
                <p class="cluster">
                    <StatusBadge :tone="tone(f.shown)">{{ t(`c_personal.nbr_shown_${f.shown}`) }}</StatusBadge>
                    <span v-if="f.shown === 'waiting' || f.shown === 'no_answer'" class="muted">{{ t('c_personal.nbr_waiting_since', { at: when(f.last_try_at || f.filed_at) }) }}</span>
                    <span v-if="f.answered_at" class="muted">{{ t('c_personal.nbr_answered_at', { at: when(f.answered_at) }) }}</span>
                </p>
                <p v-if="f.reason">{{ t('c_personal.nbr_refused_reason', { reason: f.reason }) }}</p>
                <p v-if="f.citation" class="muted">{{ t('c_personal.nbr_refused_rule', { rule: f.citation }) }}</p>
                <Btn v-if="f.can_retry" variant="secondary" :disabled="busy" @click="retry(f)">{{ t('c_personal.nbr_retry') }}</Btn>
            </li>
        </ul>
    </section>
</template>

<style scoped>
.nbr-list { list-style: none; margin: 0; padding: 0; display: grid; gap: 1rem; }
.nbr-list p { margin: 0.15rem 0; overflow-wrap: anywhere; }
</style>
