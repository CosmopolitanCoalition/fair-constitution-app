<script setup>
/**
 * Lane scheduled-stream (W-0645). Scheduled broadcasts of a room.
 * Everyone who may enter the room sees the next scheduled broadcast. A person can plan a broadcast
 * of the room for a set time, see their own schedules, cancel one, and stop one that runs.
 * When a schedule has started and the person is in the call, this asks the panel to send the
 * room's picture from this browser.
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { CalendarClock } from 'lucide-vue-next';
import Btn from '@/Components/Ui/Btn.vue';
import { broadcast, endBroadcast } from '@/lib/roomBroadcast.js';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { listText } from '@/lib/listText.js';
const lf = useLocaleFormat(); // dates and numbers in the app language

const props = defineProps({
    room: { type: String, required: true },
    jurisdictionId: { type: String, default: null },
    title: { type: String, default: '' },
    accounts: { type: Array, default: () => [] },
    inCall: { type: Boolean, default: false },
});
const emit = defineEmits(['attach']);

const { t } = useI18n();
const tx = (k, p) => t('c_personal.sst_' + k, p ?? {});

const ready = ref(false);
const inRoom = ref(false);
const next = ref(null);
const mine = ref([]);
const owners = ref([]);
const scenes = ref([]);
const open = ref(false);
const error = ref('');
const notice = ref('');
const saving = ref(false);
const tried = new Set(); // broadcast ids this page already tried to send
let poll = null;

// The form. Times are the person's local time; they are sent with their offset.
const pad = (n) => String(n).padStart(2, '0');
const local = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
const form = ref({ title: '', starts: '', ends: '', owner: '', onNode: true, accounts: [], framing: 'landscape', scene: '' });
function resetForm() {
    const start = new Date(Date.now() + 60 * 60 * 1000);
    start.setMinutes(0, 0, 0);
    form.value = { title: props.title, starts: local(start), ends: local(new Date(start.getTime() + 60 * 60 * 1000)), owner: owners.value[0] ? `${owners.value[0].type}:${owners.value[0].id}` : '', onNode: true, accounts: [], framing: 'landscape', scene: '' };
}

const when = (iso) => lf.dateTime(iso, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
const statusText = (s) => tx('status_' + s.status);
const canSave = computed(() => !saving.value && form.value.starts && form.value.ends && (form.value.onNode || form.value.accounts.length > 0));
const visible = computed(() => ready.value && (next.value || mine.value.length || inRoom.value));

function csrf() {
    return document.querySelector('meta[name="csrf-token"]')?.content ?? '';
}
async function send(url, body) {
    const r = await fetch(url, {
        method: 'POST', credentials: 'same-origin', body: JSON.stringify(body ?? {}),
        headers: { 'X-CSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json', 'Content-Type': 'application/json' },
    });
    const d = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(d.message || tx('failed'));
    return d;
}

async function load() {
    try {
        const q = new URLSearchParams({ room: props.room });
        if (props.jurisdictionId) q.set('jurisdiction_id', props.jurisdictionId);
        const r = await fetch(`/broadcasts/schedules?${q}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (!r.ok) return;
        const d = await r.json();
        ready.value = Boolean(d.ready);
        inRoom.value = Boolean(d.in_room);
        next.value = d.next;
        mine.value = d.mine ?? [];
        owners.value = d.owners ?? [];
        scenes.value = d.scenes ?? [];
        if (!form.value.owner && owners.value.length) form.value.owner = `${owners.value[0].type}:${owners.value[0].id}`;
        attachIfDue();
    } catch { /* the list is a courtesy; the next poll tries again */ }
}

// A schedule of this person has started this room's broadcast: this browser sends the picture.
function attachIfDue() {
    if (!props.inCall || broadcast.phase !== 'idle') return;
    const s = mine.value.find((x) => x.mine && x.status === 'running' && x.broadcast_live && x.broadcast_id && x.room === props.room && !tried.has(x.broadcast_id));
    if (!s) return;
    tried.add(s.broadcast_id);
    emit('attach', s);
}

async function save() {
    error.value = '';
    notice.value = '';
    saving.value = true;
    try {
        const [ownerType, ownerId] = form.value.owner.split(':');
        await send('/broadcasts/schedules', {
            room: props.room, jurisdiction_id: props.jurisdictionId, title: form.value.title,
            owner_type: ownerType || 'user', owner_id: ownerType === 'organization' ? ownerId : null,
            starts_at: new Date(form.value.starts).toISOString(), ends_at: new Date(form.value.ends).toISOString(),
            on_node: form.value.onNode, accounts: form.value.accounts, framing: form.value.framing, scene_id: form.value.scene || null,
        });
        notice.value = tx('saved');
        open.value = false;
        await load();
    } catch (e) {
        error.value = e.message;
    } finally {
        saving.value = false;
    }
}

async function cancel(s) {
    error.value = '';
    try {
        await send(`/broadcasts/schedules/${s.id}/cancel`);
        await load();
    } catch (e) {
        error.value = e.message;
    }
}

// Stopping by hand uses the broadcast's own stop route, the same as the stop button. That route lets
// the maker stop it; a person acting for the organization stops it with Cancel.
async function stopNow(s) {
    error.value = '';
    try {
        await endBroadcast(s.broadcast_id);
        await load();
    } catch (e) {
        error.value = e.message;
    }
}

function toggle() {
    open.value = !open.value;
    if (open.value) resetForm();
}

watch(() => props.inCall, () => attachIfDue());
watch(() => broadcast.phase, () => attachIfDue());
onMounted(() => { load(); poll = setInterval(load, 20000); });
onBeforeUnmount(() => clearInterval(poll));
</script>

<template>
    <section v-if="visible" class="space-y-2 rounded-xl border border-black/10 p-3 text-sm dark:border-white/10" :aria-label="tx('heading')">
        <p v-if="next" class="flex items-start gap-2" role="status">
            <CalendarClock :size="16" class="mt-0.5 shrink-0" aria-hidden="true" />
            <span v-if="next.status === 'running'">{{ tx('next_running', { title: next.title, by: next.owner || next.by }) }}</span>
            <span v-else>{{ tx('next', { title: next.title, when: when(next.starts_at), by: next.owner || next.by }) }}</span>
        </p>

        <div v-if="inRoom" class="flex flex-wrap items-center gap-2">
            <Btn variant="secondary" :pressed="open" @click="toggle">
                <CalendarClock :size="16" class="me-1.5 inline" aria-hidden="true" />{{ tx('button') }}
            </Btn>
            <span v-if="notice" class="text-xs text-gov-fg-muted" role="status">{{ notice }}</span>
        </div>

        <form v-if="open && inRoom" class="space-y-3" @submit.prevent="save">
            <label class="block">
                <span class="font-medium">{{ tx('title') }}</span>
                <input v-model="form.title" type="text" maxlength="160" class="form-input mt-1 w-full rounded border-black/10 bg-transparent dark:border-white/10" />
            </label>
            <div class="flex flex-wrap gap-3">
                <label class="block">
                    <span class="font-medium">{{ tx('starts') }}</span>
                    <input v-model="form.starts" type="datetime-local" required class="form-input mt-1 rounded border-black/10 bg-transparent dark:border-white/10" />
                </label>
                <label class="block">
                    <span class="font-medium">{{ tx('ends') }}</span>
                    <input v-model="form.ends" type="datetime-local" required class="form-input mt-1 rounded border-black/10 bg-transparent dark:border-white/10" />
                </label>
            </div>
            <label v-if="owners.length > 1" class="block">
                <span class="font-medium">{{ tx('owner') }}</span>
                <select v-model="form.owner" class="form-select mt-1 rounded border-black/10 bg-transparent dark:border-white/10">
                    <option v-for="o in owners" :key="o.type + o.id" :value="`${o.type}:${o.id}`">{{ o.type === 'user' ? tx('owner_me') : o.name }}</option>
                </select>
            </label>
            <fieldset class="space-y-1.5">
                <legend class="font-medium">{{ tx('where') }}</legend>
                <label class="flex items-center gap-2"><input v-model="form.onNode" type="checkbox" class="rounded" /> {{ tx('on_node') }}</label>
                <label v-for="a in accounts" :key="a.key" class="flex items-center gap-2">
                    <input v-model="form.accounts" type="checkbox" class="rounded" :value="a.key" /> {{ a.name }}
                </label>
                <p v-if="!accounts.length" class="text-xs text-gov-fg-muted">{{ tx('no_accounts') }}</p>
            </fieldset>
            <fieldset class="flex flex-wrap items-center gap-4">
                <legend class="font-medium">{{ tx('shape') }}</legend>
                <label class="inline-flex items-center gap-1.5"><input v-model="form.framing" type="radio" value="landscape" /> {{ tx('landscape') }}</label>
                <label class="inline-flex items-center gap-1.5"><input v-model="form.framing" type="radio" value="portrait" /> {{ tx('portrait') }}</label>
            </fieldset>
            <label v-if="scenes.length" class="block">
                <span class="font-medium">{{ tx('scene') }}</span>
                <select v-model="form.scene" class="form-select mt-1 rounded border-black/10 bg-transparent dark:border-white/10">
                    <option value="">{{ tx('scene_current') }}</option>
                    <option v-for="s in scenes" :key="s.id" :value="s.id">{{ s.name }}</option>
                </select>
            </label>
            <p class="text-xs text-gov-fg-muted">{{ tx('how') }}</p>
            <Btn variant="primary" type="submit" :disabled="!canSave">{{ tx('save') }}</Btn>
        </form>

        <ul v-if="mine.length" class="space-y-2" :aria-label="tx('mine')">
            <li v-for="s in mine" :key="s.id" class="rounded-lg border border-black/10 p-2 dark:border-white/10">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-medium">{{ s.title }}</span>
                    <span class="text-xs text-gov-fg-muted">{{ when(s.starts_at) }} - {{ when(s.ends_at) }}</span>
                    <span class="rounded-full bg-black/10 px-2 py-0.5 text-xs dark:bg-white/10">{{ statusText(s) }}</span>
                    <span v-if="s.owner" class="text-xs text-gov-fg-muted">{{ tx('for_owner', { name: s.owner }) }}</span>
                </div>
                <p class="text-xs text-gov-fg-muted">{{ listText([...(s.targets ?? []).map((x) => x.name), ...(s.on_node ? [tx('this_node')] : [])]) }}</p>
                <p v-if="s.last_error && s.status !== 'done' && s.status !== 'cancelled'" class="text-xs text-status-warning" role="alert">{{ s.last_error }}</p>
                <div class="mt-1 flex flex-wrap gap-3 text-xs">
                    <button v-if="s.mine && s.status === 'running' && s.broadcast_live" type="button" class="underline" @click="stopNow(s)">{{ tx('stop') }}</button>
                    <button v-if="s.can_cancel" type="button" class="underline" @click="cancel(s)">{{ tx('cancel') }}</button>
                </div>
            </li>
        </ul>

        <p v-if="error" class="text-sm text-status-warning" role="alert">{{ error }}</p>
    </section>
</template>
