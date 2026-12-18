<script setup>
// Lane R2: drawn as a card of the one frame on the Assistant modes page.
import HhStatus from '@/Components/Household/HhStatus.vue';
/**
 * Lane voice-join - the default mode of each room, on the modes settings page.
 *
 * Every screen of a room goes back to the room's default mode after the idle time, unless the
 * screen set a default of its own. The head or an adult of the household changes a room's default.
 * On a room screen that set its own default, one button makes it follow the room again.
 */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';

const { t } = useI18n();
const rooms = ref([]), modes = ref([]), screen = ref(null), guest = ref(false);
const loaded = ref(false), busy = ref(false), error = ref(''), notice = ref('');

function apply(j) {
    rooms.value = j.rooms || [];
    modes.value = j.modes || [];
    screen.value = j.screen || null;
    guest.value = !!j.guest;
}

async function call(url, method, body, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(url, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.vcj_failed'));
        apply(j);
        if (done) notice.value = done;
    } catch (e) { error.value = e.message; } finally { busy.value = false; loaded.value = true; }
}

const modeName = key => modes.value.find(m => m.key === key)?.name || t('c_personal.vcj_room_home');
const saveRoom = (room, mode) => call(`/settings/assistant-modes/rooms/${room.id}`, 'PUT', { mode: mode || null }, t('c_personal.vcj_room_saved', { room: room.name }));
const followRoom = () => call('/display/mode/default', 'DELETE', null, t('c_personal.vcj_follow_done'));

onMounted(() => call('/settings/assistant-modes/rooms', 'GET'));
</script>

<template>
    <section class="frame-card" aria-labelledby="vcj-rooms">
        <div class="frame-card-head"><h2 id="vcj-rooms">{{ t('c_personal.vcj_rooms_title') }}</h2></div>
        <p class="hh-note">{{ t('c_personal.vcj_rooms_help') }}</p>
        <HhStatus :notice="notice" :error="error" />
        <p v-if="loaded && !rooms.length" class="hh-note">{{ t('c_personal.vcj_rooms_none') }} <a href="/household#rooms">{{ t('c_hhpages.rm_add_title') }}</a></p>
        <ul v-else class="frame-list">
            <li v-for="room in rooms" :key="room.id" class="frame-row">
                <Field :label="room.household ? t('c_personal.vcj_room_label', { room: room.name, household: room.household }) : room.name"
                    :hint="t('c_personal.vcj_room_screens', { n: room.screens })">
                    <template #control="{ id, describedBy }">
                        <select v-if="room.may_edit && !guest" :id="id" class="select" :value="room.default || ''" :disabled="busy" :aria-describedby="describedBy"
                            @change="saveRoom(room, $event.target.value)">
                            <option value="">{{ t('c_personal.vcj_room_home') }}</option>
                            <option v-for="m in modes" :key="m.key" :value="m.key">{{ m.name }}</option>
                        </select>
                        <span v-else :id="id" :aria-describedby="describedBy">{{ modeName(room.default) }}</span>
                    </template>
                </Field>
            </li>
        </ul>
        <template v-if="screen && screen.room && screen.own_default && !guest">
            <p>{{ t('c_personal.vcj_follow_help') }}</p>
            <Btn variant="secondary" :disabled="busy" @click="followRoom">{{ t('c_personal.vcj_follow') }}</Btn>
        </template>
    </section>
</template>
