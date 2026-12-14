<script setup>
/**
 * The rooms of a household, a section of the household page (room-behaviour lane, W-0560, W-0562, W-0563).
 * Each room holds its screens, microphones, speakers and TV. The household sets each room's rules:
 * quiet hours, no listening, no camera, and how low the sound goes while the assistant listens.
 * Every member reads this section. The head and the adults change it. The data comes from
 * GET /household/rooms when the section opens.
 */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';

const { t } = useI18n();
const KINDS = ['screen', 'microphone', 'speaker', 'tv'];
const state = ref({ households: [], mine: { screens: [], microphones: [], speakers: [] }, kinds: KINDS });
const busy = ref(false), error = ref(''), notice = ref('');
const newRoom = ref({}); // household id -> { name, floor }
const place = ref({}); // room id -> { kind, ref }
const roomOf = id => (newRoom.value[id] ??= { name: '', floor: '' });
const placeOf = id => (place.value[id] ??= { kind: 'speaker', ref: '' });

// The things of one kind the person can place in a room.
function choices(kind) {
    const m = state.value.mine;
    if (kind === 'screen') return m.screens || [];
    if (kind === 'microphone') return m.microphones || [];
    return m.speakers || [];
}

async function call(path, method, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/household/rooms${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) { if (j.state) state.value = j.state; throw new Error(j.message || t('c_personal.failed')); }
        state.value = j;
        if (done) notice.value = done;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

const addRoom = h => {
    const f = roomOf(h.id);
    return call('', 'POST', { household_id: h.id, name: f.name, floor: f.floor === '' ? null : Number(f.floor) }, t('c_personal.rmb_room_added'))
        .then(() => { if (!error.value) newRoom.value[h.id] = { name: '', floor: '' }; });
};
const save = (room, data) => call(`/${room.id}`, 'PATCH', data, t('c_personal.rmb_saved'));
const saveQuiet = room => save(room, { quiet_from: room.quiet_from || null, quiet_to: room.quiet_to || null });
const removeRoom = room => { if (window.confirm(t('c_personal.rmb_remove_room_confirm', { name: room.name }))) call(`/${room.id}`, 'DELETE', null, t('c_personal.rmb_room_removed')); };
const addThing = room => {
    const p = placeOf(room.id);
    return call(`/${room.id}/devices`, 'POST', { kind: p.kind, ref: p.ref }, t('c_personal.rmb_placed')).then(() => { if (!error.value) place.value[room.id] = { kind: p.kind, ref: '' }; });
};
const removeThing = (room, d) => call(`/${room.id}/devices/${d.id}`, 'DELETE', null, t('c_personal.rmb_taken_out'));
onMounted(() => call('', 'GET'));
</script>

<template>
    <section class="app-setting-card" aria-labelledby="rmb-title">
        <h3 id="rmb-title">{{ t('c_personal.rmb_title') }}</h3>
        <p class="muted">{{ t('c_personal.rmb_intro') }}</p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section v-for="h in state.households" :key="h.id" :aria-labelledby="`rmb-${h.id}`">
            <h4 :id="`rmb-${h.id}`">{{ h.name }}</h4>
            <p v-if="!h.rooms.length" class="muted">{{ t('c_personal.rmb_no_rooms') }}</p>

            <article v-for="room in h.rooms" :key="room.id" class="app-setting-card" :aria-labelledby="`rmb-room-${room.id}`">
                <h5 :id="`rmb-room-${room.id}`">
                    {{ room.name }}
                    <span v-if="room.floor !== null" class="muted"> · {{ t('c_personal.rmb_floor_n', { n: room.floor }) }}</span>
                    <span v-if="room.quiet_now" class="settings-pill">{{ t('c_personal.rmb_quiet_now') }}</span>
                </h5>

                <ul class="settings-list">
                    <li v-for="d in room.devices" :key="d.id" class="cluster" style="justify-content: space-between">
                        <span><strong>{{ d.name }}</strong> <span class="muted">· {{ t(`c_personal.rmb_kind_${d.kind}`) }}</span></span>
                        <Btn v-if="d.may_remove" variant="secondary" :disabled="busy" @click="removeThing(room, d)">{{ t('c_personal.rmb_take_out') }}</Btn>
                    </li>
                    <li v-if="!room.devices.length" class="muted">{{ t('c_personal.rmb_empty_room') }}</li>
                </ul>

                <template v-if="h.may_edit">
                    <h6>{{ t('c_personal.rmb_place_title') }}</h6>
                    <div class="cluster">
                        <Field :label="t('c_personal.rmb_kind')"><template #control="{ id }">
                            <select :id="id" v-model="placeOf(room.id).kind" class="select" @change="placeOf(room.id).ref = ''">
                                <option v-for="k in state.kinds || KINDS" :key="k" :value="k">{{ t(`c_personal.rmb_kind_${k}`) }}</option>
                            </select>
                        </template></Field>
                        <Field :label="t('c_personal.rmb_which')"><template #control="{ id }">
                            <select :id="id" v-model="placeOf(room.id).ref" class="select">
                                <option value="">{{ t('c_personal.rmb_pick') }}</option>
                                <option v-for="c in choices(placeOf(room.id).kind)" :key="c.id" :value="c.id">{{ c.name }}</option>
                            </select>
                        </template></Field>
                        <Btn variant="primary" :disabled="busy || !placeOf(room.id).ref" @click="addThing(room)">{{ t('c_personal.rmb_place') }}</Btn>
                    </div>
                    <p v-if="!choices(placeOf(room.id).kind).length" class="muted">{{ t('c_personal.rmb_nothing_to_place') }}</p>

                    <h6>{{ t('c_personal.rmb_rules_title') }}</h6>
                    <CheckboxField :model-value="room.no_listening" :disabled="busy" @update:model-value="v => save(room, { no_listening: v })">{{ t('c_personal.rmb_no_listening') }}</CheckboxField>
                    <CheckboxField :model-value="room.no_camera" :disabled="busy" @update:model-value="v => save(room, { no_camera: v })">{{ t('c_personal.rmb_no_camera') }}</CheckboxField>
                    <div class="cluster">
                        <Field :label="t('c_personal.rmb_quiet_from')" :hint="t('c_personal.rmb_quiet_hint')"><template #control="{ id, describedBy }">
                            <input :id="id" v-model="room.quiet_from" type="time" class="field-input" :aria-describedby="describedBy">
                        </template></Field>
                        <Field :label="t('c_personal.rmb_quiet_to')"><template #control="{ id }">
                            <input :id="id" v-model="room.quiet_to" type="time" class="field-input">
                        </template></Field>
                        <Btn variant="secondary" :disabled="busy" @click="saveQuiet(room)">{{ t('c_personal.rmb_save_quiet') }}</Btn>
                    </div>
                    <div class="cluster">
                        <Field :label="t('c_personal.rmb_duck_level')" :hint="t('c_personal.rmb_duck_hint')"><template #control="{ id, describedBy }">
                            <input :id="id" v-model.number="room.duck_level" type="number" min="0" max="100" class="field-input" :aria-describedby="describedBy">
                        </template></Field>
                        <Field :label="t('c_personal.rmb_floor')" :hint="t('c_personal.rmb_floor_hint')"><template #control="{ id, describedBy }">
                            <input :id="id" v-model="room.floor" type="number" min="-5" max="200" class="field-input" :aria-describedby="describedBy">
                        </template></Field>
                        <Btn variant="secondary" :disabled="busy" @click="save(room, { duck_level: room.duck_level, floor: room.floor === '' ? null : room.floor })">{{ t('c_personal.rmb_save') }}</Btn>
                    </div>
                    <Btn variant="secondary" :disabled="busy" @click="removeRoom(room)">{{ t('c_personal.rmb_remove_room') }}</Btn>
                </template>
                <ul v-else class="settings-list muted">
                    <li v-if="room.no_listening">{{ t('c_personal.rmb_no_listening') }}</li>
                    <li v-if="room.no_camera">{{ t('c_personal.rmb_no_camera') }}</li>
                    <li v-if="room.quiet_from && room.quiet_to">{{ t('c_personal.rmb_quiet_between', { from: room.quiet_from, to: room.quiet_to }) }}</li>
                </ul>
            </article>

            <div v-if="h.may_edit" class="cluster">
                <Field :label="t('c_personal.rmb_new_room')"><template #control="{ id }">
                    <input :id="id" v-model="roomOf(h.id).name" type="text" maxlength="60" autocomplete="off" class="field-input">
                </template></Field>
                <Field :label="t('c_personal.rmb_floor')"><template #control="{ id }">
                    <input :id="id" v-model="roomOf(h.id).floor" type="number" min="-5" max="200" class="field-input">
                </template></Field>
                <Btn variant="primary" :disabled="busy || !roomOf(h.id).name.trim()" @click="addRoom(h)">{{ t('c_personal.rmb_add_room') }}</Btn>
            </div>
            <p v-else class="muted">{{ t('c_personal.rmb_read_only') }}</p>
        </section>
    </section>
</template>
