<script setup>
/**
 * Setup flow 17 (W-0782, steps G8 and G11): the owner's view of guest calls on the node page.
 * It lists the live guest seats of the whole box with their room, and holds the two box settings:
 * 'Let people with no link join public meetings as guests' (off by default) and the most guests
 * in one room. Every rule is on the server: GET /node/guest-calls, POST /node/guest-calls/{seat}/remove
 * and POST /node/guest-calls/settings answer the owner only.
 */
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf.js';
import Btn from '@/Components/Ui/Btn.vue';

const { t } = useI18n();
const data = ref(null);
const error = ref(null);
const busy = ref(false);
const cap = ref('');
let timer = null;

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
        data.value = await call('/node/guest-calls', null, 'GET');
        if (cap.value === '') cap.value = String(data.value.cap);
        error.value = null;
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

const remove = (seat) => act(() => call('/node/guest-calls/' + encodeURIComponent(seat.id) + '/remove'));
const setWalkIn = (value) => act(() => call('/node/guest-calls/settings', { walk_in: value }));
const saveCap = () => act(async () => {
    const saved = await call('/node/guest-calls/settings', { cap: cap.value === '' ? null : Number(cap.value) });
    cap.value = String(saved.cap);
});

onMounted(() => {
    load();
    timer = setInterval(() => { if (typeof document === 'undefined' || document.visibilityState === 'visible') load(); }, 15000);
});
onBeforeUnmount(() => { if (timer) clearInterval(timer); });
</script>

<template>
    <section class="guest-owner" :aria-label="t('c_guestcall.owner_title')">
        <h2>{{ t('c_guestcall.owner_title') }}</h2>
        <p v-if="error" role="alert">{{ error }}</p>
        <template v-if="data">
            <label class="guest-owner__switch">
                <input type="checkbox" :checked="data.walk_in" :disabled="busy" @change="setWalkIn($event.target.checked)" />
                <span>{{ t('c_guestcall.owner_walk_in') }}</span>
            </label>
            <form class="guest-owner__row" @submit.prevent="saveCap">
                <label>
                    {{ t('c_guestcall.owner_cap') }}
                    <input v-model="cap" type="number" min="1" max="100" class="field-input" />
                </label>
                <Btn type="submit" variant="secondary" size="sm" :disabled="busy">{{ t('c_guestcall.owner_save') }}</Btn>
            </form>

            <h3>{{ t('c_guestcall.owner_live') }} ({{ data.seats.length }}<template v-if="data.more">+</template>)</h3>
            <ul v-if="data.seats.length" class="guest-owner__people">
                <li v-for="seat in data.seats" :key="seat.id">
                    <strong>{{ seat.name }}</strong>
                    <span class="guest-owner__tag">{{ seat.status === 'waiting' ? t('c_guestcall.host_waiting') : t('c_guestcall.tag_guest') }}</span>
                    <a v-if="seat.room.path" :href="seat.room.path">{{ seat.room.title || seat.room.kind }}</a>
                    <span v-else>{{ seat.room.title || seat.room.kind }}</span>
                    <Btn variant="danger" size="sm" @click="remove(seat)">{{ t('c_guestcall.host_remove') }}</Btn>
                </li>
            </ul>
            <p v-else class="guest-owner__note">{{ t('c_guestcall.owner_none') }}</p>
        </template>
    </section>
</template>

<style scoped>
.guest-owner { display: grid; gap: .65rem; }
.guest-owner h2 { margin: 0; font-size: var(--text-lg, 1.125rem); }
.guest-owner h3 { margin: .25rem 0 0; font-size: var(--text-base, 1rem); }
.guest-owner__row { display: flex; flex-wrap: wrap; gap: .65rem; align-items: end; }
.guest-owner__switch { display: inline-flex; gap: .4rem; align-items: center; }
.guest-owner__note { color: var(--gov-text-muted); margin: 0; }
.guest-owner__people { list-style: none; padding: 0; margin: 0; display: grid; gap: .5rem; }
.guest-owner__people li { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; }
.guest-owner__tag { font-size: .75rem; text-transform: uppercase; letter-spacing: .04em; }
</style>
