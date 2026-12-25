<script setup>
/**
 * Work row W-1119, lane 5: the streams of other tools in a call. MeetingControls.vue opens it.
 *
 *   The list      each stream this person may see, what it does now, and the acts this person has: let it in, mute it,
 *                 take it out. The box says which (App\Services\Rooms\StreamsIn::listing).
 *   The form      makes a send address. The stream key shows one time, with the steps for OBS or a camera.
 */
import { computed, nextTick, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import { actOnStream, offerStream } from '@/lib/streamsIn.js';

const props = defineProps({
    /** The part "streams" of the state of the meeting. */
    item: { type: Object, required: true },
    /** The room, as the reads of the state name it. */
    source: { type: Object, required: true },
});
const emit = defineEmits(['close']);
const { t } = useI18n();
const name = ref('');
const busy = ref(false);
const error = ref(null);
const note = ref('');
const fresh = ref(null); // { id, server, port, key }: the address just made. It is not kept after this panel closes.
const steps = ref(null);
const says = (s) => (s.fault ? t('c_dock.si_state_fault') : s.muted && s.state === 'in' ? t('c_dock.si_state_muted') : t('c_dock.si_state_' + s.state));
const by = (s) => (s.mine ? t('c_dock.si_by_you') : s.by ? t('c_dock.si_by', { name: s.by }) : '');
const how = () => ({ fallback: t('c_dock.mt_failed'), t });
// A box with no address of its own set: the name in the address bar is the name that works from here.
const server = computed(() => (fresh.value ? fresh.value.server ?? `rtmp://${window.location.hostname}:${fresh.value.port}/in` : ''));
const now = computed(() => props.item.streams.find((s) => s.id === fresh.value?.id) ?? null);

async function run(fn) {
    if (busy.value) return;
    busy.value = true;
    error.value = null;
    note.value = '';
    try { error.value = await fn(); } finally { busy.value = false; }
}
const act = (s, what) => run(async () => {
    const no = await actOnStream(props.source, s.id, what, how());
    if (!no && what === 'end' && fresh.value?.id === s.id) fresh.value = null;
    return no;
});
const make = () => run(async () => {
    const made = await offerStream(props.source, name.value, how());
    if (typeof made === 'string') return made;
    fresh.value = made;
    name.value = '';
    await nextTick();
    steps.value?.focus();
    return null;
});
async function copy(text) {
    try { await navigator.clipboard.writeText(text); error.value = null; note.value = t('c_dock.si_copied'); } catch { error.value = t('c_dock.si_copy_failed'); }
}
</script>

<template>
    <div class="streams-in" role="group" :aria-label="t('c_dock.mt_streams')" @keydown.esc.stop="emit('close')">
        <ul v-if="item.streams.length" class="streams-in__list">
            <li v-for="s in item.streams" :key="s.id" class="streams-in__one">
                <div class="streams-in__who">
                    <strong><bdi>{{ s.name }}</bdi></strong>
                    <span class="streams-in__note">{{ says(s) }} <bdi v-if="by(s)">{{ by(s) }}</bdi></span>
                </div>
                <div class="streams-in__row">
                    <button v-if="s.can_admit" type="button" class="btn btn--primary btn--sm" :disabled="busy" :aria-label="t('c_dock.si_admit_label', { name: s.name })" @click="act(s, 'admit')">
                        <Icon name="check" size="sm" />{{ t('c_dock.si_admit') }}</button>
                    <button v-if="s.can_mute" type="button" class="btn btn--secondary btn--sm" :disabled="busy" :aria-label="s.muted ? t('c_dock.si_unmute_label', { name: s.name }) : t('c_dock.si_mute_label', { name: s.name })" @click="act(s, s.muted ? 'unmute' : 'mute')">
                        <Icon :name="s.muted ? 'volume' : 'mute'" size="sm" />{{ s.muted ? t('c_dock.si_unmute') : t('c_dock.si_mute') }}</button>
                    <button v-if="s.can_end" type="button" class="btn btn--danger btn--sm" :disabled="busy" :aria-label="t('c_dock.si_end_label', { name: s.name })" @click="act(s, 'end')">
                        <Icon name="x" size="sm" />{{ t('c_dock.si_end') }}</button>
                </div>
            </li>
        </ul>
        <p v-else class="streams-in__note">{{ t('c_dock.si_none') }}</p>

        <div v-if="fresh" class="streams-in__fresh">
            <h4 ref="steps" tabindex="-1">{{ t('c_dock.si_steps') }}</h4>
            <p class="streams-in__once"><Icon name="key" size="sm" />{{ t('c_dock.si_once') }}</p>
            <ol>
                <li>{{ t('c_dock.si_step_open') }}</li>
                <li>{{ t('c_dock.si_step_server') }}
                    <span class="streams-in__copy"><code dir="ltr">{{ server }}</code><button type="button" class="btn btn--secondary btn--sm" @click="copy(server)"><Icon name="copy" size="sm" />{{ t('c_dock.si_copy_server') }}</button></span></li>
                <li>{{ t('c_dock.si_step_key') }}
                    <span class="streams-in__copy"><code dir="ltr">{{ fresh.key }}</code><button type="button" class="btn btn--secondary btn--sm" @click="copy(fresh.key)"><Icon name="copy" size="sm" />{{ t('c_dock.si_copy_key') }}</button></span></li>
                <li>{{ now?.can_admit ? t('c_dock.si_step_go_host') : t('c_dock.si_step_go') }}</li>
            </ol>
            <p class="streams-in__note">{{ t('c_dock.si_camera') }}
                <button type="button" class="btn btn--ghost btn--sm" @click="copy(server + '/' + fresh.key)"><Icon name="copy" size="sm" />{{ t('c_dock.si_copy_line') }}</button></p>
            <p v-if="now" role="status">{{ says(now) }}</p>
        </div>
        <form v-else-if="item.can_on" class="streams-in__form" @submit.prevent="make">
            <label>{{ t('c_dock.si_name') }}
                <input v-model="name" class="field-input" type="text" maxlength="80" :placeholder="t('c_dock.si_name_hint')" autocomplete="off" />
            </label>
            <p class="streams-in__note">{{ t('c_dock.si_rule') }}</p>
            <p class="streams-in__note">{{ t('c_dock.si_box') }} <Link href="/connections/services">{{ t('c_dock.si_box_link') }}</Link></p>
            <div class="streams-in__row"><button type="submit" class="btn btn--primary btn--sm" :disabled="busy"><Icon name="plus" size="sm" />{{ t('c_dock.si_make') }}</button></div>
        </form>
        <p v-else-if="item.why" class="streams-in__note">{{ item.why }}</p>
        <p v-if="error" role="alert">{{ error }}</p>
        <p v-if="note" class="streams-in__note" role="status">{{ note }}</p>
        <div class="streams-in__row"><button type="button" class="btn btn--ghost btn--sm" @click="emit('close')">{{ t('c_dock.si_close') }}</button></div>
    </div>
</template>

<style scoped>
.streams-in { display: grid; gap: 0.6rem; border-block-start: 1px solid var(--gov-border); padding-block-start: 0.6rem; min-inline-size: 0; }
.streams-in p { margin: 0; }
.streams-in__list { list-style: none; margin: 0; padding: 0; display: grid; gap: 0.6rem; }
.streams-in__one { display: flex; flex-wrap: wrap; gap: 0.5rem; justify-content: space-between; align-items: center; }
.streams-in__who { display: grid; gap: 0.1rem; min-inline-size: 0; flex: 1 1 12rem; overflow-wrap: anywhere; }
.streams-in__row { display: flex; flex-wrap: wrap; gap: 0.5rem; }
.streams-in .btn { min-block-size: 2.75rem; }
.streams-in__note { color: var(--gov-text-muted); font-size: 0.9rem; }
.streams-in__form { display: grid; gap: 0.5rem; }
.streams-in__fresh { display: grid; gap: 0.5rem; border: 1px solid var(--gov-border); border-radius: 0.5rem; padding: 0.65rem 0.75rem; min-inline-size: 0; }
.streams-in__fresh h4 { margin: 0; font-size: 1em; }
.streams-in__fresh ol { margin: 0; padding-inline-start: 1.4rem; display: grid; gap: 0.6rem; }
.streams-in__once { display: flex; gap: 0.4rem; align-items: flex-start; font-weight: 600; }
.streams-in__copy { display: flex; flex-wrap: wrap; gap: 0.5rem; align-items: center; margin-block-start: 0.25rem; }
.streams-in__copy code { overflow-wrap: anywhere; min-inline-size: 0; }
:global([data-screen="tv"] .streams-in .streams-in__note) { font-size: 1.15rem; }
</style>
