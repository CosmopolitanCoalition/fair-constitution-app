<script setup>
/**
 * The Memory page. It lists what the assistant remembers about the signed-in person.
 * The person adds, edits, pins and deletes each memory, answers what the assistant proposed,
 * and switches memory on or off. Nobody else reads this page's data.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import ConversationUpkeepSettings from '@/Components/Assistant/ConversationUpkeepSettings.vue'; // Lane convo-upkeep (W-0631)

const props = defineProps({ enabled: Boolean, memories: Array, kinds: Array, limit: Number, recall: Number, auto: Array });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const state = ref({ enabled: props.enabled, memories: props.memories || [], auto: props.auto || [] });
const busy = ref(false), error = ref(''), notice = ref('');
const fresh = ref({ text: '', kind: '' });
const editing = ref(null); // the memory being edited: { id, text, kind }
const proposed = computed(() => state.value.memories.filter(m => m.status === 'proposed'));
const kept = computed(() => state.value.memories.filter(m => m.status !== 'proposed'));

async function call(path, method, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/settings/memory${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = j;
        if (done) notice.value = done;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const add = () => call('', 'POST', { text: fresh.value.text, kind: fresh.value.kind || null }, t('c_personal.mem_added')).then(() => { if (!error.value) fresh.value = { text: '', kind: '' }; });
const setOn = on => call('/switch', 'POST', { on }, on ? t('c_personal.mem_now_on') : t('c_personal.mem_now_off'));
const confirm = m => call(`/${m.id}/confirm`, 'POST', null, t('c_personal.mem_kept'));
const remove = m => call(`/${m.id}`, 'DELETE', null, t('c_personal.mem_deleted'));
const pin = m => call(`/${m.id}`, 'PATCH', { pinned: !m.pinned });
const startEdit = m => { editing.value = { id: m.id, text: m.text, kind: m.kind }; };
const saveEdit = () => call(`/${editing.value.id}`, 'PATCH', { text: editing.value.text, kind: editing.value.kind }, t('c_personal.mem_saved')).then(() => { if (!error.value) editing.value = null; });
const clearAll = () => { if (window.confirm(t('c_personal.mem_clear_ask'))) call('/clear', 'POST', null, t('c_personal.mem_cleared')); };
// Lane context-memory (W-0558): the kinds the assistant keeps without asking.
const autoOn = k => (state.value.auto || []).includes(k);
const setAuto = (k, on) => call('/auto', 'POST', { kinds: props.kinds.filter(x => x === k ? on : autoOn(x)) }, t('c_personal.cxm_auto_saved'));
const day = iso => { const d = new Date(iso); return iso && !Number.isNaN(d.getTime()) ? localeFmt.date(d) : ''; };
</script>

<template>
    <SettingsShell current="memory" :title="t('c_personal.mem_title')">
        <template #intro>{{ t('c_personal.mem_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="mem-switch">
            <h3 id="mem-switch">{{ t('c_personal.mem_switch_title') }} <span class="settings-pill">{{ state.enabled ? t('c_personal.mem_on') : t('c_personal.mem_off') }}</span></h3>
            <p class="muted">{{ state.enabled ? t('c_personal.mem_switch_on_note', { n: recall }) : t('c_personal.mem_switch_off_note') }}</p>
            <Btn variant="secondary" :disabled="busy" @click="setOn(!state.enabled)">{{ state.enabled ? t('c_personal.mem_turn_off') : t('c_personal.mem_turn_on') }}</Btn>
        </section>

        <!-- Lane context-memory (W-0558): kinds kept without asking. -->
        <section class="app-setting-card" aria-labelledby="cxm-auto">
            <h3 id="cxm-auto">{{ t('c_personal.cxm_auto_title') }}</h3>
            <p class="muted">{{ t('c_personal.cxm_auto_note') }}</p>
            <ul class="settings-list">
                <li v-for="k in kinds" :key="k">
                    <label class="cluster">
                        <input type="checkbox" :checked="autoOn(k)" :disabled="busy || !state.enabled" @change="setAuto(k, $event.target.checked)">
                        <span>{{ t(`c_personal.mem_kind_${k}`) }}</span>
                    </label>
                </li>
            </ul>
            <p class="muted">{{ t('c_personal.cxm_never_kept') }}</p>
        </section>

        <section v-if="proposed.length" class="app-setting-card settings-tile--open" aria-labelledby="mem-proposed">
            <h3 id="mem-proposed">{{ t('c_personal.mem_proposed_title') }}</h3>
            <p class="muted">{{ t('c_personal.mem_proposed_note') }}</p>
            <ul class="settings-list">
                <li v-for="m in proposed" :key="m.id" class="cluster" style="justify-content: space-between">
                    <span><strong>{{ m.text }}</strong> <span class="muted">· {{ t(`c_personal.mem_kind_${m.kind}`) }} · {{ t('c_personal.mem_sure', { n: m.confidence }) }}</span>
                        <br v-if="m.said"><span v-if="m.said" class="muted">{{ t('c_personal.cxm_from_turn', { said: m.said, day: day(m.created_at) }) }}</span></span>
                    <span class="cluster">
                        <Btn variant="primary" :disabled="busy || !state.enabled" @click="confirm(m)">{{ t('c_personal.mem_keep') }}</Btn>
                        <Btn variant="ghost" :disabled="busy" @click="remove(m)">{{ t('c_personal.mem_discard') }}</Btn>
                    </span>
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="mem-kept">
            <h3 id="mem-kept">{{ t('c_personal.mem_kept_title') }} <span class="muted">· {{ t('c_personal.mem_count', { n: kept.length, max: limit }) }}</span></h3>
            <p class="muted">{{ t('c_personal.mem_say_note') }}</p>
            <p v-if="!kept.length" class="muted">{{ t('c_personal.mem_none') }}</p>
            <ul class="settings-list">
                <li v-for="m in kept" :key="m.id">
                    <form v-if="editing && editing.id === m.id" class="cluster" @submit.prevent="saveEdit">
                        <Field :label="t('c_personal.mem_text')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="editing.text" type="text" required :maxlength="500" autocomplete="off"></template>
                        </Field>
                        <Field :label="t('c_personal.mem_kind')">
                            <template #control="{ id }"><select :id="id" class="select" v-model="editing.kind"><option v-for="k in kinds" :key="k" :value="k">{{ t(`c_personal.mem_kind_${k}`) }}</option></select></template>
                        </Field>
                        <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.mem_save') }}</Btn>
                        <Btn variant="ghost" :disabled="busy" @click="editing = null">{{ t('c_personal.mem_cancel') }}</Btn>
                    </form>
                    <div v-else class="cluster" style="justify-content: space-between">
                        <span>
                            <strong v-if="m.readable">{{ m.text }}</strong><em v-else>{{ t('c_personal.mem_unreadable') }}</em>
                            <span v-if="m.pinned" class="settings-pill">{{ t('c_personal.mem_pinned') }}</span>
                            <br><span class="muted">{{ t(`c_personal.mem_kind_${m.kind}`) }} · {{ m.source === 'owner' ? t('c_personal.mem_source_owner') : t('c_personal.mem_source_assistant') }} · {{ m.last_used_at ? t('c_personal.mem_last_used', { day: day(m.last_used_at) }) : t('c_personal.mem_never_used') }}</span>
                            <br><span class="muted">{{ m.said ? t('c_personal.cxm_from_turn', { said: m.said, day: day(m.created_at) }) : t('c_personal.cxm_added_on', { day: day(m.created_at) }) }}</span>
                        </span>
                        <span class="cluster">
                            <Btn variant="ghost" :disabled="busy" :pressed="!!m.pinned" @click="pin(m)">{{ m.pinned ? t('c_personal.mem_unpin') : t('c_personal.mem_pin') }}</Btn>
                            <Btn v-if="m.readable" variant="ghost" :disabled="busy" @click="startEdit(m)">{{ t('c_personal.mem_edit') }}</Btn>
                            <Btn variant="ghost" :disabled="busy" @click="remove(m)">{{ t('c_personal.mem_delete') }}</Btn>
                        </span>
                    </div>
                </li>
            </ul>
            <Btn v-if="state.memories.length" variant="secondary" :disabled="busy" @click="clearAll">{{ t('c_personal.mem_clear') }}</Btn>
        </section>

        <section class="app-setting-card" aria-labelledby="mem-add">
            <h3 id="mem-add">{{ t('c_personal.mem_add_title') }}</h3>
            <p v-if="!state.enabled" class="muted">{{ t('c_personal.mem_add_off') }}</p>
            <form v-else class="cluster" @submit.prevent="add">
                <Field :label="t('c_personal.mem_text')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="fresh.text" type="text" required :maxlength="500" autocomplete="off" :placeholder="t('c_personal.mem_text_example')"></template>
                </Field>
                <Field :label="t('c_personal.mem_kind')">
                    <template #control="{ id }"><select :id="id" class="select" v-model="fresh.kind"><option value="">{{ t('c_personal.mem_kind_auto') }}</option><option v-for="k in kinds" :key="k" :value="k">{{ t(`c_personal.mem_kind_${k}`) }}</option></select></template>
                </Field>
                <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.mem_add') }}</Btn>
            </form>
        </section>

        <!-- Lane convo-upkeep (W-0631): when older turns fold into a summary, and the guide note read first. -->
        <ConversationUpkeepSettings />
    </SettingsShell>
</template>
