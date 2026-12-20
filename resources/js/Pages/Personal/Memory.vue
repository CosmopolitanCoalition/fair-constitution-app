<script setup>
/**
 * The Memory page. It lists what the assistant remembers about the signed-in person.
 * The person adds, edits, pins and deletes each memory, answers what the assistant proposed,
 * and switches memory on or off. Nobody else reads this page's data.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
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
// W-0517: a note whose source store the person may not read now shows why, and no text.
const closedText = m => (m.closed === 'sealed' ? t('c_personal.mem_closed_sealed') : m.closed === 'lost' ? t('c_personal.mem_closed_lost') : t('c_personal.mem_unreadable'));
const startEdit = m => { editing.value = { id: m.id, text: m.text, kind: m.kind }; };
const saveEdit = () => call(`/${editing.value.id}`, 'PATCH', { text: editing.value.text, kind: editing.value.kind }, t('c_personal.mem_saved')).then(() => { if (!error.value) editing.value = null; });
const clearAll = () => { if (window.confirm(t('c_personal.mem_clear_ask'))) call('/clear', 'POST', null, t('c_personal.mem_cleared')); };
// Lane context-memory (W-0558): the kinds the assistant keeps without asking.
const autoOn = k => (state.value.auto || []).includes(k);
const setAuto = (k, on) => call('/auto', 'POST', { kinds: props.kinds.filter(x => x === k ? on : autoOn(x)) }, t('c_personal.cxm_auto_saved'));
const day = iso => { const d = new Date(iso); return iso && !Number.isNaN(d.getTime()) ? localeFmt.date(d) : ''; };
</script>

<template>
    <MePage settings :title="t('c_personal.mem_title')">
        <template #intro>{{ t('c_personal.mem_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="frame-card" aria-labelledby="mem-switch">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="power" size="sm" /></span><h2 id="mem-switch">{{ t('c_personal.mem_switch_title') }}</h2></div>
            <div class="frame-row">
                <span class="frame-row-main"><span class="frame-row-s">{{ state.enabled ? t('c_personal.mem_switch_on_note', { n: recall }) : t('c_personal.mem_switch_off_note') }}</span></span>
                <span class="frame-row-end">
                    <span class="frame-chip" :class="state.enabled ? 'frame-chip--ok' : 'frame-chip--muted'"><Icon :name="state.enabled ? 'check' : 'minus'" size="sm" />{{ state.enabled ? t('c_personal.mem_on') : t('c_personal.mem_off') }}</span>
                    <Btn :variant="state.enabled ? 'secondary' : 'primary'" size="sm" :disabled="busy" @click="setOn(!state.enabled)">{{ state.enabled ? t('c_personal.mem_turn_off') : t('c_personal.mem_turn_on') }}</Btn>
                </span>
            </div>
        </section>

        <!-- Lane context-memory (W-0558): kinds kept without asking. -->
        <section class="frame-card" aria-labelledby="cxm-auto">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="sparkles" size="sm" /></span><h2 id="cxm-auto">{{ t('c_personal.cxm_auto_title') }}</h2></div>
            <p class="frame-row-s">{{ t('c_personal.cxm_auto_note') }}</p>
            <ul class="frame-list">
                <li v-for="k in kinds" :key="k" class="frame-row">
                    <div class="me-row-check">
                        <CheckboxField :model-value="autoOn(k)" :disabled="busy || !state.enabled" @update:model-value="setAuto(k, $event)"><span class="frame-row-main"><span class="frame-row-t">{{ t(`c_personal.mem_kind_${k}`) }}</span></span></CheckboxField>
                    </div>
                </li>
            </ul>
            <p class="frame-row-s">{{ t('c_personal.cxm_never_kept') }}</p>
        </section>

        <section v-if="proposed.length" class="frame-card" aria-labelledby="mem-proposed">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="message-square" size="sm" /></span><h2 id="mem-proposed">{{ t('c_personal.mem_proposed_title') }}</h2></div>
            <p class="frame-row-s">{{ t('c_personal.mem_proposed_note') }}</p>
            <ul class="frame-list">
                <li v-for="m in proposed" :key="m.id" class="frame-row">
                    <span class="frame-row-main">
                        <span v-if="m.readable" class="frame-row-t">{{ m.text }}</span><span v-else class="frame-row-t"><em>{{ closedText(m) }}</em></span>
                        <span class="frame-row-s">{{ t(`c_personal.mem_kind_${m.kind}`) }} · {{ t('c_personal.mem_sure', { n: m.confidence }) }}</span>
                        <span v-if="m.said" class="frame-row-s">{{ t('c_personal.cxm_from_turn', { said: m.said, day: day(m.created_at) }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <Btn variant="primary" size="sm" :disabled="busy || !state.enabled" @click="confirm(m)">{{ t('c_personal.mem_keep') }}</Btn>
                        <Btn variant="ghost" size="sm" :disabled="busy" @click="remove(m)">{{ t('c_personal.mem_discard') }}</Btn>
                    </span>
                </li>
            </ul>
        </section>

        <section class="frame-card" aria-labelledby="mem-kept">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="book-open" size="sm" /></span><h2 id="mem-kept">{{ t('c_personal.mem_kept_title') }}</h2>
                <span class="frame-chip frame-chip--muted mem-count">{{ t('c_personal.mem_count', { n: kept.length, max: limit }) }}</span></div>
            <p class="frame-row-s">{{ t('c_personal.mem_say_note') }}</p>
            <EmptyState v-if="!kept.length" icon="book-open" :title="t('c_personal.mem_none')" :body="state.enabled ? t('c_me.mem_none_body') : t('c_personal.mem_add_off')">
                <a v-if="state.enabled" href="#mem-add" class="btn btn--ghost btn--sm">{{ t('c_personal.mem_add_title') }}</a>
                <Btn v-else variant="ghost" size="sm" :disabled="busy" @click="setOn(true)">{{ t('c_personal.mem_turn_on') }}</Btn>
            </EmptyState>
            <ul v-else class="frame-list">
                <li v-for="m in kept" :key="m.id" class="frame-row mem-row">
                    <form v-if="editing && editing.id === m.id" class="me-form mem-edit" @submit.prevent="saveEdit">
                        <Field :label="t('c_personal.mem_text')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="editing.text" type="text" required :maxlength="500" autocomplete="off"></template>
                        </Field>
                        <Field :label="t('c_personal.mem_kind')">
                            <template #control="{ id }"><select :id="id" class="select" v-model="editing.kind"><option v-for="k in kinds" :key="k" :value="k">{{ t(`c_personal.mem_kind_${k}`) }}</option></select></template>
                        </Field>
                        <div class="frame-card-foot">
                            <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.mem_save') }}</Btn>
                            <Btn variant="ghost" :disabled="busy" @click="editing = null">{{ t('c_personal.mem_cancel') }}</Btn>
                        </div>
                    </form>
                    <template v-else>
                        <span class="frame-row-main">
                            <span v-if="m.readable" class="frame-row-t">{{ m.text }}</span><span v-else class="frame-row-t"><em>{{ closedText(m) }}</em></span>
                            <span class="frame-row-s">{{ t(`c_personal.mem_kind_${m.kind}`) }} · {{ m.source === 'owner' ? t('c_personal.mem_source_owner') : t('c_personal.mem_source_assistant') }} · {{ m.last_used_at ? t('c_personal.mem_last_used', { day: day(m.last_used_at) }) : t('c_personal.mem_never_used') }}</span>
                            <span class="frame-row-s">{{ m.said ? t('c_personal.cxm_from_turn', { said: m.said, day: day(m.created_at) }) : t('c_personal.cxm_added_on', { day: day(m.created_at) }) }}</span>
                        </span>
                        <span class="frame-row-end">
                            <span v-if="m.pinned" class="frame-chip frame-chip--info"><Icon name="map-pin" size="sm" />{{ t('c_personal.mem_pinned') }}</span>
                            <Btn variant="ghost" size="sm" :disabled="busy" :pressed="!!m.pinned" @click="pin(m)">{{ m.pinned ? t('c_personal.mem_unpin') : t('c_personal.mem_pin') }}</Btn>
                            <Btn v-if="m.readable" variant="ghost" size="sm" :disabled="busy" @click="startEdit(m)">{{ t('c_personal.mem_edit') }}</Btn>
                            <Btn variant="ghost" size="sm" :disabled="busy" @click="remove(m)">{{ t('c_personal.mem_delete') }}</Btn>
                        </span>
                    </template>
                </li>
            </ul>
            <div v-if="state.memories.length" class="frame-card-foot"><Btn variant="secondary" :disabled="busy" @click="clearAll">{{ t('c_personal.mem_clear') }}</Btn></div>
        </section>

        <section class="frame-card" aria-labelledby="mem-add">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="mem-add">{{ t('c_personal.mem_add_title') }}</h2></div>
            <EmptyState v-if="!state.enabled" icon="power" :title="t('c_me.mem_off_title')" :body="t('c_personal.mem_add_off')">
                <Btn variant="ghost" size="sm" :disabled="busy" @click="setOn(true)">{{ t('c_personal.mem_turn_on') }}</Btn>
            </EmptyState>
            <form v-else class="me-form" @submit.prevent="add">
                <Field :label="t('c_personal.mem_text')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="fresh.text" type="text" required :maxlength="500" autocomplete="off" :placeholder="t('c_personal.mem_text_example')"></template>
                </Field>
                <Field :label="t('c_personal.mem_kind')">
                    <template #control="{ id }"><select :id="id" class="select" v-model="fresh.kind"><option value="">{{ t('c_personal.mem_kind_auto') }}</option><option v-for="k in kinds" :key="k" :value="k">{{ t(`c_personal.mem_kind_${k}`) }}</option></select></template>
                </Field>
                <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.mem_add') }}</Btn></div>
            </form>
        </section>

        <!-- Lane convo-upkeep (W-0631): when older turns fold into a summary, and the guide note read first. -->
        <ConversationUpkeepSettings />
    </MePage>
</template>

<style scoped>
.mem-row { flex-wrap: wrap; }
.mem-edit { flex-basis: 100%; }
.mem-count { margin-inline-start: auto; }
</style>
