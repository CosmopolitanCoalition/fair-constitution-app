<script setup>
/**
 * W-1037: the old box packs the site into one file for another box. The file holds the pages,
 * pictures, forms, products, host names and old addresses. It holds no key. The site here stays
 * as it is.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import { MOVE_OPEN } from '@/lib/siteMoves.js';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import FlowStart from '@/Components/Flows/FlowStart.vue';
import Icon from '@/Components/Ui/Icon.vue';
import SiteMoveLeft from '@/Components/Sites/SiteMoveLeft.vue';
import SiteMoveProgress from '@/Components/Sites/SiteMoveProgress.vue';

const props = defineProps({ siteId: { type: String, required: true } });
const { t } = useI18n({ useScope: 'global' });
const move = ref(null), entries = ref(false), busy = ref(false), error = ref('');
const open = computed(() => move.value && MOVE_OPEN.includes(move.value.state) && !move.value.stopped);
let timer = null;

async function ask(url, options = {}) {
    const r = await csrfFetch(url, { ...options, headers: { 'Content-Type': 'application/json' } });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}
async function act(fn) {
    busy.value = true; error.value = '';
    try { await fn(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
function poll() {
    clearTimeout(timer);
    if (!open.value) return;
    timer = setTimeout(async () => {
        try { move.value = await ask(`/settings/sites/moves/${move.value.id}`); } catch { /* the next read tries again */ }
        poll();
    }, 2000);
}
const pack = () => act(async () => {
    move.value = await ask(`/settings/sites/${props.siteId}/move`, { method: 'POST', body: JSON.stringify({ entries: entries.value }) });
    poll();
});
const again = () => act(async () => { move.value = await ask(`/settings/sites/moves/${move.value.id}/run`, { method: 'POST' }); poll(); });
const forget = () => act(async () => { await ask(`/settings/sites/moves/${move.value.id}`, { method: 'DELETE' }); move.value = null; });
onMounted(async () => {
    try {
        const j = await ask(`/settings/sites/moves?site=${props.siteId}`);
        move.value = (j.moves || []).find((m) => m.direction === 'out' && m.state !== 'removed') || null;
        poll();
    } catch { /* the card still offers to pack the site */ }
});
onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <section class="frame-card" aria-labelledby="sit-move">
        <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="folder" size="sm" /></span><h2 id="sit-move">{{ t('c_zo_sites.mv_out_title') }}</h2></div>
        <p class="muted">{{ t('c_zo_sites.mv_out_note') }}</p>
        <FlowStart surface="sites.move" flow="move-site" variant="secondary" :label="t('c_flow_keys.ms_launch')" />
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>

        <SiteMoveProgress v-if="open" :label="t('c_zo_sites.mv_packing')" :done="move.done" :total="move.total" />
        <template v-else-if="move && move.state === 'done' && move.file">
            <p role="status">{{ t('c_zo_sites.mv_packed', { days: move.days }) }}</p>
            <div class="mv-acts">
                <Btn as="a" variant="primary" :href="`/settings/sites/moves/${move.id}/file`"><Icon name="arrow-down" size="sm" />{{ t('c_zo_sites.mv_download') }}</Btn>
                <Btn variant="ghost" :disabled="busy" @click="forget">{{ t('c_zo_sites.mv_remove_file') }}</Btn>
            </div>
            <p>{{ t('c_zo_sites.mv_out_next') }}</p>
            <SiteMoveLeft :left="move.report?.left" />
        </template>
        <template v-else>
            <template v-if="move">
                <p role="alert" class="field-error">{{ move.message || t('c_zo_sites.mv_stopped') }}</p>
                <div class="mv-acts">
                    <Btn variant="primary" :disabled="busy" @click="again">{{ t('c_zo_sites.mv_go_on') }}</Btn>
                    <Btn variant="ghost" :disabled="busy" @click="forget">{{ t('c_zo_sites.mv_remove_file') }}</Btn>
                </div>
            </template>
            <form v-else class="me-form" @submit.prevent="pack">
                <CheckboxField v-model="entries">{{ t('c_zo_sites.mv_f_entries') }}</CheckboxField>
                <div><Btn variant="primary" type="submit" :disabled="busy">{{ t('c_zo_sites.mv_pack') }}</Btn></div>
            </form>
        </template>
    </section>
</template>

<style scoped>
.muted { color: var(--gov-fg-muted); }
.mv-acts { display: flex; flex-wrap: wrap; gap: var(--space-2); }
</style>
