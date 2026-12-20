<script setup>
/* Speaker volume and mute, microphone mute, camera on/off for the room this display is in.
   Shown only in the browser on the box itself (the shared prop roomControls). The server refuses everyone else. */
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import Glyph from '@/Components/Jarvis/Glyph.vue';
import { devicePoller } from '@/lib/devicePoll';

const { t } = useI18n();
const st = ref(null), error = ref(''), busy = ref(false);
// W-0994: one read at a time; a refused read ends the reads for good and hides the controls; a failed
// read waits longer each time (lib/devicePoll.js). Before, every screen asked every 6 seconds for ever.
const poll = devicePoller({
    async read() {
        const r = await fetch('/workspace/device', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        let body = null;
        try { body = await r.json(); } catch { /* an answer with no JSON body */ }
        return { status: r.status, body };
    },
    onState(body) { st.value = body; error.value = ''; },
    onError() { st.value = null; error.value = t('c_personal.dev_unavailable'); },
    onRefused() { st.value = null; error.value = ''; },
});
async function act(action, value) {
    busy.value = true;
    try {
        const r = await csrfFetch('/workspace/device', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action, value }) });
        if (!r.ok) throw new Error();
        st.value = await r.json(); error.value = '';
    } catch { error.value = t('c_personal.dev_unavailable'); } finally { busy.value = false; }
}
onMounted(() => poll.start());
onBeforeUnmount(() => poll.stop());
const vol = d => act('volume', Math.max(0, Math.min(100, (st.value?.speaker.volume ?? 0) + d)));
</script>

<template>
    <div v-if="st || error" class="dc" role="group" :aria-label="t('c_personal.dev_group')">
        <template v-if="st">
            <button class="dcb" :disabled="busy" :aria-label="t('c_personal.dev_vol_down')" @click="vol(-5)">−</button>
            <span class="dcv" aria-live="polite">{{ st.speaker.muted ? t('c_personal.dev_muted') : st.speaker.volume + '%' }}</span>
            <button class="dcb" :disabled="busy" :aria-label="t('c_personal.dev_vol_up')" @click="vol(5)">+</button>
            <button class="dcb" :class="{ off: st.speaker.muted }" :aria-pressed="st.speaker.muted" :disabled="busy" @click="act('speaker_mute', !st.speaker.muted)"><Glyph :name="st.speaker.muted ? 'speakerOff' : 'speaker'" /> <span>{{ t('c_personal.dev_speaker') }}</span></button>
            <button class="dcb" :class="{ off: st.mic.muted }" :aria-pressed="st.mic.muted" :disabled="busy" @click="act('mic_mute', !st.mic.muted)"><Glyph :name="st.mic.muted ? 'micOff' : 'mic'" /> <span>{{ st.mic.muted ? t('c_personal.dev_mic_off') : t('c_personal.dev_mic') }}</span></button>
            <button v-if="st.camera.present" class="dcb" :class="{ off: !st.camera.enabled }" :aria-pressed="!st.camera.enabled" :disabled="busy" @click="act('camera', !st.camera.enabled)"><Glyph :name="st.camera.enabled ? 'camera' : 'cameraOff'" /> <span>{{ st.camera.enabled ? t('c_personal.dev_cam') : t('c_personal.dev_cam_off') }}</span></button>
        </template>
        <span v-else class="dcv">{{ error }}</span>
    </div>
</template>

<style scoped>
.dc { display: inline-flex; align-items: center; gap: 0.3rem; margin-inline-end: 0.5rem; }
.dcb { display: inline-flex; align-items: center; justify-content: center; gap: 0.35rem; min-height: 3rem; min-width: 3rem; padding: 0.4rem 0.8rem; border-radius: 0.75rem; border: 1px solid var(--gov-border, currentColor); background: transparent; color: inherit; font-size: 1.05rem; cursor: pointer; white-space: nowrap; }
.dcb.off { background: var(--gov-primary, Highlight); color: var(--gov-primary-fg, HighlightText); }
.dcb:focus-visible { outline: 3px solid var(--gov-focus, Highlight); outline-offset: 1px; }
.dcv { min-width: 3.2rem; text-align: center; opacity: 0.85; }
</style>
