<script setup>
/**
 * Device/Car: the home page of the car layout (W-0549). It is the assistant page: the last words
 * of the talk in large type, a few ready questions as large buttons, and a field to type in.
 * The bar with the pages and the voice button comes from CarShell.
 */
import { computed, ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import CarShell from '@/Layouts/CarShell.vue';
import Btn from '@/Components/Ui/Btn.vue';
import { useAssistant } from '@/composables/useAssistant';
import { GLANCE_CARDS, glanceLine } from '@/lib/carGlance.js';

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
const ASKS = ['today', 'tasks', 'mail'];

async function ask(words) {
    const said = (words || '').trim();
    if (!said || busy.value) return;
    busy.value = true;
    text.value = '';
    try { await send(said, { path: '/car' }); } finally { busy.value = false; }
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

        <ul v-if="recent.length" class="carhome-talk" aria-live="polite">
            <li v-for="m in recent" :key="m.id" :class="m.role === 'user' ? 'me' : 'it'">
                <span class="who">{{ m.role === 'user' ? t('c_personal.dvs_car_you') : t('c_personal.dvs_car_assistant') }}</span>
                {{ m.pending ? t('c_personal.dvs_car_thinking') : m.text }}
            </li>
        </ul>
        <p v-else class="carhome-lead">{{ listening ? t('c_personal.dvs_car_listening') : t('c_personal.dvs_car_lead') }}</p>

        <div class="carhome-asks">
            <button v-for="a in ASKS" :key="a" type="button" class="carhome-big" :disabled="busy" @click="ask(t(`c_personal.dvs_car_ask_${a}`))">{{ t(`c_personal.dvs_car_ask_${a}`) }}</button>
        </div>

        <form class="carhome-form" @submit.prevent="ask(text)">
            <label class="carhome-label" for="carhome-text">{{ t('c_personal.dvs_car_type') }}</label>
            <div class="carhome-row">
                <input id="carhome-text" v-model="text" type="text" maxlength="500" autocomplete="off">
                <button class="carhome-big" :disabled="busy || !text.trim()">{{ t('c_personal.dvs_car_send') }}</button>
            </div>
        </form>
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
.carhome-card-btn { min-block-size: 4rem; padding-inline: 1.25rem; font-size: 1.2rem; align-items: center; justify-content: center; }
.carhome-asks { display: grid; grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr)); gap: 0.75rem; }
.carhome-big { min-block-size: 5rem; padding: 0.5rem 1.25rem; font: inherit; font-size: 1.3rem; font-weight: 600; cursor: pointer; border-radius: 1rem;
    border: 2px solid var(--gov-border-strong, currentColor); background: var(--gov-surface, Canvas); color: var(--gov-fg, CanvasText); }
.carhome-big:disabled { opacity: 0.6; cursor: default; }
.carhome-big:focus-visible, .carhome-row input:focus-visible { outline: 4px solid var(--gov-focus, Highlight); outline-offset: 2px; }
.carhome-label { display: block; font-size: 1.1rem; margin-block-end: 0.4rem; }
.carhome-row { display: flex; gap: 0.75rem; }
.carhome-row input { flex: 1 1 auto; min-inline-size: 0; min-block-size: 5rem; padding-inline: 1rem; font: inherit; font-size: 1.4rem; border-radius: 1rem; border: 2px solid var(--gov-border, currentColor); }
</style>
