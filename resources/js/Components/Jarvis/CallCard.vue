<script setup>
/* The call, on every page: who, how long, and Answer, Hold, Mute me, End call. */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { wapi } from '@/lib/workspaceApi';

const { t } = useI18n();
const call = ref(null), since = ref(0), tick = ref(Date.now());
let timer = null, clock = null, alive = true;
const live = computed(() => call.value && ['in a call', 'on hold', 'ringing'].includes(call.value.state));
const length = computed(() => {
    const s = Math.max(0, Math.floor((tick.value - since.value) / 1000));
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
});
async function poll() {
    try {
        const c = await wapi('/svc/phone/status');
        const was = live.value;
        call.value = c;
        if (!was && live.value) since.value = Date.now();
    } catch { call.value = null; }
    if (alive) timer = setTimeout(poll, live.value ? 2000 : 5000);
}
const act = async a => { try { await wapi(`/svc/phone/${a}`, 'POST'); } catch { /* the next poll shows the real state */ } };
onMounted(() => { poll(); clock = setInterval(() => { tick.value = Date.now(); }, 1000); });
onBeforeUnmount(() => { alive = false; clearTimeout(timer); clearInterval(clock); });
</script>

<template>
    <section v-if="live" class="call" :aria-label="t('c_personal.call_card')">
        <strong>{{ call.peer || t('c_personal.call_unknown') }}</strong>
        <span>{{ call.held ? t('c_personal.call_held') : length }}</span>
        <button type="button" @click="act('answer')">{{ t('c_personal.call_answer') }}</button>
        <button type="button" @click="act(call.held ? 'resume' : 'hold')">{{ call.held ? t('c_personal.call_resume') : t('c_personal.call_hold') }}</button>
        <button type="button" :aria-pressed="call.muted" @click="act('mute')">{{ t('c_personal.call_mute') }}</button>
        <button type="button" class="end" @click="act('hangup')">{{ t('c_personal.call_end') }}</button>
    </section>
</template>

<style scoped>
.call { position: fixed; z-index: 92; inset-inline-start: calc(var(--shell-rail-w, 0rem) + 1.5rem); bottom: calc(var(--frame-foot-h, 0rem) + 2.5rem); display: flex; flex-wrap: wrap; align-items: center; gap: 0.6rem; padding: 0.8rem 1rem; max-width: 90vw;
    background: var(--gov-surface, Canvas); color: var(--gov-fg, CanvasText); border: 1px solid var(--gov-border-strong, currentColor); border-radius: 1rem; font-size: 1.15rem; box-shadow: var(--shadow-lg); }
.call button { min-height: 3rem; padding: 0.4rem 0.9rem; border-radius: 0.75rem; border: 1px solid var(--gov-border, currentColor); background: transparent; color: inherit; cursor: pointer; }
.call button:focus-visible { outline: 3px solid var(--gov-focus, Highlight); outline-offset: 2px; }
.call .end { background: var(--gov-danger); color: var(--gov-primary-fg); }
</style>
