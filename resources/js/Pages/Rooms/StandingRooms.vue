<script setup>
/**
 * Rooms/StandingRooms (lane minutes-rooms, W-0696): the standing rooms of one legislature or
 * court, in its own order. Everyone can read this page. The institution's officer (the
 * Speaker or office staff of a legislature, a seated judge of a court) adds, renames,
 * reorders and retires rooms. Each change is one F-SPK-010 filing.
 */
import { computed, ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import { csrfFetch } from '@/lib/csrf';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();
const props = defineProps({
    institution: { type: Object, required: true },
    rooms: { type: Array, default: () => [] },
    categories: { type: Array, default: () => [] },
    canArrange: { type: Boolean, default: false },
    signedIn: { type: Boolean, default: false },
});

const state = ref({ rooms: props.rooms, canArrange: props.canArrange });
const busy = ref(false);
const error = ref('');
const notice = ref('');
const newRoom = ref({ name: '', category: props.categories[0] ?? 'chambers' });
const editing = ref({});
const own = computed(() => state.value.rooms.filter(r => !r.formula));
const categoryLabel = c => t('c_personal.mnr_cat_' + c);

async function send(body, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/rooms/institution/${props.institution.type}/${props.institution.id}`, {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify(body),
        });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = { rooms: j.rooms ?? state.value.rooms, canArrange: !!j.canArrange };
        notice.value = done;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

const add = () => send({ action: 'add', name: newRoom.value.name, category: newRoom.value.category }, t('c_personal.mnr_rooms_added'))
    .then(() => { if (!error.value) newRoom.value.name = ''; });
const rename = room => send({ action: 'rename', room_id: room.id, name: editing.value[room.id] ?? room.name }, t('c_personal.mnr_rooms_renamed'));
const retire = room => send({ action: 'retire', room_id: room.id }, t('c_personal.mnr_rooms_retired'));
function move(room, step) {
    const ids = own.value.map(r => r.id);
    const i = ids.indexOf(room.id);
    const j = i + step;
    if (i < 0 || j < 0 || j >= ids.length) return;
    [ids[i], ids[j]] = [ids[j], ids[i]];
    send({ action: 'reorder', order: ids }, t('c_personal.mnr_rooms_moved'));
}
</script>

<template>
    <Head :title="t('c_personal.mnr_rooms_title')" />
    <div class="stack standing-rooms">
        <header>
            <h1>{{ t('c_personal.mnr_rooms_heading', { name: institution.title }) }}</h1>
            <p>{{ t('c_personal.mnr_rooms_lede') }}</p>
            <nav class="cluster" :aria-label="t('c_personal.mnr_rooms_nav')">
                <Link :href="'/rooms' + (institution.place ? '?jurisdiction=' + encodeURIComponent(institution.place.slug) : '')">{{ t('c_personal.mnr_rooms_back') }}</Link>
            </nav>
        </header>

        <p v-if="error" role="alert" class="error">{{ error }}</p>
        <p v-if="notice" role="status">{{ notice }}</p>

        <section class="card">
            <h2>{{ t('c_personal.mnr_rooms_list') }}</h2>
            <ol class="room-list">
                <li v-for="room in state.rooms" :key="room.id ?? room.href">
                    <div class="room-line">
                        <Link v-if="room.href" :href="room.href">{{ room.name }}</Link>
                        <strong v-else>{{ room.name }}</strong>
                        <span> · {{ categoryLabel(room.category) }}</span>
                        <span v-if="room.formula"> · {{ t('c_personal.mnr_rooms_formula') }}</span>
                        <span v-if="room.in_use"> · {{ t('c_personal.mnr_rooms_in_use') }}</span>
                    </div>
                    <div v-if="state.canArrange && !room.formula" class="room-tools">
                        <label>
                            <span class="sr-only">{{ t('c_personal.mnr_rooms_rename_label', { name: room.name }) }}</span>
                            <input v-model="editing[room.id]" type="text" maxlength="120" :placeholder="room.name" />
                        </label>
                        <button type="button" class="btn" :disabled="busy" @click="rename(room)">{{ t('c_personal.mnr_rooms_rename') }}</button>
                        <button type="button" class="btn" :disabled="busy" :aria-label="t('c_personal.mnr_rooms_up_label', { name: room.name })" @click="move(room, -1)">{{ t('c_personal.mnr_rooms_up') }}</button>
                        <button type="button" class="btn" :disabled="busy" :aria-label="t('c_personal.mnr_rooms_down_label', { name: room.name })" @click="move(room, 1)">{{ t('c_personal.mnr_rooms_down') }}</button>
                        <button type="button" class="btn" :disabled="busy || room.in_use" @click="retire(room)">{{ t('c_personal.mnr_rooms_retire') }}</button>
                    </div>
                </li>
            </ol>
            <p v-if="!state.rooms.length">{{ t('c_personal.mnr_rooms_none') }}</p>
        </section>

        <section v-if="state.canArrange" class="card">
            <h2>{{ t('c_personal.mnr_rooms_add_title') }}</h2>
            <form class="room-tools" @submit.prevent="add">
                <label>
                    {{ t('c_personal.mnr_rooms_name') }}
                    <input v-model="newRoom.name" type="text" maxlength="120" required />
                </label>
                <label>
                    {{ t('c_personal.mnr_rooms_category') }}
                    <select v-model="newRoom.category">
                        <option v-for="c in categories" :key="c" :value="c">{{ categoryLabel(c) }}</option>
                    </select>
                </label>
                <button type="submit" class="btn btn--primary" :disabled="busy || !newRoom.name.trim()">{{ t('c_personal.mnr_rooms_add') }}</button>
            </form>
        </section>
        <p v-else>{{ signedIn ? t('c_personal.mnr_rooms_officer_only') : t('c_personal.mnr_rooms_sign_in') }}</p>
    </div>
</template>

<style scoped>
.standing-rooms { max-inline-size: 60rem; margin-inline: auto; padding: var(--space-4); display: grid; gap: 1.2rem; }
.room-list { padding-inline-start: 1.4rem; display: grid; gap: .8rem; }
.room-tools { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; }
.room-tools input, .room-tools select { min-block-size: 44px; }
.standing-rooms a, .standing-rooms .btn { min-block-size: 44px; display: inline-flex; align-items: center; }
.error { color: var(--gov-danger, #b00020); }
.sr-only { position: absolute; inline-size: 1px; block-size: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
</style>
