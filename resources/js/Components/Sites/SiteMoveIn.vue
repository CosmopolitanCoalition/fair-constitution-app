<script setup>
/**
 * W-1037: the new box takes the file of a moved site, in pieces, and unpacks it as a draft of this
 * owner. When the connection drops, the same file chosen again goes on from the byte the box has.
 * The report names what came over, what did not and the keys to set again.
 */
import { computed, onBeforeUnmount, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import { MOVE_OPEN, sendPieces, unfinished } from '@/lib/siteMoves.js';
import { kindLabelKey, BLOCK_KINDS } from '@/Components/Sites/blockKinds.js';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import SiteMoveLeft from '@/Components/Sites/SiteMoveLeft.vue';
import SiteMoveProgress from '@/Components/Sites/SiteMoveProgress.vue';

const props = defineProps({ owner: { type: Object, required: true }, last: { type: Object, default: null } });
const { t } = useI18n({ useScope: 'global' });
const file = ref(null), sending = ref(false), sent = ref(0), busy = ref(false), error = ref('');
const move = ref(props.last && props.last.state !== 'uploading' ? props.last : null);
const open = computed(() => move.value && MOVE_OPEN.includes(move.value.state) && !move.value.stopped);
const waits = computed(() => (move.value?.report?.products || []).filter((p) => !p.made));
let timer = null, stop = false;

async function ask(url, options = {}) {
    const r = await csrfFetch(url, { ...options, headers: options.body instanceof FormData ? {} : { 'Content-Type': 'application/json' } });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}
async function act(fn) {
    busy.value = true; error.value = '';
    try { await fn(); } catch (e) { error.value = e.message || t('c_zo_sites.mv_connection'); } finally { busy.value = false; sending.value = false; }
}
function poll() {
    clearTimeout(timer);
    if (!open.value) return;
    timer = setTimeout(async () => {
        try { move.value = await ask(`/settings/sites/moves/${move.value.id}`); } catch { /* the next read tries again */ }
        poll();
    }, 2000);
}
const bring = () => act(async () => {
    if (!file.value) throw new Error(t('c_zo_sites.mv_need_file'));
    stop = false;
    const before = unfinished((await ask('/settings/sites/moves')).moves, props.owner, file.value.size);
    const m = before ? await ask(`/settings/sites/moves/${before.id}`)
        : await ask('/settings/sites/moves', { method: 'POST', body: JSON.stringify({ owner_type: props.owner.type, owner_id: props.owner.id, bytes: file.value.size }) });
    sending.value = true;
    const all = await sendPieces({
        file: file.value, have: m.have, pieceBytes: m.piece_bytes, stopped: () => stop, onProgress: (n) => { sent.value = n; },
        sendPiece: async (offset, blob) => {
            const body = new FormData();
            body.append('offset', offset); body.append('piece', blob, 'piece');
            return (await ask(`/settings/sites/moves/${m.id}/piece`, { method: 'POST', body })).have;
        },
    });
    if (!all) return;
    move.value = await ask(`/settings/sites/moves/${m.id}/run`, { method: 'POST' });
    poll();
});
const again = () => act(async () => { move.value = await ask(`/settings/sites/moves/${move.value.id}/run`, { method: 'POST' }); poll(); });
const products = () => act(async () => { move.value = await ask(`/settings/sites/moves/${move.value.id}/products`, { method: 'POST' }); });
const forget = () => act(async () => { await ask(`/settings/sites/moves/${move.value.id}`, { method: 'DELETE' }); move.value = null; });
const kindWord = (k) => (k in BLOCK_KINDS ? t(kindLabelKey(k)) : k);
poll();
onBeforeUnmount(() => { stop = true; clearTimeout(timer); });
</script>

<template>
    <div class="mv-in">
        <h3>{{ t('c_zo_sites.mv_in_title') }}</h3>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <SiteMoveProgress v-if="open" :label="t('c_zo_sites.mv_unpacking')" :done="move.have" :total="move.bytes" />
        <template v-else-if="move && move.state === 'done'">
            <p role="status">{{ t('c_zo_sites.mv_in_done', { title: move.title }) }}</p>
            <ul>
                <li>{{ t('c_zo_sites.mv_n_pages', { n: move.report.counts.pages }) }}</li>
                <li>{{ t('c_zo_sites.mv_n_files', { n: move.report.counts.files }) }}</li>
                <li v-if="move.report.counts.redirects">{{ t('c_zo_sites.mv_n_redirects', { n: move.report.counts.redirects }) }}</li>
                <li v-if="move.report.counts.entries">{{ t('c_zo_sites.mv_n_entries', { n: move.report.counts.entries }) }}</li>
                <li v-if="move.report.counts.old_box">{{ t('c_zo_sites.mv_n_old_box', { n: move.report.counts.old_box }) }}</li>
            </ul>
            <div><Btn :as="Link" variant="primary" :href="`/settings/sites/${move.site_id}`">{{ t('c_zo_sites.mv_open_editor') }}</Btn></div>
            <template v-if="move.report.hosts.length">
                <h4>{{ t('c_zo_sites.mv_hosts_title') }}</h4>
                <p class="muted">{{ t('c_zo_sites.mv_hosts_note') }}</p>
                <ul><li v-for="h in move.report.hosts" :key="h">{{ h === move.report.main_host ? t('c_zo_sites.mv_host_main', { host: h }) : h }}</li></ul>
            </template>
            <template v-if="move.report.products.length">
                <h4>{{ t('c_zo_sites.mv_products_title') }}</h4>
                <ul><li v-for="(p, i) in move.report.products" :key="i">{{ p.made ? t('c_zo_sites.mv_product_made', { name: p.name }) : t('c_zo_sites.mv_product_waits', { name: p.name, why: p.why }) }}</li></ul>
                <div v-if="waits.length"><Btn variant="secondary" :disabled="busy" @click="products">{{ t('c_zo_sites.mv_products_again') }}</Btn></div>
            </template>
            <SiteMoveLeft :left="move.report.left" links />
            <template v-if="move.report.pages_left.length || move.report.files_left.length || move.report.hosts_left.length">
                <h4>{{ t('c_zo_sites.mv_left_out_title') }}</h4>
                <ul>
                    <li v-for="(l, i) in move.report.pages_left" :key="`p${i}`">{{ l.what ? t('c_zo_sites.mv_left_block', { page: l.page, kind: kindWord(l.what), why: l.why }) : t('c_zo_sites.mv_left_line', { name: l.page, why: l.why }) }}</li>
                    <li v-for="(l, i) in [...move.report.files_left, ...move.report.hosts_left]" :key="`f${i}`">{{ t('c_zo_sites.mv_left_line', { name: l.name, why: l.why }) }}</li>
                </ul>
            </template>
            <div><Btn variant="ghost" :disabled="busy" @click="forget">{{ t('c_zo_sites.mv_report_close') }}</Btn></div>
        </template>
        <template v-else-if="move && move.state !== 'removed'">
            <p role="alert" class="field-error">{{ move.message || t('c_zo_sites.mv_stopped') }}</p>
            <div class="mv-acts">
                <Btn variant="primary" :disabled="busy" @click="again">{{ t('c_zo_sites.mv_go_on') }}</Btn>
                <Btn variant="ghost" :disabled="busy" @click="forget">{{ t('c_zo_sites.mv_other_file') }}</Btn>
            </div>
        </template>
        <form v-else class="me-form" @submit.prevent="bring">
            <p class="muted">{{ t('c_zo_sites.mv_in_note') }}</p>
            <Field :id="`mv-file-${owner.type}-${owner.id}`" :label="t('c_zo_sites.mv_f_file')" :hint="t('c_zo_sites.mv_file_hint')">
                <template #control="{ id, describedBy }"><input :id="id" class="field-input" type="file" accept=".tar,application/x-tar" :disabled="busy" :aria-describedby="describedBy" @change="file = $event.target.files?.[0] || null"></template>
            </Field>
            <SiteMoveProgress v-if="sending" :label="t('c_zo_sites.mv_sending')" :done="sent" :total="file.size" />
            <div class="mv-acts">
                <Btn variant="primary" type="submit" :disabled="busy">{{ t('c_zo_sites.mv_bring') }}</Btn>
                <Btn v-if="sending" variant="ghost" @click="stop = true">{{ t('c_zo_sites.mv_pause') }}</Btn>
            </div>
        </form>
    </div>
</template>

<style scoped>
.muted { color: var(--gov-fg-muted); }
.mv-in { display: grid; gap: var(--space-3); }
.mv-in h3, .mv-in h4, .mv-in p, .mv-in ul { margin: 0; }
.mv-in li { overflow-wrap: anywhere; }
.mv-acts { display: flex; flex-wrap: wrap; gap: var(--space-2); }
</style>
