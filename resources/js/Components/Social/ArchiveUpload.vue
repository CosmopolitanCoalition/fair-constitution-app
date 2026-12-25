<script setup>
/**
 * W-1114: an export file on its way in. It goes in pieces, so a lost connection costs one piece: the
 * person sends the same file again and it goes on. The box then reads it in the background. Private
 * messages and texts of other people come in only when the person says so.
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import PageSays from '@/Components/Social/PageSays.vue';
import { ask, percent, platformName, sendFile, sizeText, withQuery } from '@/lib/socialPages.js';
import { useSocialPage } from '@/composables/useSocialPage.js';

const props = defineProps({ owner: { type: String, required: true }, exports: { type: Array, default: () => [] } });
const emit = defineEmits(['changed']);
const { t, locale } = useI18n();
const { busy, error, notice, problems, run } = useSocialPage();
const rows = ref([]), file = ref(null), input = ref(null), form = ref({ platform: '', messages: false, others: false });
const sending = ref('');
let halt = false, gone = false, timer = null;

const reads = computed(() => rows.value.some((r) => ['waiting', 'reading'].includes(r.state)));
const CHIP = { done: 'ok', failed: 'warn', stopped: 'warn', open: 'info', waiting: 'info', reading: 'info' };
async function load() {
    const j = await ask(withQuery('/posts/archive/uploads', { owner: props.owner }));
    const before = reads.value;
    rows.value = j.data || [];
    if (before && !reads.value) { notice.value = ''; emit('changed'); } // the box has read it; the list says the result
}
// While the box reads a file, the list says how far it is.
function look() {
    clearTimeout(timer);
    if (gone) return;
    timer = setTimeout(async () => { if (reads.value && !sending.value) await load().catch(() => {}); look(); }, 5000);
}
onMounted(() => { run(load); look(); });
onBeforeUnmount(() => { halt = gone = true; clearTimeout(timer); });
watch(() => props.owner, () => run(load));

function put(row) { rows.value = [row, ...rows.value.filter((r) => r.id !== row.id)]; }
async function send() {
    const chosen = file.value;
    if (!chosen) return;
    halt = false;
    await run(async () => {
        const row = await ask('/posts/archive/uploads', 'POST', { owner: props.owner, name: chosen.name, bytes: chosen.size, platform: form.value.platform || null, messages: form.value.messages, others: form.value.others });
        put(row); sending.value = row.id;
        try { await sendFile(chosen, row, { onRow: put, stopped: () => halt }); } finally { sending.value = ''; }
    });
    if (!error.value && !halt) { notice.value = t('c_outsocial.up_arrived'); file.value = null; if (input.value) input.value.value = ''; }
}
const again = (r) => run(async () => { put(await ask(`/posts/archive/uploads/${r.id}/again`, 'POST')); });
const drop = (r) => run(async () => { await ask(`/posts/archive/uploads/${r.id}`, 'DELETE'); await load(); });
</script>

<template>
    <section class="frame-card" aria-labelledby="so-up">
        <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="folder" size="sm" /></span><h2 id="so-up">{{ t('c_outsocial.up_title') }}</h2></div>
        <p class="muted">{{ t('c_outsocial.up_intro') }}</p>
        <form class="me-form" @submit.prevent="send">
            <Field :label="t('c_outsocial.up_file')" :hint="t('c_outsocial.up_file_hint')">
                <template #control="{ id, describedBy }"><input :id="id" ref="input" type="file" class="field-input" accept=".zip,application/zip" required :disabled="!!sending" :aria-describedby="describedBy" @change="file = $event.target.files[0] || null"></template>
            </Field>
            <Field :label="t('c_outsocial.up_from')">
                <template #control="{ id }"><select :id="id" v-model="form.platform" class="select" :disabled="!!sending">
                    <option value="">{{ t('c_outsocial.up_from_self') }}</option>
                    <option v-for="p in exports" :key="p" :value="p">{{ platformName(t, p) }}</option>
                </select></template>
            </Field>
            <label class="checkbox so-check"><input v-model="form.others" type="checkbox" :disabled="!!sending"> <span>{{ t('c_outsocial.up_others') }}</span></label>
            <label class="checkbox so-check"><input v-model="form.messages" type="checkbox" :disabled="!!sending"> <span>{{ t('c_outsocial.up_messages') }}</span></label>
            <p class="muted">{{ t('c_outsocial.up_private') }}</p>
            <div class="frame-card-foot">
                <Btn type="submit" variant="primary" :disabled="busy || !file">{{ t('c_outsocial.up_send') }}</Btn>
                <Btn v-if="sending" variant="secondary" @click="halt = true">{{ t('c_outsocial.up_pause') }}</Btn>
            </div>
        </form>
        <PageSays :notice="notice" :error="error" :problems="problems" />
        <ul v-if="rows.length" class="frame-list" :aria-label="t('c_outsocial.up_list')">
            <li v-for="r in rows" :key="r.id" class="frame-row so-row">
                <div class="frame-row-main">
                    <span class="frame-row-t">{{ r.name }}</span>
                    <span class="frame-row-s">{{ [r.platform ? platformName(t, r.platform) : '', sizeText(r.total_bytes, locale)].filter(Boolean).join(' · ') }}</span>
                    <template v-if="r.state === 'open'">
                        <progress :value="percent(r)" max="100" :aria-label="t('c_outsocial.up_progress', { name: r.name })"></progress>
                        <span class="frame-row-s">{{ t('c_outsocial.up_sent', { n: percent(r) }) }}</span>
                        <span v-if="sending !== r.id" class="frame-row-s">{{ t('c_outsocial.up_go_on') }}</span>
                    </template>
                    <span v-if="['reading', 'done', 'stopped', 'failed'].includes(r.state)" class="frame-row-s">{{ t('c_outsocial.up_counts', { new: r.counts.new, same: r.counts.known }) }}</span>
                    <span v-if="r.reason" class="frame-row-s">{{ r.reason }}</span>
                    <details v-if="r.problems.length"><summary>{{ t('c_outsocial.up_problems', { n: r.problems.length }) }}</summary><ul><li v-for="(p, i) in r.problems" :key="i">{{ p }}</li></ul></details>
                </div>
                <span class="frame-row-end">
                    <span class="frame-chip" :class="`frame-chip--${CHIP[r.state] || 'muted'}`">{{ t(`c_outsocial.up_state_${r.state}`) }}</span>
                    <Btn v-if="['stopped', 'failed'].includes(r.state)" variant="secondary" size="sm" :disabled="busy" @click="again(r)">{{ t('c_outsocial.up_again') }}</Btn>
                    <Btn v-if="r.state !== 'done' && sending !== r.id" variant="ghost" size="sm" :disabled="busy" :aria-label="t('c_outsocial.up_drop_one', { name: r.name })" @click="drop(r)">{{ t('c_outsocial.remove') }}</Btn>
                </span>
            </li>
        </ul>
    </section>
</template>

<style scoped>
.so-row { flex-wrap: wrap; align-items: flex-start; }
.so-row .frame-row-main { flex: 1 1 16rem; gap: var(--space-1); }
.so-check { display: flex; gap: var(--space-3); align-items: center; min-block-size: 2.75rem; }
progress { inline-size: 100%; }
summary { min-block-size: 2.75rem; display: flex; align-items: center; cursor: pointer; }
</style>
