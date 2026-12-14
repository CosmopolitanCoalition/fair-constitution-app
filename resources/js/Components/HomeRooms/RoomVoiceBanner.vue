<script setup>
/**
 * What a screen in a room shows about the assistant (room-behaviour lane, W-0560, W-0563).
 * It asks the node every two seconds while the session is a TV kiosk. It shows that the assistant
 * listens or answers in this room, or names the room that answers instead. The answer text comes
 * only when the person it is for is signed in on this screen. The event "rules" passes the room's
 * rules up, so the screen bar can keep the camera off in a room set to no camera.
 */
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

const emit = defineEmits(['rules']);
const { t } = useI18n();
const page = usePage();
const room = ref(null), st = ref({ state: 'idle', answered_in: null, reply: null });
let timer = null;

async function load() {
    try {
        const r = await fetch('/household/rooms/screen', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!r.ok) return;
        const j = await r.json();
        room.value = j.room; st.value = j.state || { state: 'idle' };
        if (j.room) emit('rules', { camera_allowed: j.room.camera_allowed, listening_allowed: j.room.listening_allowed, quiet_now: j.room.quiet_now });
    } catch { /* The banner is an extra. A failed read shows nothing. */ }
}
onMounted(() => { if (page.props.kiosk) { load(); timer = setInterval(load, 2000); } });
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <div v-if="room && st.state !== 'idle'" class="rmb-banner" role="status" aria-live="polite">
        <template v-if="st.state === 'elsewhere'">{{ t('c_personal.rmb_screen_elsewhere', { room: st.answered_in || t('c_personal.rmb_screen_another_room') }) }}</template>
        <template v-else-if="st.state === 'listening'">{{ t('c_personal.rmb_screen_listening', { room: room.name }) }}</template>
        <template v-else-if="st.state === 'speaking'">
            <span>{{ t('c_personal.rmb_screen_answering', { room: room.name }) }}</span>
            <p v-if="st.reply" class="rmb-reply">{{ st.reply }}</p>
        </template>
    </div>
</template>

<style scoped>
.rmb-banner { padding: 0.6rem 1rem; border-radius: 0.75rem; border: 1px solid var(--gov-border, currentColor); font-size: 1.1rem; }
.rmb-reply { margin: 0.4rem 0 0; }
</style>
