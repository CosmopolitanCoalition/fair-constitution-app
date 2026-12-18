<script setup>
/**
 * Rooms/StandingRooms (lane minutes-rooms, W-0696): the standing rooms of one legislature or
 * court, in its own order. Everyone can read this page. The institution's officer (the
 * Speaker or office staff of a legislature, a seated judge of a court) adds, renames,
 * reorders and retires rooms. Each change is one F-SPK-010 filing. Shown in the one frame.
 */
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Field from '@/Components/Ui/Field.vue';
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
const roomsHref = computed(() => '/rooms' + (props.institution.place ? '?jurisdiction=' + encodeURIComponent(props.institution.place.slug) : ''));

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
    <CivicPage :title="t('c_personal.mnr_rooms_heading', { name: institution.title })" :area="t('c_civic_frame.area_rooms')">
        <template #intro>{{ t('c_personal.mnr_rooms_lede') }}</template>
        <template #actions>
            <Link :href="roomsHref" class="btn btn--ghost">{{ t('c_personal.mnr_rooms_back') }}</Link>
        </template>

        <p v-if="error" role="alert" class="civ-actions"><CivicChip tone="bad">{{ t('c_civic_frame.rb_not_saved') }}</CivicChip><span>{{ error }}</span></p>
        <p v-if="notice" role="status" class="civ-actions"><CivicChip tone="ok">{{ notice }}</CivicChip></p>

        <FrameCard :title="t('c_personal.mnr_rooms_list')">
            <ol v-if="state.rooms.length" class="frame-list">
                <li v-for="(room, i) in state.rooms" :key="room.id ?? room.href">
                    <div class="frame-row">
                        <span class="civ-row-mark" aria-hidden="true">{{ i + 1 }}</span>
                        <span class="frame-row-main">
                            <Link v-if="room.href" :href="room.href" class="frame-row-t">{{ room.name }}</Link>
                            <span v-else class="frame-row-t">{{ room.name }}</span>
                            <span class="frame-row-s">{{ categoryLabel(room.category) }}</span>
                        </span>
                        <span class="frame-row-end">
                            <CivicChip v-if="room.formula" tone="muted" icon="lock">{{ t('c_personal.mnr_rooms_formula') }}</CivicChip>
                            <CivicChip v-if="room.in_use" tone="info" icon="users">{{ t('c_personal.mnr_rooms_in_use') }}</CivicChip>
                        </span>
                    </div>
                    <div v-if="state.canArrange && !room.formula" class="civ-actions sr-tools">
                        <Field :label="t('c_personal.mnr_rooms_rename_label', { name: room.name })">
                            <template #control="{ id, describedBy }">
                                <input :id="id" v-model="editing[room.id]" class="field-input" type="text" maxlength="120" :placeholder="room.name" :aria-describedby="describedBy" />
                            </template>
                        </Field>
                        <button type="button" class="btn btn--secondary btn--sm" :disabled="busy" @click="rename(room)">{{ t('c_personal.mnr_rooms_rename') }}</button>
                        <button type="button" class="btn btn--secondary btn--sm" :disabled="busy" :aria-label="t('c_personal.mnr_rooms_up_label', { name: room.name })" @click="move(room, -1)">{{ t('c_personal.mnr_rooms_up') }}</button>
                        <button type="button" class="btn btn--secondary btn--sm" :disabled="busy" :aria-label="t('c_personal.mnr_rooms_down_label', { name: room.name })" @click="move(room, 1)">{{ t('c_personal.mnr_rooms_down') }}</button>
                        <button type="button" class="btn btn--secondary btn--sm" :disabled="busy || room.in_use" @click="retire(room)">{{ t('c_personal.mnr_rooms_retire') }}</button>
                    </div>
                </li>
            </ol>
            <EmptyState v-else icon="home" :title="t('c_personal.mnr_rooms_none')" />
        </FrameCard>

        <FrameCard v-if="state.canArrange" :title="t('c_personal.mnr_rooms_add_title')">
            <form class="civ-form" @submit.prevent="add">
                <Field :label="t('c_personal.mnr_rooms_name')" required>
                    <template #control="{ id, describedBy }">
                        <input :id="id" v-model="newRoom.name" class="field-input" type="text" maxlength="120" required :aria-describedby="describedBy" />
                    </template>
                </Field>
                <Field :label="t('c_personal.mnr_rooms_category')">
                    <template #control="{ id, describedBy }">
                        <select :id="id" v-model="newRoom.category" class="select" :aria-describedby="describedBy">
                            <option v-for="c in categories" :key="c" :value="c">{{ categoryLabel(c) }}</option>
                        </select>
                    </template>
                </Field>
                <div class="civ-actions">
                    <button type="submit" class="btn btn--primary" :disabled="busy || !newRoom.name.trim()">{{ t('c_personal.mnr_rooms_add') }}</button>
                </div>
            </form>
        </FrameCard>
        <FrameCard v-else :title="t('c_personal.mnr_rooms_add_title')">
            <p class="civ-note">{{ t('c_personal.mnr_rooms_officer_only') }}</p>
            <div v-if="!signedIn" class="civ-actions frame-card-foot">
                <Link href="/login" class="btn btn--secondary btn--sm">{{ t('c_civic_frame.rb_lesson_sign_in') }}</Link>
                <span class="civ-note">{{ t('c_personal.mnr_rooms_sign_in') }}</span>
            </div>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.sr-tools { padding-block: 0 var(--space-3); padding-inline-start: calc(2.25rem + var(--space-3)); align-items: flex-end; }
.sr-tools .field { flex: 1 1 14rem; margin: 0; }
@media (max-width: 40rem) { .sr-tools { padding-inline-start: 0; } }
</style>
