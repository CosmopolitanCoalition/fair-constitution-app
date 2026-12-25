<script setup>
/**
 * Device/Car: the home page of the car layout (W-0549). It is the assistant page: the last words
 * of the talk in large type, a few ready questions as large buttons, and a field to type in.
 * The bar with the pages and the voice button comes from CarShell.
 *
 * Work row W-0925, the driving rule: while the car moves the typing field is not shown. A large
 * Talk button takes its place and the replies are read aloud. Parked brings the field back. On a
 * development box the node can turn on a speed simulator; its two buttons are shown here.
 */
import { computed, ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import CarShell from '@/Layouts/CarShell.vue';
import Btn from '@/Components/Ui/Btn.vue';
import { useAssistant } from '@/composables/useAssistant';
import { GLANCE_CARDS, glanceLine } from '@/lib/carGlance.js';
import { lastAssistant } from '@/lib/carReply.js';
import { pressTalk, readAloud, simulateSpeed, useCarMotion } from '@/lib/carMotion.js';

defineOptions({ layout: CarShell });
const props = defineProps({ car: Object, on_car_screen: Boolean, glance: { type: Object, default: null } });
const { t, locale } = useI18n();
/* Work row W-0926: the glance cards. Each card shows its words in large type, and Read says the same words. */
const TITLES = { event: 'c_personal.cgl_event_title', unread: 'c_personal.cgl_unread_title', deadline: 'c_personal.cgl_deadline_title' };
const READS = { event: 'c_personal.cgl_event_read', unread: 'c_personal.cgl_unread_read', deadline: 'c_personal.cgl_deadline_read' };
const cards = computed(() => (props.glance ? GLANCE_CARDS.map(id => ({ id, text: glanceLine(id, props.glance, t, { locale: locale.value }) })) : []));
const navUrl = computed(() => props.glance?.event?.navigation_url || '');
function read(text) {
    try {
        if (!text || !window.speechSynthesis) return;
        window.speechSynthesis.cancel();
        const u = new SpeechSynthesisUtterance(text);
        u.lang = document.documentElement.lang || 'en-US';
        window.speechSynthesis.speak(u);
    } catch { /* this browser does not read aloud */ }
}
const { thread, listening, send } = useAssistant();
const text = ref('');
const busy = ref(false);
const recent = computed(() => thread.value.slice(-4));
/* The newest reply of the assistant that is ready, or empty text. */
const lastReply = computed(() => { const m = lastAssistant(thread.value); return m && !m.pending ? m.text || '' : ''; });
const readLast = () => readAloud(lastReply.value);
const ASKS = ['today', 'tasks', 'mail'];
const { moving } = useCarMotion();
const simulated = computed(() => props.car?.motion?.source === 'simulated');
/* The simulator says a speed well above the limit, or zero. */
const simulate = (go) => simulateSpeed(go ? Math.max(10, Number(props.car?.motion?.moving_mps) || 0) * 2 : 0);

async function ask(words) {
    const said = (words || '').trim();
    if (!said || busy.value) return;
    busy.value = true;
    text.value = '';
    try {
        await send(said, { path: '/car' });
        // While the car moves the reply is not on the screen, so it is read aloud.
        if (moving.value) readLast();
    } finally { busy.value = false; }
}
</script>

<template>
    <Head :title="t('c_personal.dvs_car_title')" />
    <div class="carhome">
        <h1>{{ t('c_personal.dvs_car_title') }}</h1>
        <p v-if="!on_car_screen" class="carhome-note">{{ t('c_personal.dvs_car_preview') }}</p>

        <section v-if="cards.length" class="carhome-glance" :aria-label="t('c_personal.cgl_label')">
            <article v-for="c in cards" :key="c.id" class="carhome-card" :data-glance="c.id">
                <h2>{{ t(TITLES[c.id]) }}</h2>
                <p class="carhome-card-text">{{ c.text }}</p>
                <div class="carhome-card-acts">
                    <Btn class="carhome-card-btn" variant="secondary" @click="read(c.text)">{{ t(READS[c.id]) }}</Btn>
                    <a v-if="c.id === 'event' && navUrl" class="btn btn--primary carhome-card-btn" :href="navUrl" :target="/^https?:/i.test(navUrl) ? '_blank' : undefined" rel="noopener noreferrer">{{ t('c_personal.cgl_event_go') }}</a>
                </div>
            </article>
        </section>

        <!-- W-0925: a reply can hold the text of a message. While the car moves it is heard, not shown. -->
        <div v-if="moving && lastReply" class="carhome-card-acts" data-car-reply-voice>
            <Btn class="carhome-card-btn" variant="secondary" @click="readLast">{{ t('c_personal.drv_read_one') }}</Btn>
        </div>
        <ul v-else-if="recent.length && !moving" class="carhome-talk" aria-live="polite">
            <li v-for="m in recent" :key="m.id" :class="m.role === 'user' ? 'me' : 'it'">
                <span class="who">{{ m.role === 'user' ? t('c_personal.dvs_car_you') : t('c_personal.dvs_car_assistant') }}</span>
                {{ m.pending ? t('c_personal.dvs_car_thinking') : m.text }}
            </li>
        </ul>
        <p v-else class="carhome-lead">{{ listening ? t('c_personal.dvs_car_listening') : t('c_personal.dvs_car_lead') }}</p>

        <div class="carhome-asks">
            <button v-for="a in ASKS" :key="a" type="button" class="carhome-big" :disabled="busy" @click="ask(t(`c_personal.dvs_car_ask_${a}`))">{{ t(`c_personal.dvs_car_ask_${a}`) }}</button>
        </div>

        <!-- W-0925: while the car moves, voice takes the place of the typing field. -->
        <div v-if="moving" class="carhome-moving" data-car-moving-voice>
            <p class="carhome-lead" role="status">{{ t('c_personal.drv_moving_note') }}</p>
            <Btn class="carhome-card-btn carhome-talk-btn" variant="primary" @click="pressTalk">{{ t('c_personal.dvs_car_voice') }}</Btn>
        </div>
        <form v-else class="carhome-form" @submit.prevent="ask(text)">
            <label class="carhome-label" for="carhome-text">{{ t('c_personal.dvs_car_type') }}</label>
            <div class="carhome-row">
                <input id="carhome-text" v-model="text" type="text" maxlength="500" autocomplete="off">
                <button class="carhome-big" :disabled="busy || !text.trim()">{{ t('c_personal.dvs_car_send') }}</button>
            </div>
        </form>

        <section v-if="simulated" class="carhome-sim" data-car-sim :aria-label="t('c_personal.drv_sim_h')">
            <h2>{{ t('c_personal.drv_sim_h') }}</h2>
            <p role="status">{{ moving ? t('c_personal.drv_sim_state_moving') : t('c_personal.drv_sim_state_parked') }} {{ t('c_personal.drv_sim_hold', { n: car?.motion?.parked_after_s ?? 0 }) }}</p>
            <div class="carhome-card-acts">
                <Btn class="carhome-card-btn" variant="secondary" data-sim="moving" @click="simulate(true)">{{ t('c_personal.drv_sim_moving') }}</Btn>
                <Btn class="carhome-card-btn" variant="secondary" data-sim="parked" @click="simulate(false)">{{ t('c_personal.drv_sim_parked') }}</Btn>
            </div>
        </section>
    </div>
</template>

<style scoped>
.carhome { max-inline-size: 70rem; margin-inline: auto; display: flex; flex-direction: column; gap: 1rem; }
.carhome h1 { margin: 0; font-size: clamp(1.6rem, 3vw, 2.4rem); }
.carhome-note { margin: 0; opacity: 0.85; }
.carhome-lead { margin: 0; font-size: clamp(1.4rem, 3vw, 2.2rem); }
.carhome-talk { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 0.75rem; }
.carhome-talk li { padding: 0.75rem 1rem; font-size: clamp(1.3rem, 2.6vw, 2rem); line-height: 1.35; border-radius: 1rem; border: 2px solid var(--gov-border, currentColor); background: var(--gov-surface, Canvas); }
.carhome-talk li.me { opacity: 0.85; }
.carhome-talk .who { display: block; font-size: 0.6em; font-weight: 700; }
.carhome-glance { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 16rem), 1fr)); gap: 0.75rem; }
.carhome-card { display: flex; flex-direction: column; gap: 0.5rem; padding: 1rem 1.25rem; border-radius: 1rem; border: 2px solid var(--gov-border-strong, currentColor); background: var(--gov-surface, Canvas); }
.carhome-card h2 { margin: 0; font-size: 1.1rem; font-weight: 700; }
.carhome-card-text { margin: 0; flex: 1 1 auto; font-size: clamp(1.4rem, 2.6vw, 2rem); line-height: 1.3; overflow-wrap: anywhere; }
.carhome-card-acts { display: flex; flex-wrap: wrap; gap: 0.5rem; }
.carhome-card-btn { max-inline-size: 100%; overflow-wrap: anywhere; min-block-size: 4rem; padding-inline: 1.25rem; font-size: 1.2rem; align-items: center; justify-content: center; }
.carhome-asks { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr)); gap: 0.75rem; }
.carhome-big { min-inline-size: 0; overflow-wrap: break-word; min-block-size: 5rem; padding: 0.5rem 1.25rem; font: inherit; font-size: 1.3rem; font-weight: 600; cursor: pointer; border-radius: 1rem;
    border: 2px solid var(--gov-border-strong, currentColor); background: var(--gov-surface, Canvas); color: var(--gov-fg, CanvasText); }
.carhome-big:disabled { opacity: 0.6; cursor: default; }
.carhome-big:focus-visible, .carhome-row input:focus-visible { outline: 4px solid var(--gov-focus, Highlight); outline-offset: 2px; }
.carhome-moving { display: flex; flex-direction: column; gap: 0.75rem; }
.carhome-talk-btn { min-block-size: 7rem; font-size: 1.8rem; }
.carhome-sim { padding: 1rem 1.25rem; border-radius: 1rem; border: 2px dashed var(--gov-border-strong, currentColor); }
.carhome-sim h2 { margin: 0 0 0.5rem; font-size: 1.1rem; }
.carhome-label { display: block; font-size: 1.1rem; margin-block-end: 0.4rem; }
.carhome-row { display: flex; gap: 0.75rem; }
.carhome-row input { flex: 1 1 auto; min-inline-size: 0; min-block-size: 5rem; padding-inline: 1rem; font: inherit; font-size: 1.4rem; border-radius: 1rem; border: 2px solid var(--gov-border, currentColor); }
</style>
