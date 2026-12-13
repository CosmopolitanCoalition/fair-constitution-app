<script setup>
/**
 * CarShell: the frame of a screen paired with the car layout (W-0549). It replaces the usual
 * shell on that screen. It has one bar of large buttons: the short fixed set of pages, the
 * Navigation link out, and the voice button. The voice button is on every page.
 *
 * The voice button uses the speech service of the browser when the browser has one. The words go
 * to the same assistant as everywhere else (useAssistant), and the reply is shown and read aloud.
 * A browser with no speech service opens the assistant page, where a person can type. A room
 * voice satellite paired with the node works beside this screen in both cases.
 */
import { computed, watch, ref } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Player from '@/Components/Jarvis/Player.vue';
import { useAssistant } from '@/composables/useAssistant';

defineOptions({ inheritAttrs: false });
const { t } = useI18n();
const page = usePage();
const car = computed(() => page.props.car || { pages: [], navigation_url: '' });
const path = computed(() => page.url.split('?')[0]);
const on = href => path.value === href || path.value.startsWith(href + '/');
const GLYPH = { assistant: '✦', calls: '☎', messages: '✉', media: '▶' };
const navOut = computed(() => car.value.navigation_url || '');
const navIsWeb = computed(() => /^https?:/i.test(navOut.value));

const { thread, listening, speechSupported, send, startListening, stopListening } = useAssistant();
const heard = ref('');
const lastReply = computed(() => {
    const m = [...thread.value].reverse().find(x => x.role === 'assistant');
    return m ? (m.pending ? t('c_personal.dvs_car_thinking') : m.text) : '';
});
const showReply = ref(false);

function readAloud(text) {
    try {
        if (!text || !window.speechSynthesis) return;
        window.speechSynthesis.cancel();
        const u = new SpeechSynthesisUtterance(text);
        u.lang = document.documentElement.lang || 'en-US';
        window.speechSynthesis.speak(u);
    } catch { /* this browser does not read aloud */ }
}

function talk() {
    if (listening.value) { stopListening(); return; }
    if (!speechSupported.value) { if (path.value !== '/car') router.visit('/car'); return; }
    try { window.speechSynthesis?.cancel(); } catch { /* nothing was being read */ }
    heard.value = '';
    showReply.value = true;
    startListening(text => { heard.value = text; });
}
/* When the listening ends, what was heard goes to the assistant, and the reply is read aloud. */
watch(listening, async now => {
    const said = heard.value.trim();
    if (now || !said) return;
    heard.value = '';
    await send(said, { path: path.value });
    readAloud(lastReply.value);
});
</script>

<template>
    <div class="car">
        <a class="car-skip" href="#main">{{ t('c_personal.dvs_car_skip') }}</a>
        <main id="main" class="car-main">
            <Player />
            <slot />
        </main>

        <p v-if="showReply && (listening || heard || lastReply) && path !== '/car'" class="car-reply" role="status" @click="showReply = false">
            <template v-if="listening">{{ heard || t('c_personal.dvs_car_listening') }}</template>
            <template v-else>{{ lastReply }}</template>
        </p>

        <nav class="car-bar" :aria-label="t('c_personal.dvs_car_bar')">
            <Link v-for="p in car.pages" :key="p.id" :href="p.href" class="car-btn" :class="{ on: on(p.href) }" :aria-current="on(p.href) ? 'page' : undefined">
                <span class="car-glyph" aria-hidden="true">{{ GLYPH[p.id] || '•' }}</span>
                <span>{{ t(`c_personal.dvs_car_${p.id}`) }}</span>
            </Link>
            <a v-if="navOut" class="car-btn" :href="navOut" :target="navIsWeb ? '_blank' : undefined" rel="noopener noreferrer">
                <span class="car-glyph" aria-hidden="true">➤</span>
                <span>{{ t('c_personal.dvs_car_navigation') }}</span>
            </a>
            <button type="button" class="car-btn car-voice" :class="{ on: listening }" :aria-pressed="listening" @click="talk">
                <span class="car-glyph" aria-hidden="true">●</span>
                <span>{{ listening ? t('c_personal.dvs_car_voice_stop') : speechSupported ? t('c_personal.dvs_car_voice') : t('c_personal.dvs_car_voice_type') }}</span>
            </button>
        </nav>
    </div>
</template>

<style scoped>
.car { display: flex; flex-direction: column; block-size: 100vh; block-size: 100dvh; color: var(--gov-fg, CanvasText); background: var(--gov-bg, Canvas); }
.car-skip { position: absolute; inset-inline-start: -999rem; }
.car-skip:focus { position: static; padding: 1rem; font-size: 1.3rem; }
.car-main { flex: 1 1 auto; min-block-size: 0; overflow: auto; padding: 1rem 1.25rem; font-size: 1.2rem; }
/* Buttons and fields of the pages inside the frame get a larger touch target. */
.car-main :deep(button), .car-main :deep(.btn), .car-main :deep(input), .car-main :deep(select) { min-block-size: 3.5rem; font-size: 1.15rem; }
.car-reply { flex: 0 0 auto; margin: 0; padding: 0.75rem 1.25rem; max-block-size: 30vh; overflow: auto; font-size: 1.5rem; line-height: 1.35;
    border-block-start: 2px solid var(--gov-border, currentColor); background: var(--gov-surface, Canvas); }
.car-bar { flex: 0 0 auto; display: grid; grid-auto-flow: column; grid-auto-columns: 1fr; gap: 0.5rem; padding: 0.5rem;
    border-block-start: 2px solid var(--gov-border, currentColor); background: var(--gov-surface, Canvas); }
/* Large targets for a finger at arm's length: at least 5.5rem high. */
.car-btn { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 0.25rem; min-block-size: 5.5rem; padding: 0.5rem; font: inherit; font-size: 1.15rem; font-weight: 600;
    text-align: center; text-decoration: none; cursor: pointer; border-radius: 1rem; border: 2px solid var(--gov-border, currentColor); background: var(--gov-surface, Canvas); color: var(--gov-fg, CanvasText); }
.car-btn.on { border-color: var(--gov-border-strong, currentColor); background: var(--gov-primary, Highlight); color: var(--gov-primary-fg, HighlightText); }
.car-btn:focus-visible { outline: 4px solid var(--gov-focus, Highlight); outline-offset: 2px; }
.car-glyph { font-size: 1.8rem; line-height: 1; }
.car-voice { border-width: 3px; border-color: var(--gov-border-strong, currentColor); }
</style>
