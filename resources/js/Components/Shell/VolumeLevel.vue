<script setup>
/**
 * The volume keys of a remote change the sound of the box (scripts/ops/box_control.py). This line shows the
 * new level for a moment. On a phone or another computer the keys change that device, the box has no fresh
 * level, and nothing shows.
 */
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import { takeLevel } from '@/lib/boxVolume.js';

const { t } = useI18n({ useScope: 'global' });
const FRESH = 1.5; // seconds
const shown = ref(null);
let hide = null, look = null, asking = false;

async function read() {
    if (asking) return;
    asking = true;
    try {
        const r = await fetch('/api/box-control/level', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const j = r.ok ? await r.json() : null;
        if (j && j.age !== null && j.age <= FRESH) {
            shown.value = j;
            takeLevel(j);
            clearTimeout(hide);
            hide = setTimeout(() => { shown.value = null; }, 1800);
        }
    } catch { /* the sound changed all the same */ } finally { asking = false; }
}
function onKey(e) {
    if (!['AudioVolumeUp', 'AudioVolumeDown', 'AudioVolumeMute'].includes(e.key)) return;
    // The box writes the level a moment after the key.
    clearTimeout(look);
    look = setTimeout(read, 180);
    if (shown.value) read();
}
onMounted(() => window.addEventListener('keydown', onKey, true));
onBeforeUnmount(() => { window.removeEventListener('keydown', onKey, true); clearTimeout(hide); clearTimeout(look); });
</script>

<template>
    <div v-if="shown" class="vol-level" role="status" data-volume-level>
        <Icon :name="shown.mute ? 'mute' : 'volume'" />
        <progress :value="shown.mute ? 0 : shown.volume" max="100" :aria-label="t('c_personal.mdp_volume')"></progress>
        <span>{{ shown.mute ? t('c_personal.mdp_mute') : `${shown.volume} %` }}</span>
    </div>
</template>

<style scoped>
.vol-level { position: fixed; inset-block-start: 1.25rem; inset-inline: 0; margin-inline: auto; inline-size: min(18rem, 80vw); z-index: 10002; display: flex; align-items: center; gap: .75rem; padding: .6rem 1rem; border-radius: 2rem; background: color-mix(in oklch, var(--cc-black) 82%, transparent); color: var(--cc-white); font-variant-numeric: tabular-nums; pointer-events: none; }
.vol-level progress { flex: 1; min-inline-size: 0; block-size: .4rem; accent-color: var(--cc-gold-400); }
</style>
