<script setup>
/**
 * The rooms of a household, a section of the household page (room-behaviour lane, W-0560, W-0562, W-0563).
 * Each room holds its screens, microphones, speakers and TV. The household sets each room's rules:
 * quiet hours, no listening, no camera, and how low the sound goes while the assistant listens.
 * Every member reads this section. The head and the adults change it. The data comes from
 * GET /household/rooms when the section opens.
 *
 * Lane R2: each room is a card of the frame. Its things are rows with a mark for their kind and the
 * action at the row end. The rules of a room open on demand. No room name is ever offered: a person
 * types the name of each room.
 */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import HomeIcon from '@/Components/Household/HomeIcon.vue';
import HhStatus from '@/Components/Household/HhStatus.vue';

const { t } = useI18n();
const KINDS = ['screen', 'microphone', 'speaker', 'tv'];
const KIND_ICON = { screen: 'monitor', microphone: 'mic', speaker: 'speaker', tv: 'tv' };
const state = ref({ households: [], mine: { screens: [], microphones: [], speakers: [] }, kinds: KINDS });
const loaded = ref(false);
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
    } catch (e) { error.value = e.message; } finally { busy.value = false; loaded.value = true; }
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
const roomLine = room => [room.floor !== null && room.floor !== '' ? t('c_personal.rmb_floor_n', { n: room.floor }) : '', t('c_hhpages.rm_things', { n: room.devices.length })].filter(Boolean).join(' · ');
onMounted(() => call('', 'GET'));
</script>

<template>
    <div class="hh-cards">
        <p class="hh-note">{{ t('c_personal.rmb_intro') }}</p>
        <HhStatus :notice="notice" :error="error" />
        <p v-if="!loaded" class="hh-note" role="status">{{ t('c_hhpages.loading') }}</p>

        <section v-for="h in state.households" :key="h.id" class="hh-cards" :aria-labelledby="`rmb-${h.id}`">
            <h2 :id="`rmb-${h.id}`" class="hh-group-title">{{ t('c_hhpages.rm_rooms_of', { name: h.name }) }}</h2>
            <EmptyState v-if="!h.rooms.length" icon="home" :title="t('c_personal.rmb_no_rooms')" :body="h.may_edit ? t('c_hhpages.rm_none_body') : t('c_personal.rmb_read_only')" />

            <div v-else class="frame-grid">
                <FrameCard v-for="room in h.rooms" :key="room.id" :title="room.name">
                    <p class="hh-actions">
                        <span class="hh-note">{{ roomLine(room) }}</span>
                        <span v-if="room.quiet_now" class="frame-chip frame-chip--info"><HomeIcon name="mute" />{{ t('c_personal.rmb_quiet_now') }}</span>
                        <span v-if="room.no_listening" class="frame-chip frame-chip--muted"><HomeIcon name="mic-off" />{{ t('c_hhpages.rm_no_listening_short') }}</span>
                        <span v-if="room.no_camera" class="frame-chip frame-chip--muted"><Icon name="x" size="sm" />{{ t('c_hhpages.rm_no_camera_short') }}</span>
                    </p>

                    <ul v-if="room.devices.length" class="frame-list">
                        <li v-for="d in room.devices" :key="d.id" class="frame-row">
                            <span class="hh-lead" aria-hidden="true"><HomeIcon :name="KIND_ICON[d.kind] || 'box'" /></span>
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ d.name }}</span>
                                <span class="frame-row-s">{{ t(`c_personal.rmb_kind_${d.kind}`) }}</span>
                            </span>
                            <span v-if="d.may_remove" class="frame-row-end">
                                <Btn variant="ghost" :disabled="busy" :aria-label="t('c_hhpages.rm_take_out_of', { name: d.name })" @click="removeThing(room, d)">{{ t('c_personal.rmb_take_out') }}</Btn>
                            </span>
                        </li>
                    </ul>
                    <p v-else class="hh-note">{{ t('c_personal.rmb_empty_room') }}</p>

                    <template v-if="h.may_edit">
                        <details class="hh-more" :open="!room.devices.length">
                            <summary><Icon name="plus" size="sm" />{{ t('c_personal.rmb_place_title') }}</summary>
                            <div class="hh-form">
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
                            <p v-if="!choices(placeOf(room.id).kind).length" class="hh-note">{{ t('c_personal.rmb_nothing_to_place') }}</p>
                        </details>

                        <details class="hh-more">
                            <summary><Icon name="sliders" size="sm" />{{ t('c_personal.rmb_rules_title') }}</summary>
                            <div class="hh-stack">
                                <CheckboxField :model-value="room.no_listening" :disabled="busy" @update:model-value="v => save(room, { no_listening: v })">{{ t('c_personal.rmb_no_listening') }}</CheckboxField>
                                <CheckboxField :model-value="room.no_camera" :disabled="busy" @update:model-value="v => save(room, { no_camera: v })">{{ t('c_personal.rmb_no_camera') }}</CheckboxField>
                                <div class="hh-form">
                                    <Field :label="t('c_personal.rmb_quiet_from')" :hint="t('c_personal.rmb_quiet_hint')"><template #control="{ id, describedBy }">
                                        <input :id="id" v-model="room.quiet_from" type="time" class="field-input" :aria-describedby="describedBy">
                                    </template></Field>
                                    <Field :label="t('c_personal.rmb_quiet_to')"><template #control="{ id }">
                                        <input :id="id" v-model="room.quiet_to" type="time" class="field-input">
                                    </template></Field>
                                    <Btn variant="secondary" :disabled="busy" @click="saveQuiet(room)">{{ t('c_personal.rmb_save_quiet') }}</Btn>
                                </div>
                                <div class="hh-form">
                                    <Field :label="t('c_personal.rmb_duck_level')" :hint="t('c_personal.rmb_duck_hint')"><template #control="{ id, describedBy }">
                                        <input :id="id" v-model.number="room.duck_level" type="number" min="0" max="100" class="field-input" :aria-describedby="describedBy">
                                    </template></Field>
                                    <Field :label="t('c_personal.rmb_floor')" :hint="t('c_personal.rmb_floor_hint')"><template #control="{ id, describedBy }">
                                        <input :id="id" v-model="room.floor" type="number" min="-5" max="200" class="field-input" :aria-describedby="describedBy">
                                    </template></Field>
                                    <Btn variant="secondary" :disabled="busy" @click="save(room, { duck_level: room.duck_level, floor: room.floor === '' ? null : room.floor })">{{ t('c_personal.rmb_save') }}</Btn>
                                </div>
                                <div class="hh-actions">
                                    <Btn variant="danger" :disabled="busy" @click="removeRoom(room)">{{ t('c_personal.rmb_remove_room') }}</Btn>
                                </div>
                            </div>
                        </details>
                    </template>
                    <p v-else-if="room.quiet_from && room.quiet_to" class="hh-note">{{ t('c_personal.rmb_quiet_between', { from: room.quiet_from, to: room.quiet_to }) }}</p>
                </FrameCard>
            </div>

            <FrameCard v-if="h.may_edit" :title="t('c_hhpages.rm_add_title')">
                <p class="hh-note">{{ t('c_hhpages.rm_add_note') }}</p>
                <form class="hh-form" @submit.prevent="addRoom(h)">
                    <Field :label="t('c_personal.rmb_new_room')"><template #control="{ id }">
                        <input :id="id" v-model="roomOf(h.id).name" type="text" maxlength="60" autocomplete="off" class="field-input">
                    </template></Field>
                    <Field :label="t('c_personal.rmb_floor')"><template #control="{ id }">
                        <input :id="id" v-model="roomOf(h.id).floor" type="number" min="-5" max="200" class="field-input">
                    </template></Field>
                    <Btn variant="primary" type="submit" :disabled="busy || !roomOf(h.id).name.trim()">{{ t('c_personal.rmb_add_room') }}</Btn>
                </form>
            </FrameCard>
            <p v-else-if="h.rooms.length" class="hh-note">{{ t('c_personal.rmb_read_only') }}</p>
        </section>
        <EmptyState v-if="loaded && !state.households.length" icon="home" :title="t('c_hhpages.rm_no_household')" />
    </div>
</template>
