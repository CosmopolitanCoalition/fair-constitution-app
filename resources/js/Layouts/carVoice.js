/**
 * The voice button of the car bar (W-0549).
 *
 * The button uses the speech service of the browser when the browser has one. The words go
 * to the same assistant as everywhere else (useAssistant), and the reply is shown and read
 * aloud. A browser with no speech service opens the assistant page of the car layout, where
 * a person can type. A room voice satellite paired with the node works beside this screen in
 * both cases.
 */
import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { useAssistant } from '@/composables/useAssistant';
// Lane voice-join: the reply is confirmed the way the node says (a sound, a sentence or both).
import { carApproval, confirmCarReply, lastAssistant } from '@/lib/carReply.js';
import { confirmPlan } from '@/lib/voiceSounds.js';
import { loadGlance, sayGlance, spokenGlance } from '@/lib/carGlance.js';
import { i18n } from '@/i18n/index.js';
import { useCarMotion } from '@/lib/carMotion.js';

/* The words of a glance card, from the catalogue of the language of the screens. */
const glanceWords = (key, values, count) => (count === undefined ? i18n.global.t(key, values ?? {}) : i18n.global.t(key, values ?? {}, count));

/**
 * @param {import('vue').ComputedRef<string>} path  the address of the page, with no query
 * @param {() => string} thinking  the words shown while the assistant works
 */
export function useCarVoice(path, thinking) {
    const { thread, listening, speechSupported, send, startListening, stopListening } = useAssistant();
    const { moving } = useCarMotion();
    const heard = ref('');
    const showReply = ref(false);
    const lastReply = computed(() => {
        const m = [...thread.value].reverse().find((x) => x.role === 'assistant');
        return m ? (m.pending ? thinking() : m.text) : '';
    });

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
        startListening((text) => { heard.value = text; });
    }

    /* When the listening ends, what was heard goes to the assistant. Lane voice-join: the reply plays its
       sound and is read aloud only when the node says so (lib/carReply.js). */
    watch(listening, async (now) => {
        const said = heard.value.trim();
        if (now || !said) return;
        heard.value = '';
        // Work row W-0926: a glance card asked for by voice is read from the node and said. It is not a turn of the assistant.
        const card = spokenGlance(said, glanceWords);
        if (card && await sayGlance(card, { load: () => loadGlance(), t: glanceWords, say: readAloud, locale: document.documentElement.lang || 'en' })) return;
        await send(said, { path: path.value });
        // Work row W-0925: while the car moves every reply is read aloud, also one the node would only show.
        if (moving.value && !confirmPlan(lastAssistant(thread.value) ?? {}).text) readAloud(lastReply.value);
        await confirmCarReply(thread.value, readAloud);
        // Work row W-0917: a card of normal risk waits for a spoken yes or no. The car listens once more, inside the window.
        if (carApproval(thread.value) === 'voice' && speechSupported.value) listenForAnswer();
    });

    /* The answer to a card: the car listens again after the question is read, so the driver says yes or no without a press. */
    function listenForAnswer() {
        const start = () => { if (!listening.value) { heard.value = ''; showReply.value = true; startListening((text) => { heard.value = text; }); } };
        try {
            const synth = window.speechSynthesis;
            if (synth?.speaking) {
                const wait = () => (synth.speaking ? setTimeout(wait, 250) : start());
                setTimeout(wait, 250);
                return;
            }
        } catch { /* this browser does not read aloud */ }
        start();
    }

    return { listening, speechSupported, heard, lastReply, showReply, talk };
}
