<script setup>
/**
 * Brings a task list in from a JSON file (W-1109). The check comes first and writes nothing. The
 * write follows only the check of the same file, and a second write of the same file changes nothing.
 */
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';
import { wapi } from '@/lib/workspaceApi';
import { sendList } from '@/lib/workList.js';

defineProps({ owners: { type: Array, default: () => [] } });
const { t } = useI18n();
const lists = ref([]), file = ref(null), input = ref(null);
const form = ref({ list: '', name: '', owner: '', conflicts: 'keep' });
const result = ref(null), busy = ref(''), error = ref('');

onMounted(async () => {
    try {
        lists.value = (await wapi('/projects')).data.filter(l => l.can_change);
        const wanted = new URL(usePage().url, 'http://box.invalid').searchParams.get('list');
        if (lists.value.some(l => l.id === wanted)) form.value.list = wanted;
    } catch (e) { error.value = e.message; }
});
// Another file or another choice needs its own check.
watch([file, () => form.value.list, () => form.value.conflicts], () => { if (!result.value?.written) result.value = null; });

async function send(write) {
    busy.value = write ? 'write' : 'check'; error.value = '';
    const [type, id] = form.value.owner.split(':');
    try {
        const target = write && result.value.project_id ? result.value.project_id : form.value.list;
        result.value = await sendList(file.value, { conflicts: form.value.conflicts, name: target ? '' : form.value.name, ...(type && !target ? { [`${type}_id`]: id } : {}), ...(write ? { write: true, seen: result.value.seen } : {}) }, target);
        await nextTick();
        document.getElementById('wl-result')?.focus();
    } catch (e) { error.value = e.message; } finally { busy.value = ''; }
}
function again() { result.value = null; file.value = null; if (input.value) input.value.value = ''; nextTick(() => input.value?.focus()); }
const COUNTS = ['new', 'changed', 'same', 'kept', 'conflict', 'removed'];
const work = computed(() => result.value && (result.value.counts.new + result.value.counts.changed > 0));
</script>

<template>
    <MePage page="workspace-task-import">
        <template #intro>{{ t('c_worklist.imp_intro') }}</template>
        <template #actions><Link href="/workspace/tasks/lists" class="btn btn--ghost btn--sm">{{ t('c_worklist.back_lists') }}</Link></template>

        <section v-if="!result || !result.written" class="frame-card" aria-labelledby="wl-file">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="folder" size="sm" /></span><h2 id="wl-file">{{ t('c_worklist.imp_file') }}</h2></div>
            <form class="me-form" @submit.prevent="send(false)">
                <Field :label="t('c_worklist.imp_file')" :hint="t('c_worklist.imp_file_hint')">
                    <template #control="{ id, describedBy }"><input :id="id" ref="input" class="field-input" type="file" accept=".json,application/json" required :aria-describedby="describedBy" @change="file = $event.target.files[0] || null"></template>
                </Field>
                <Field :label="t('c_worklist.imp_to')">
                    <template #control="{ id }"><select :id="id" v-model="form.list" class="select"><option value="">{{ t('c_worklist.imp_new') }}</option><option v-for="l in lists" :key="l.id" :value="l.id">{{ l.name }}</option></select></template>
                </Field>
                <div v-if="!form.list" class="me-form-pair">
                    <Field :label="t('c_worklist.imp_new_name')">
                        <template #control="{ id }"><input :id="id" v-model="form.name" class="field-input" required maxlength="120"></template>
                    </Field>
                    <Field v-if="owners.length" :label="t('c_worklist.owner')">
                        <template #control="{ id }"><select :id="id" v-model="form.owner" class="select"><option value="">{{ t('c_worklist.owner_me') }}</option><option v-for="o in owners" :key="o.id" :value="`${o.type}:${o.id}`">{{ o.name }}</option></select></template>
                    </Field>
                </div>
                <div v-else>
                    <p id="wl-both" class="field-label">{{ t('c_worklist.imp_conflicts') }}</p>
                    <RadioGroup v-model="form.conflicts" :label="t('c_worklist.imp_conflicts')" :options="[{ value: 'keep', label: t('c_worklist.imp_keep') }, { value: 'file', label: t('c_worklist.imp_take') }]" />
                </div>
                <div><Btn type="submit" :variant="result ? 'secondary' : 'primary'" :disabled="!!busy || !file">{{ t('c_worklist.imp_check') }}</Btn></div>
            </form>
        </section>
        <p v-if="busy" role="status" class="muted">{{ t(busy === 'write' ? 'c_worklist.imp_writing' : 'c_worklist.imp_checking') }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>

        <section v-if="result" class="frame-card" aria-labelledby="wl-result">
            <div class="frame-card-head"><h2 id="wl-result" tabindex="-1">{{ t(result.written ? 'c_worklist.imp_done' : 'c_worklist.imp_result') }}</h2></div>
            <p role="status">{{ t(result.written ? 'c_worklist.imp_written' : 'c_worklist.imp_nothing_yet') }} {{ t('c_worklist.imp_facts', { rows: result.rows, sections: result.sections, history: result.history, waits: result.waits }) }}</p>
            <dl class="wl-counts">
                <template v-for="k in COUNTS" :key="k"><div v-if="result.counts[k] || k === 'new'"><dt>{{ t(`c_worklist.imp_c_${k}`) }}</dt><dd>{{ result.counts[k] }}</dd></div></template>
                <div v-if="result.not_in_file"><dt>{{ t('c_worklist.imp_not_in_file') }}</dt><dd>{{ result.not_in_file }}</dd></div>
            </dl>
            <div v-if="result.problems.length" class="wl-problems">
                <h3>{{ t('c_worklist.imp_problems') }}</h3>
                <ul><li v-for="p in result.problems" :key="p">{{ p }}</li></ul>
                <p v-if="result.problem_count > result.problems.length">{{ t('c_worklist.imp_problems_more', { n: result.problem_count - result.problems.length }) }}</p>
            </div>
            <details v-if="result.named.length" class="wl-named">
                <summary>{{ t('c_worklist.imp_rows') }}</summary>
                <p v-if="result.named.length === 200" class="field-hint">{{ t('c_worklist.imp_rows_more', { n: 200 }) }}</p>
                <ul class="frame-list"><li v-for="r in result.named" :key="r.number" class="frame-row"><span class="frame-row-main"><span class="frame-row-t"><bdi>{{ r.number }}</bdi> {{ r.title }}</span></span><span class="frame-chip">{{ t(`c_worklist.imp_c_${r.what}`) }}</span></li></ul>
            </details>
            <div class="row-moves">
                <Btn v-if="!result.written" variant="primary" :disabled="!!busy || !file || (!work && !!form.list)" @click="send(true)">{{ t('c_worklist.imp_write') }}</Btn>
                <Link v-else :href="`/workspace/tasks/lists/${result.project_id}`" class="btn btn--primary">{{ t('c_worklist.imp_open') }}</Link>
                <Btn variant="ghost" :disabled="!!busy" @click="again">{{ t('c_worklist.imp_again') }}</Btn>
            </div>
        </section>
    </MePage>
</template>

<style scoped>
.wl-counts { display: grid; gap: var(--space-2); margin-block: var(--space-3); max-inline-size: 40rem; }
.wl-counts > div { display: flex; justify-content: space-between; gap: var(--space-3); border-block-end: 1px solid var(--gov-border); padding-block-end: var(--space-1); }
.wl-counts dd { margin: 0; font-weight: 600; font-variant-numeric: tabular-nums; }
.wl-problems li { overflow-wrap: anywhere; }
.wl-named > summary { cursor: pointer; font-weight: 600; min-block-size: 2.75rem; align-content: center; }
#wl-both { margin-block-end: var(--space-1); }
</style>
