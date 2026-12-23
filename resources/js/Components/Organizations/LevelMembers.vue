<script setup>
/**
 * W-1104: an officer makes a level by name and moves one member to another level, or to no level.
 * The list shows up to 50 members; a name narrows it. A locked level takes no new member. When a
 * member leaves a level, the repeat payment of its dues ends at the provider and its Discord role
 * is taken.
 */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import DataTable from '@/Components/Ui/DataTable.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ organizationId: { type: String, required: true } });
const emit = defineEmits(['levels']);
const { t } = useI18n();
const base = `/organizations/${props.organizationId}`;
const levels = ref([]);
const members = ref([]);
const more = ref(false);
const loaded = ref(false);
const find = ref('');
const name = ref('');
const busy = ref(false);
const message = ref('');
const failed = ref(false);

async function call(url, method = 'GET', body = undefined) {
    busy.value = true; message.value = ''; failed.value = false;
    try {
        const r = await csrfFetch(url, { method, headers: { Accept: 'application/json', ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}) },
            body: body !== undefined ? JSON.stringify(body) : undefined });
        const j = await r.json().catch(() => ({}));
        if (r.ok) return j;
        message.value = j.message || t('c_orgspace.mem_failed');
    } catch { message.value = t('c_orgspace.mem_failed'); } finally { busy.value = false; }
    failed.value = true;
    return null;
}
async function load() {
    const j = await call(`${base}/level-members?q=${encodeURIComponent(find.value.trim())}`);
    if (!j) return;
    levels.value = j.levels; members.value = j.members; more.value = j.more; loaded.value = true;
}
onMounted(load);
async function make() {
    const made = name.value.trim();
    const j = await call(`${base}/levels`, 'POST', { name: made });
    if (!j) return;
    name.value = '';
    await load();
    emit('levels');
    message.value = t('c_zq_connect.lm_made', { name: made });
}
async function move(m, id) {
    const j = await call(`${base}/members/${m.user_id}/level`, 'PUT', { level_id: id || null });
    if (j) {
        const row = members.value.find((x) => x.user_id === m.user_id);
        if (row) row.level_id = id || null;
        const level = levels.value.find((l) => l.id === id)?.name;
        message.value = level ? t('c_zq_connect.lm_moved', { name: m.name, level }) : t('c_zq_connect.lm_moved_none', { name: m.name });
    } else { const said = message.value; await load(); message.value = said; failed.value = true; }
}
const columns = computed(() => [{ key: 'name', label: t('c_orgspace.mem_ref_member') }, { key: 'level', label: t('c_orgspace.mem_report_level') }]);
</script>

<template>
    <div class="level-members" data-section="level-members">
        <p v-if="message" :role="failed ? 'alert' : 'status'" :class="failed ? 'field-error' : 'muted'">{{ message }}</p>
        <form class="level-members-line" @submit.prevent="make">
            <Field :label="t('c_zq_connect.lm_new')" :hint="t('c_zq_connect.lm_new_hint')"><template #control="{ id, describedBy }"><input :id="id" v-model="name" class="field-input" maxlength="60" autocomplete="off" :aria-describedby="describedBy"></template></Field>
            <Btn type="submit" variant="primary" size="sm" :disabled="busy || !name.trim()">{{ t('c_zq_connect.lm_make') }}</Btn>
        </form>
        <template v-if="loaded">
            <form class="level-members-line" role="search" @submit.prevent="load">
                <Field :label="t('c_zq_connect.lm_find')"><template #control="{ id }"><input :id="id" v-model="find" class="field-input" maxlength="80" autocomplete="off"></template></Field>
                <Btn type="submit" variant="secondary" size="sm" :disabled="busy">{{ t('c_orgspace.mem_price_search') }}</Btn>
            </form>
            <p class="muted">{{ t('c_zq_connect.lm_hint') }}</p>
            <DataTable v-if="members.length" :columns="columns" :rows="members" row-key="user_id" :caption="t('c_zq_connect.lm_caption')">
                <template #cell-level="{ row }">
                    <select class="select" :value="row.level_id || ''" :disabled="busy" :aria-label="t('c_zq_connect.lm_level_of', { name: row.name })" @change="move(row, $event.target.value)">
                        <option value="">{{ t('c_orgspace.mem_no_level') }}</option>
                        <option v-for="l in levels" :key="l.id" :value="l.id" :disabled="l.locked && l.id !== row.level_id">{{ l.name }}</option>
                    </select>
                </template>
            </DataTable>
            <p v-else class="muted">{{ t('c_zq_connect.lm_nobody') }}</p>
            <p v-if="more" class="muted">{{ t('c_zq_connect.lm_more') }}</p>
        </template>
    </div>
</template>

<style scoped>
.level-members { display: grid; gap: var(--space-2, 0.5rem); }
.level-members-line { display: flex; flex-wrap: wrap; align-items: end; gap: var(--space-2, 0.5rem); }
.select { min-block-size: var(--frame-target, 2.75rem); }
</style>
