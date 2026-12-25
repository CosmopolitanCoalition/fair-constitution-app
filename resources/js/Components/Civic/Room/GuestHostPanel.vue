<script setup>
/**
 * Setup flow 19 (W-0784, steps G1, G3, G6): 'Invite a guest' in a live room. Used by
 * Rooms/Institution.vue, Legislature/LiveCivicRoom.vue and Civic/PrivateRoom.vue.
 *
 * The host makes a short link with a QR code (the stable box address, W-0777), picks how long it
 * works (this call only, 24 hours, 7 days) and whether each guest is admitted by hand (on and
 * locked in a private room). While the panel is open it reads the waiting list and the guests every
 * few seconds: Admit, Refuse, Remove, Mute, 'Stop new guests' (room host only) and 'Remove all guests'
 * (a link maker: the guests of their own links).
 *
 * Every rule is on the server (App\Services\Rooms\GuestCalls). The panel shows only what the
 * server says this person may do.
 */
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf.js';
import QrCode from '@/Components/Sharing/QrCode.vue';
import Btn from '@/Components/Ui/Btn.vue';
import { useSpoken } from '@/lib/spokenAct';
import { LIVE_PART, liveGuestStep } from '@/lib/liveRoomActs.js';

const props = defineProps({
    kind: { type: String, required: true },
    id: { type: String, required: true },
    // Open the panel at once (the S7.4a step opens the room with ?guests=1).
    startOpen: { type: Boolean, default: false },
});
const { t } = useI18n();

const open = ref(props.startOpen);
const data = ref(null);
const error = ref(null);
const busy = ref(false);
const life = ref('call');
const admitEach = ref(false);
const fresh = ref(null);
let timer = null;

const query = computed(() => '?kind=' + encodeURIComponent(props.kind) + '&id=' + encodeURIComponent(props.id));
const links = computed(() => (fresh.value ? [fresh.value, ...(data.value?.links ?? []).filter((l) => l.id !== fresh.value.id)] : (data.value?.links ?? [])));
const admitLocked = computed(() => !!data.value?.admit_locked);

async function call(url, body = null, method = 'POST') {
    const response = await csrfFetch(url, {
        method,
        headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
        body: method === 'GET' ? undefined : JSON.stringify(body ?? {}),
    }, t);
    const json = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(json.error || json.message || t('c_guestcall.host_error'));
    return json;
}

async function load() {
    try {
        data.value = await call('/rooms/guests/panel' + query.value, null, 'GET');
        error.value = null;
        if (admitLocked.value) admitEach.value = true;
    } catch (e) {
        error.value = e.message;
    }
}

async function act(fn) {
    if (busy.value) return;
    busy.value = true;
    try {
        await fn();
        error.value = null;
        await load();
    } catch (e) {
        error.value = e.message;
    } finally {
        busy.value = false;
    }
}

const makeLink = () => act(async () => {
    fresh.value = await call('/rooms/guests/link', { kind: props.kind, id: props.id, life: life.value, admit_each: admitLocked.value ? true : admitEach.value });
});
const cancelLink = (link) => act(async () => {
    await call('/rooms/guests/links/' + encodeURIComponent(link.id) + '/cancel');
    if (fresh.value?.id === link.id) fresh.value = null;
});
const seatAct = (seat, action) => act(() => call('/rooms/guests/' + encodeURIComponent(seat.id) + '/' + action));
const setStopped = (stopped) => act(() => call('/rooms/guests/stop', { kind: props.kind, id: props.id, stopped }));
const removeAll = () => act(() => call('/rooms/guests/remove-all', { kind: props.kind, id: props.id }));

// Work row W-0545: "invite a guest" and "let them in" by voice, in a person's own room. The panel opens, makes a guest
// link with the choices shown (this call only), or admits each guest that waits. The server checks each request as a press.
useSpoken(LIVE_PART, async (said) => {
    if (said !== 'invite' && said !== 'admit') return;
    open.value = true;
    await load();
    const step = liveGuestStep(said, { canInvite: !!data.value?.can_invite, canManage: !!data.value?.can_manage, waiting: data.value?.waiting?.length ?? 0 });
    if (step === 'link') await makeLink();
    else if (step === 'admit') for (const seat of [...data.value.waiting]) await seatAct(seat, 'admit');
});

async function copy(url) {
    try { await navigator.clipboard.writeText(url); } catch { /* the link is on screen to copy by hand */ }
}

function startPolling() {
    stopPolling();
    load();
    timer = setInterval(() => { if (typeof document === 'undefined' || document.visibilityState === 'visible') load(); }, 5000);
}
function stopPolling() { if (timer) { clearInterval(timer); timer = null; } }
watch(open, (value) => (value ? startPolling() : stopPolling()), { immediate: true });
onBeforeUnmount(stopPolling);

const lifeLabel = (value) => ({ call: t('c_guestcall.life_call'), '24h': t('c_guestcall.life_24h'), '7d': t('c_guestcall.life_7d') }[value] ?? value);
</script>

<template>
    <section class="guest-host" :aria-label="t('c_guestcall.host_title')">
        <Btn variant="secondary" size="sm" :pressed="open" @click="open = !open">{{ t('c_guestcall.host_title') }}</Btn>
        <div v-if="open" class="guest-host__body">
            <p v-if="error" role="alert">{{ error }}</p>
            <p v-if="data?.encrypted" role="status">{{ t('c_guestcall.host_encrypted') }}</p>

            <template v-if="data?.can_invite">
                <p>{{ t('c_guestcall.host_no_account') }}</p>
                <p v-if="!data.secure" class="guest-host__note">{{ t('c_guestcall.host_plain_address') }}</p>
                <div class="guest-host__row">
                    <label>
                        {{ t('c_guestcall.host_life') }}
                        <select v-model="life" class="field-input">
                            <option value="call">{{ t('c_guestcall.life_call') }}</option>
                            <option value="24h">{{ t('c_guestcall.life_24h') }}</option>
                            <option value="7d">{{ t('c_guestcall.life_7d') }}</option>
                        </select>
                    </label>
                    <label class="guest-host__switch">
                        <input v-model="admitEach" type="checkbox" :disabled="admitLocked" />
                        <span>{{ t('c_guestcall.host_admit_each') }}</span>
                    </label>
                </div>
                <p v-if="admitLocked" class="guest-host__note">{{ t('c_guestcall.host_admit_locked') }}</p>
                <Btn variant="primary" size="sm" :disabled="busy" @click="makeLink">{{ t('c_guestcall.host_make_link') }}</Btn>
            </template>
            <p v-else-if="data && !data.can_manage" class="guest-host__note">{{ t('c_guestcall.host_cannot_invite') }}</p>

            <ul v-if="links.length" class="guest-host__links">
                <li v-for="link in links" :key="link.id">
                    <p class="guest-host__url"><a :href="link.url">{{ link.url }}</a></p>
                    <p class="guest-host__note">{{ lifeLabel(link.life) }}<template v-if="link.admit_each"> · {{ t('c_guestcall.host_admit_each') }}</template></p>
                    <p v-if="link.phone">{{ link.phone }}</p>
                    <p v-if="link.note === 'localhost_only'" class="guest-host__note">{{ t('c_guestcall.host_localhost_only') }}</p>
                    <QrCode :value="link.url" :ends-at="link.expires_at" :label="t('c_guestcall.host_qr_label')" />
                    <div class="guest-host__row">
                        <Btn variant="ghost" size="sm" @click="copy(link.url)">{{ t('c_guestcall.host_copy') }}</Btn>
                        <Btn variant="ghost" size="sm" :disabled="busy" @click="cancelLink(link)">{{ t('c_guestcall.host_cancel_link') }}</Btn>
                    </div>
                </li>
            </ul>

            <template v-if="data?.can_manage">
                <h3>{{ t('c_guestcall.host_waiting') }} ({{ data.waiting.length }})</h3>
                <ul v-if="data.waiting.length" class="guest-host__people">
                    <li v-for="seat in data.waiting" :key="seat.id">
                        <strong>{{ seat.name }}</strong>
                        <Btn variant="primary" size="sm" :disabled="busy" @click="seatAct(seat, 'admit')">{{ t('c_guestcall.host_admit') }}</Btn>
                        <Btn variant="ghost" size="sm" :disabled="busy" @click="seatAct(seat, 'refuse')">{{ t('c_guestcall.host_refuse') }}</Btn>
                    </li>
                </ul>
                <p v-else class="guest-host__note">{{ t('c_guestcall.host_nobody_waiting') }}</p>

                <h3>{{ t('c_guestcall.host_guests') }} ({{ data.guests.length }})</h3>
                <ul v-if="data.guests.length" class="guest-host__people">
                    <li v-for="seat in data.guests" :key="seat.id">
                        <strong>{{ seat.name }}</strong> <span class="guest-host__tag">{{ t('c_guestcall.tag_guest') }}</span>
                        <Btn variant="ghost" size="sm" :disabled="busy" @click="seatAct(seat, 'mute')">{{ t('c_guestcall.host_mute') }}</Btn>
                        <Btn variant="danger" size="sm" @click="seatAct(seat, 'remove')">{{ t('c_guestcall.host_remove') }}</Btn>
                    </li>
                </ul>
                <p v-else class="guest-host__note">{{ t('c_guestcall.host_no_guests') }}</p>

                <div class="guest-host__row">
                    <!-- 'Stop new guests' holds for the whole room: the room host only. A link maker removes their own guests. -->
                    <label v-if="data.can_stop" class="guest-host__switch">
                        <input type="checkbox" :checked="data.stopped" @change="setStopped($event.target.checked)" />
                        <span>{{ t('c_guestcall.host_stop_new') }}</span>
                    </label>
                    <Btn variant="danger" size="sm" @click="removeAll">{{ data.is_host ? t('c_guestcall.host_remove_all') : t('c_guestcall.host_remove_all_mine') }}</Btn>
                </div>
            </template>
        </div>
    </section>
</template>

<style scoped>
.guest-host { display: grid; gap: .5rem; }
.guest-host__body { display: grid; gap: .65rem; border: 1px solid var(--gov-border); border-radius: .5rem; padding: .85rem; }
.guest-host__row { display: flex; flex-wrap: wrap; gap: .65rem; align-items: center; }
.guest-host__switch { display: inline-flex; gap: .4rem; align-items: center; }
.guest-host__note { color: var(--gov-text-muted); margin: 0; }
.guest-host__links, .guest-host__people { list-style: none; padding: 0; margin: 0; display: grid; gap: .65rem; }
.guest-host__people li { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; }
.guest-host__url { overflow-wrap: anywhere; margin: 0; }
.guest-host__tag { font-size: .75rem; text-transform: uppercase; letter-spacing: .04em; }
.guest-host h3 { margin: .25rem 0 0; font-size: var(--text-base, 1rem); }
</style>
