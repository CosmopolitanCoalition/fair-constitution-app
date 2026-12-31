<script setup>
/**
 * The corner of a box screen, as in the corner of a desktop: the microphone, the sound, the network and the time.
 * It opens a small panel with the controls. The helper of the box does the work (scripts/ops/box_control.py).
 * Only the browser on the box itself gets it: nobody opens the microphone of a room from another place.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import { boxVolume, loadBoxVolume, setBoxVolume } from '@/lib/boxVolume.js';
import { csrfFetch } from '@/lib/csrf';
import { clockStyle } from '@/lib/timeStyle.js';

const { t, locale } = useI18n();
const st = ref(null), open = ref(false), busy = ref(false), failed = ref(false), now = ref(new Date());
let clock = null, look = null, gone = false;
const wait = ms => new Promise(r => setTimeout(r, ms));

async function read(fresh = false) {
    try {
        const r = await fetch(`/api/box-control/corner${fresh ? '?fresh=1' : ''}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.status === 401 || r.status === 403) { gone = true; st.value = null; return null; }
        if (r.ok) st.value = await r.json();
    } catch { /* the next look asks again */ }
    return st.value;
}
/* The box looks again and answers within a second or two. */
async function refresh() {
    if (gone) return;
    const before = (await read(true))?.at ?? 0;
    for (let n = 0; n < 6 && !gone; n++) { await wait(500); if ((await read())?.at !== before) return; }
}
async function setMic(mute) {
    if (busy.value) return;
    busy.value = true; failed.value = false;
    try {
        const r = await csrfFetch('/api/box-control/mic', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ mute }) });
        for (let n = 0; r.ok && n < 8 && st.value?.mic?.muted !== mute; n++) { await wait(400); await read(); }
        failed.value = st.value?.mic?.muted !== mute;
    } catch { failed.value = true; } finally { busy.value = false; }
}
function onOpen(e) { open.value = e.target.open; if (open.value) { loadBoxVolume(); refresh(); } }
onMounted(() => {
    loadBoxVolume(); refresh();
    clock = setInterval(() => { now.value = new Date(); }, 5000);
    look = setInterval(() => { if (!document.hidden) refresh(); }, 60000);
});
onBeforeUnmount(() => { gone = true; clearInterval(clock); clearInterval(look); });

const time = computed(() => now.value.toLocaleTimeString(locale.value, { hour: 'numeric', minute: '2-digit' }));
// In the ISO form the date stands before the time in the corner itself: 2026-12-31 14:05.
const line = computed(() => (clockStyle.value === 'iso' ? now.value.toLocaleString(locale.value, { dateStyle: 'short', timeStyle: 'short' }) : time.value));
const date = computed(() => now.value.toLocaleDateString(locale.value, { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' }));
const mic = computed(() => st.value?.mic ?? null);
const net = computed(() => st.value?.network ?? null);
const netIcon = computed(() => (net.value?.kind === 'wifi' ? 'wifi' : net.value?.kind === 'cable' ? 'cable' : 'offline'));
const netText = computed(() => (net.value?.kind === 'wifi' ? t('c_loading.sc_wifi') : net.value?.kind === 'cable' ? t('c_loading.sc_cable') : t('c_loading.sc_offline')));
const quiet = computed(() => boxVolume.mute || boxVolume.volume === 0);
</script>

<template>
    <details class="popover sc" data-status-corner @toggle="onOpen">
        <summary class="sc-sum" :aria-label="t('c_loading.sc_title')" :title="t('c_loading.sc_title')">
            <Icon v-if="mic" :name="mic.muted ? 'mic-off' : 'mic'" size="sm" :class="{ off: mic.muted }" />
            <Icon v-if="boxVolume.on" :name="quiet ? 'mute' : 'volume'" size="sm" />
            <Icon v-if="net" :name="netIcon" size="sm" />
            <Icon v-if="st?.battery" name="battery" size="sm" />
            <span class="sc-time">{{ line }}</span>
        </summary>
        <div class="popover-panel sc-panel">
            <p class="sc-now"><b>{{ time }}</b><span>{{ date }}</span></p>
            <button v-if="mic" type="button" class="sc-row" :class="{ off: mic.muted }" :aria-pressed="mic.muted" :disabled="busy" @click="setMic(!mic.muted)">
                <Icon :name="mic.muted ? 'mic-off' : 'mic'" />
                <span><b>{{ mic.muted ? t('c_loading.sc_mic_off') : t('c_loading.sc_mic_on') }}</b><small>{{ mic.muted ? t('c_loading.sc_mic_open') : t('c_loading.sc_mic_mute') }}</small></span>
            </button>
            <p v-else-if="st" class="sc-row"><Icon name="mic-off" /><span>{{ t('c_loading.sc_mic_none') }}</span></p>
            <p v-if="failed" role="alert">{{ t('c_loading.sc_failed') }}</p>
            <div v-if="boxVolume.on" class="sc-row">
                <button type="button" class="sc-mute" :aria-pressed="boxVolume.mute" :aria-label="t('c_loading.sc_sound_mute')" :title="t('c_loading.sc_sound_mute')" @click="setBoxVolume(boxVolume.volume, !boxVolume.mute)"><Icon :name="quiet ? 'mute' : 'volume'" /></button>
                <input type="range" min="0" max="100" step="5" :value="boxVolume.mute ? 0 : boxVolume.volume" :aria-label="t('c_loading.sc_volume')" @input="setBoxVolume(Number($event.target.value), false)">
                <span class="sc-n">{{ boxVolume.mute ? 0 : boxVolume.volume }}</span>
            </div>
            <p v-if="net" class="sc-row"><Icon :name="netIcon" /><span><b>{{ netText }}</b><small v-if="net.name || net.address">{{ [net.name, net.signal === null ? '' : `${net.signal} %`, net.address].filter(Boolean).join(' · ') }}</small></span></p>
            <p v-if="st?.battery" class="sc-row"><Icon name="battery" /><span><b>{{ t('c_loading.sc_battery', { n: st.battery.percent }) }}</b><small v-if="st.battery.charging">{{ t('c_loading.sc_charging') }}</small></span></p>
            <a href="/settings/box-sound" class="btn btn--ghost btn--sm">{{ t('c_loading.sc_more') }}</a>
        </div>
    </details>
</template>

<style scoped>
.sc-sum { display: inline-flex; align-items: center; gap: .5rem; min-block-size: 2.75rem; padding-inline: .8rem; border: 1px solid var(--gov-border-strong); border-radius: var(--radius-full); color: var(--gov-fg); cursor: pointer; list-style: none; white-space: nowrap; }
.sc-sum::-webkit-details-marker { display: none; }
.sc-sum:focus-visible { outline: 3px solid var(--gov-focus); outline-offset: 2px; }
.sc-time { font-variant-numeric: tabular-nums; font-weight: 600; }
.sc-sum .off { color: var(--status-danger-fg); }
.sc-panel { inset-inline-end: 0; inset-inline-start: auto; inline-size: min(21rem, 90vw); display: grid; gap: .5rem; }
.sc-panel p { margin: 0; }
.sc-now { display: grid; padding-block-end: .25rem; }
.sc-now b { font-size: 1.75rem; line-height: 1.2; font-variant-numeric: tabular-nums; }
.sc-row { display: flex; align-items: center; gap: .8rem; min-block-size: 3.25rem; padding: .4rem .8rem; border: 1px solid var(--gov-border); border-radius: .9rem; background: transparent; color: inherit; font: inherit; text-align: start; }
button.sc-row { cursor: pointer; }
.sc-row.off { border-color: var(--status-danger); }
.sc-row.off :deep(.icon) { color: var(--status-danger-fg); }
.sc-row span { min-inline-size: 0; }
.sc-row b, .sc-row small { display: block; overflow-wrap: anywhere; }
.sc-row small { color: var(--gov-fg-muted); }
.sc-row input { flex: 1; min-inline-size: 0; accent-color: var(--gov-gold); }
.sc-row .sc-n { min-inline-size: 2rem; text-align: end; font-variant-numeric: tabular-nums; }
.sc-mute { display: grid; place-items: center; min-block-size: 2.5rem; min-inline-size: 2.5rem; margin-inline-start: -.5rem; border: 0; border-radius: 50%; background: transparent; color: inherit; cursor: pointer; }
.sc-row:focus-visible, .sc-mute:focus-visible, .sc-row input:focus-visible { outline: 3px solid var(--gov-focus); outline-offset: 2px; }
</style>
