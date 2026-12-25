<script setup>
/**
 * Lane assistant-modes (W-0733). Assistant modes: Home, Network, Dictation, Developer, Comms, Media,
 * Studio and the modes a person or a household adds. A mode is a screen layout, words the speech
 * recognition hears first, and the tools the assistant tries first. A person changes a mode for
 * themself. An adult of a household changes it for the household. This display can switch mode here.
 * Lane R2: the page sits in the one frame (Household space). Each mode is a card with its state chips.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import Icon from '@/Components/Ui/Icon.vue';
import HhStatus from '@/Components/Household/HhStatus.vue';
import '../../../css/cga/household.css';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';
// Lane voice-join: the default mode of each room.
import RoomDefaultModes from '@/Components/Modes/RoomDefaultModes.vue';
import { listText } from '@/lib/listText.js';
import { apart } from '@/lib/bidi.js';

const props = defineProps({
    modes: Array, households: Array, toolkits: Array, display: Object,
    idle_minutes: Number, can_set_idle: Boolean, guest: Boolean,
});
const { t } = useI18n();
const state = ref({ ...props });
const busy = ref(false), error = ref(''), notice = ref('');
const editing = ref(null); // the form of the mode being edited
const idle = ref(props.idle_minutes ?? 0);

const lines = list => (list || []).join('\n');
const split = text => String(text || '').split('\n').map(s => s.trim()).filter(Boolean);
const slug = name => String(name || '').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').replace(/^([0-9])/, 'm_$1').slice(0, 40);

function edit(m) {
    error.value = ''; notice.value = '';
    editing.value = {
        isNew: !m, key: m?.key || '', name: m?.name || '', open: m?.layout?.open || '',
        tabs: (m?.layout?.tabs || []).map(x => `${x.label} | ${x.href}`).join('\n'),
        primed: lines(m?.primed), toolkits: [...(m?.toolkits || [])], dictation: !!m?.dictation,
        end_words: lines(m?.end_words), scope: m?.source === 'household' ? 'household' : 'person',
        household_id: m?.source === 'household' ? m.owner_id : (state.value.households?.[0]?.id || null),
    };
}
const formKey = computed(() => editing.value ? (editing.value.isNew ? slug(editing.value.name) : editing.value.key) : '');

async function call(url, method, body, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(url, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.amd_failed'));
        if (j.modes) state.value = { ...state.value, ...j };
        if (done) notice.value = done;
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}
function save() {
    const f = editing.value;
    if (!formKey.value || formKey.value.length < 2) { error.value = t('c_personal.amd_need_name'); return; }
    const tabs = split(f.tabs).map(row => { const [label, href] = row.split('|').map(s => (s || '').trim()); return { label, href: href || label }; });
    call(`/settings/assistant-modes/${formKey.value}`, 'PUT', {
        scope: f.scope, household_id: f.scope === 'household' ? f.household_id : null, name: f.name, open: f.open || null, tabs,
        primed: split(f.primed), toolkits: f.toolkits, dictation: f.dictation, end_words: split(f.end_words),
    }, t('c_personal.amd_saved')).then(j => { if (j) editing.value = null; });
}
const removeMine = m => call(`/settings/assistant-modes/${m.key}`, 'DELETE', { scope: m.source, household_id: m.source === 'household' ? m.owner_id : null }, t('c_personal.amd_removed'));
const useHere = m => call('/display/mode', 'PUT', { mode: m.key, by: 'touch' }, t('c_personal.amd_now', { name: m.name }))
    .then(j => { if (j) state.value.display = { ...state.value.display, current: m.key }; });
const defaultHere = m => call('/display/mode/default', 'PUT', { mode: m.key }, t('c_personal.amd_default_set', { name: m.name }));
const saveIdle = () => call('/settings/assistant-modes/idle', 'PUT', { minutes: Number(idle.value) || 0 }, t('c_personal.amd_idle_saved'));
const toggleKit = id => { const k = editing.value.toolkits; const i = k.indexOf(id); i >= 0 ? k.splice(i, 1) : k.push(id); };
const sourceLabel = m => t(`c_personal.amd_source_${m.source === 'household' ? 'household' : m.source === 'person' ? 'person' : 'default'}`);
</script>

<template>
    <div class="frame-page hh-page">
        <SpaceHead space="household" :title="t('c_personal.amd_title')" :intro="t('c_personal.amd_intro')">
            <Btn v-if="!state.guest" variant="primary" size="sm" :disabled="busy" @click="edit(null)"><Icon name="plus" size="sm" />{{ t('c_personal.amd_add') }}</Btn>
        </SpaceHead>
        <HhStatus :notice="notice" :error="error" :info="state.guest ? t('c_personal.amd_guest') : ''" />

        <FrameCard v-if="editing" :title="editing.isNew ? t('c_personal.amd_add') : t('c_personal.amd_edit_title', { name: editing.name })">
            <div class="hh-form">
                <Field :label="t('c_personal.amd_name')"><template #control="{ id }"><input :id="id" v-model="editing.name" type="text" maxlength="60" autocomplete="off" class="field-input"></template></Field>
                <Field :label="t('c_personal.amd_open')" :hint="t('c_personal.amd_open_hint')"><template #control="{ id, describedBy }"><input :id="id" v-model="editing.open" type="text" maxlength="300" autocomplete="off" class="field-input" :aria-describedby="describedBy"></template></Field>
                <Field :label="t('c_personal.amd_for')"><template #control="{ id }">
                    <select :id="id" v-model="editing.scope" class="select">
                        <option value="person">{{ t('c_personal.amd_for_me') }}</option>
                        <option v-if="state.households.length" value="household">{{ t('c_personal.amd_for_household') }}</option>
                    </select>
                </template></Field>
                <Field v-if="editing.scope === 'household'" :label="t('c_personal.amd_household')"><template #control="{ id }">
                    <select :id="id" v-model="editing.household_id" class="select">
                        <option v-for="h in state.households" :key="h.id" :value="h.id">{{ h.name }}</option>
                    </select>
                </template></Field>
                <Field class="hh-wide" :label="t('c_personal.amd_tabs')" :hint="t('c_personal.amd_tabs_hint')"><template #control="{ id, describedBy }"><textarea :id="id" v-model="editing.tabs" rows="4" class="field-input" :aria-describedby="describedBy"></textarea></template></Field>
                <Field class="hh-wide" :label="t('c_personal.amd_primed')" :hint="t('c_personal.amd_primed_hint')"><template #control="{ id, describedBy }"><textarea :id="id" v-model="editing.primed" rows="5" class="field-input" :aria-describedby="describedBy"></textarea></template></Field>
                <fieldset class="hh-fieldset hh-wide amd-kits">
                    <legend>{{ t('c_personal.amd_tools') }}</legend>
                    <CheckboxField v-for="k in state.toolkits" :key="k.id" :model-value="editing.toolkits.includes(k.id)" @update:model-value="toggleKit(k.id)">{{ k.name }}</CheckboxField>
                </fieldset>
                <CheckboxField v-model="editing.dictation" class="hh-wide">{{ t('c_personal.amd_dictation') }}</CheckboxField>
                <Field v-if="editing.dictation" class="hh-wide" :label="t('c_personal.amd_end_words')" :hint="t('c_personal.amd_end_hint')"><template #control="{ id, describedBy }"><textarea :id="id" v-model="editing.end_words" rows="3" class="field-input" :aria-describedby="describedBy"></textarea></template></Field>
            </div>
            <div class="hh-actions">
                <Btn variant="primary" :disabled="busy" @click="save">{{ t('c_personal.amd_save') }}</Btn>
                <Btn variant="ghost" :disabled="busy" @click="editing = null">{{ t('c_personal.amd_cancel') }}</Btn>
            </div>
        </FrameCard>

        <section class="hh-cards" aria-labelledby="amd-list">
            <h2 id="amd-list" class="hh-group-title">{{ t('c_personal.amd_list') }}</h2>
            <p class="hh-note">{{ t('c_personal.amd_list_help') }}</p>
            <ul class="frame-grid amd-modes">
                <li v-for="m in state.modes" :key="m.key" class="frame-card amd-mode">
                    <div class="frame-card-head"><h3>{{ m.name }}</h3></div>
                    <p class="hh-actions">
                        <span class="frame-chip frame-chip--muted"><Icon :name="m.source === 'household' ? 'users' : m.source === 'person' ? 'user' : 'box'" size="sm" />{{ sourceLabel(m) }}</span>
                        <span v-if="state.display && state.display.current === m.key" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.amd_on_here') }}</span>
                        <span v-if="state.display && state.display.default === m.key" class="frame-chip frame-chip--info"><Icon name="house" />{{ t('c_personal.amd_default_here') }}</span>
                    </p>
                    <p class="amd-say"><Icon name="mic" /> {{ t('c_personal.amd_say', { name: apart(m.name.toLowerCase()) }) }}</p>
                    <p v-if="m.primed.length" class="hh-note">{{ t('c_personal.amd_words') }} {{ listText(m.primed) }}</p>
                    <div v-if="!state.guest" class="hh-actions">
                        <Btn v-if="state.display" variant="primary" size="sm" :disabled="busy" @click="useHere(m)">{{ t('c_personal.amd_use_here') }}</Btn>
                        <Btn v-if="state.display && !m.dictation" variant="secondary" size="sm" :disabled="busy" @click="defaultHere(m)">{{ t('c_personal.amd_make_default') }}</Btn>
                        <Btn variant="secondary" size="sm" :disabled="busy" @click="edit(m)">{{ t('c_personal.amd_edit') }}</Btn>
                        <Btn v-if="m.source === 'person' || (m.source === 'household' && state.households.some(h => h.id === m.owner_id))" variant="ghost" size="sm" :disabled="busy" @click="removeMine(m)">{{ t('c_personal.amd_remove') }}</Btn>
                    </div>
                </li>
            </ul>
        </section>

        <div class="frame-grid">
            <FrameCard :title="t('c_personal.amd_idle')">
                <p>{{ t('c_personal.amd_idle_help', { minutes: state.idle_minutes }) }}</p>
                <div v-if="state.can_set_idle" class="hh-form">
                    <Field :label="t('c_personal.amd_idle_minutes')"><template #control="{ id }"><input :id="id" v-model="idle" type="number" min="0" max="720" class="field-input"></template></Field>
                    <Btn variant="secondary" :disabled="busy" @click="saveIdle">{{ t('c_personal.amd_save') }}</Btn>
                </div>
                <p class="hh-note">{{ t('c_personal.amd_keys') }}</p>
            </FrameCard>
            <!-- Lane voice-join: the default mode of each room. -->
            <RoomDefaultModes />
        </div>
    </div>
</template>

<style scoped>
.amd-modes { list-style: none; margin: 0; padding: 0; }
.amd-mode { display: flex; flex-direction: column; gap: var(--space-2); }
.amd-mode .frame-card-head { margin-block-end: 0; }
.amd-mode h3 { margin: 0; font-size: var(--text-lg); }
.amd-say { margin: 0; display: flex; gap: var(--space-2); align-items: center; }
.amd-kits { display: flex; flex-wrap: wrap; gap: var(--space-2) var(--space-4); }
</style>
