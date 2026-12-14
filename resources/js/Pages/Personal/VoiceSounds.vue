<script setup>
/**
 * Personal/VoiceSounds — lane voice-sounds (W-0731, W-0743).
 *
 * Short sounds confirm a spoken request in place of a sentence. A person turns sentences back on, or
 * turns the sounds off, for themselves. The head or an adult of a household does the same for a room.
 * The page plays each sound, and says which wake words work on each room box.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import { csrfFetch } from '@/lib/csrf';
import { playSound } from '@/lib/voiceSounds.js';

const props = defineProps({ mine: Object, rooms: Array, boxes: Array, sounds: Array });
const { t } = useI18n();
const state = ref({ mine: { ...props.mine }, rooms: (props.rooms || []).map(r => ({ ...r })), boxes: props.boxes || [], sounds: props.sounds || [] });
const busy = ref(false), error = ref(''), notice = ref('');

async function call(method, path, body) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = { ...j, mine: { ...j.mine }, rooms: (j.rooms || []).map(x => ({ ...x })) };
        if (method !== 'GET') notice.value = t('c_personal.vsn_saved');
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const saveMine = () => call('PUT', '/settings/voice-sounds', { sounds: !!state.value.mine.sounds, speak_confirmations: !!state.value.mine.speak_confirmations });
const saveRoom = (r) => call('PUT', `/settings/voice-sounds/rooms/${r.id}`, { sounds: !!r.sounds, speak_confirmations: !!r.speak_confirmations });
const refresh = () => call('GET', '/settings/voice-sounds/data');
const when = (s) => { try { return new Date(s * 1000).toLocaleString(); } catch { return ''; } };
</script>

<template>
    <SettingsShell current="voice-sounds" :title="t('c_personal.vsn_title')">
        <template #intro>{{ t('c_personal.vsn_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="vsn-mine">
            <h3 id="vsn-mine">{{ t('c_personal.vsn_mine') }}</h3>
            <CheckboxField v-model="state.mine.sounds">{{ t('c_personal.vsn_sounds_on') }}</CheckboxField>
            <CheckboxField v-model="state.mine.speak_confirmations">{{ t('c_personal.vsn_speak_on') }}</CheckboxField>
            <p class="muted">{{ t('c_personal.vsn_speak_note') }}</p>
            <div class="cluster">
                <Btn variant="primary" :disabled="busy" @click="saveMine">{{ t('c_personal.vsn_save') }}</Btn>
            </div>
        </section>

        <section class="app-setting-card" aria-labelledby="vsn-rooms">
            <h3 id="vsn-rooms">{{ t('c_personal.vsn_rooms') }}</h3>
            <p class="muted">{{ t('c_personal.vsn_rooms_note') }}</p>
            <p v-if="!state.rooms.length">{{ t('c_personal.vsn_rooms_none') }}</p>
            <ul v-else class="settings-list">
                <li v-for="r in state.rooms" :key="r.id">
                    <strong>{{ r.name }}</strong> <span v-if="r.household" class="muted">{{ r.household }}</span>
                    <CheckboxField v-model="r.sounds" :disabled="!r.may_edit || busy">{{ t('c_personal.vsn_sounds_on') }}</CheckboxField>
                    <CheckboxField v-model="r.speak_confirmations" :disabled="!r.may_edit || busy">{{ t('c_personal.vsn_speak_on') }}</CheckboxField>
                    <Btn v-if="r.may_edit" size="sm" :disabled="busy" @click="saveRoom(r)">{{ t('c_personal.vsn_save_room') }}</Btn>
                    <p v-else class="muted">{{ t('c_personal.vsn_room_read_only') }}</p>
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="vsn-hear">
            <h3 id="vsn-hear">{{ t('c_personal.vsn_hear') }}</h3>
            <ul class="settings-list">
                <li v-for="s in state.sounds" :key="s">
                    <Btn size="sm" variant="ghost" :aria-label="t('c_personal.vsn_play', { name: t('c_personal.vsn_sound_' + s) })" @click="playSound(s)">{{ t('c_personal.vsn_play_short') }}</Btn>
                    {{ t('c_personal.vsn_sound_' + s) }}
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="vsn-wake">
            <h3 id="vsn-wake">{{ t('c_personal.vsn_wake') }}</h3>
            <p class="muted">{{ t('c_personal.vsn_wake_note') }}</p>
            <p v-if="!state.boxes.length">{{ t('c_personal.vsn_wake_none') }}</p>
            <ul v-else class="settings-list">
                <li v-for="(b, i) in state.boxes" :key="i">
                    <strong>{{ b.box || t('c_personal.vsn_box_unnamed') }}</strong>
                    <span class="muted"> {{ t('c_personal.vsn_reported', { when: when(b.at) }) }}</span>
                    <p v-if="b.active.length">{{ t('c_personal.vsn_wake_active', { words: b.active.join(', ') }) }}</p>
                    <p v-else role="alert">{{ t('c_personal.vsn_wake_no_word') }}</p>
                    <p v-for="m in b.missing" :key="m.name" class="muted">{{ m.text }}</p>
                </li>
            </ul>
            <div class="cluster">
                <Btn variant="ghost" :disabled="busy" @click="refresh">{{ t('c_personal.vsn_refresh') }}</Btn>
            </div>
        </section>
    </SettingsShell>
</template>
