<script setup>
/**
 * Work row W-1119: the short choice before a screen share: this app, or another screen or window,
 * with the sound of the computer as an option. The browser then opens its own picker. While a share
 * is on, the same choice changes what is shared, and the share does not stop.
 *
 * It stands in the floating part of the shell, or in the small window on top when the call is there.
 */
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import { useCall } from '@/lib/callSession.js';
import { trapFocus } from '@/lib/focusTrap.js';
import { canShareScreen, closeShare, shareChoice, shareOptions } from '@/lib/screenShare.js';

const { t } = useI18n();
const call = useCall();
const v = call.voice;
const box = ref(null);
const can = canShareScreen();
const sharing = computed(() => v.screenShareEnabled.value);
const connected = computed(() => !!call.session.value && v.connectionState.value === 'connected');
let before = null;

onMounted(() => {
    before = box.value?.ownerDocument?.activeElement ?? null;
    nextTick(() => box.value?.querySelector('input, button')?.focus());
});
// The call ended while the choice was open.
watch(() => call.session.value, (now) => { if (!now) closeShare(); });

function close() {
    closeShare();
    before?.focus?.();
}
/** Straight from the press: a browser opens its picker only then. */
function go() {
    const options = shareOptions(shareChoice);
    close();
    call.clearShareLost();
    if (sharing.value) void v.switchScreenShare(options);
    else void v.toggleScreenShare(options);
}
function stop() {
    close();
    void v.toggleScreenShare();
}
</script>

<template>
    <form ref="box" class="share-choice" role="dialog" aria-modal="true" aria-labelledby="share-choice-title"
        @submit.prevent="go" @keydown="trapFocus($event, box)" @keydown.esc.stop.prevent="close">
        <h2 id="share-choice-title" class="share-choice__title">{{ sharing ? t('c_dock.share_change') : t('c_dock.share_title') }}</h2>
        <p v-if="!connected" class="share-choice__note" role="status">{{ t('c_dock.share_no_call') }}</p>
        <p v-else-if="!can" class="share-choice__note" role="status">{{ t('c_dock.share_cannot') }}</p>
        <template v-else>
            <fieldset class="share-choice__set">
                <legend class="sr-only">{{ t('c_dock.share_what') }}</legend>
                <label class="share-choice__row"><input v-model="shareChoice.source" type="radio" name="share-source" value="other" /> {{ t('c_dock.share_other') }}</label>
                <label class="share-choice__row"><input v-model="shareChoice.source" type="radio" name="share-source" value="app" /> {{ t('c_dock.share_app') }}</label>
            </fieldset>
            <label v-if="shareChoice.source === 'other'" class="share-choice__row"><input v-model="shareChoice.sound" type="checkbox" /> {{ t('c_dock.share_sound') }}</label>
            <p class="share-choice__note">{{ shareChoice.source === 'app' ? t('c_dock.share_app_note') : shareChoice.sound ? t('c_dock.share_sound_note') : t('c_dock.share_other_note') }}</p>
        </template>
        <div class="share-choice__acts">
            <Btn v-if="connected && can" type="submit" variant="primary" size="sm" :disabled="v.mediaPending.value.screen">{{ t('c_dock.share_go') }}</Btn>
            <Btn v-if="sharing" variant="danger" size="sm" @click="stop">{{ t('c_dock.stop_share') }}</Btn>
            <Btn variant="ghost" size="sm" @click="close">{{ t('c_dock.share_cancel') }}</Btn>
        </div>
    </form>
</template>

<style scoped>
.share-choice { display: grid; gap: 0.6rem; background: var(--gov-surface); color: var(--gov-fg); border: 1px solid var(--gov-border); border-radius: 0.75rem;
    box-shadow: var(--shadow-lg); padding: 0.85rem; inline-size: min(24rem, calc(100vw - 1.5rem)); max-inline-size: 100%; }
.share-choice__title { margin: 0; font-size: 1.05rem; }
.share-choice__set { border: 0; margin: 0; padding: 0; display: grid; gap: 0.25rem; }
.share-choice__row { display: flex; align-items: center; gap: 0.5rem; min-block-size: 2.75rem; }
.share-choice__note { margin: 0; font-size: 0.85rem; color: var(--gov-text-muted); }
.share-choice__acts { display: flex; flex-wrap: wrap; gap: 0.5rem; }
</style>
