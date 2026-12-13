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

/**
 * @param {import('vue').ComputedRef<string>} path  the address of the page, with no query
 * @param {() => string} thinking  the words shown while the assistant works
 */
export function useCarVoice(path, thinking) {
    const { thread, listening, speechSupported, send, startListening, stopListening } = useAssistant();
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

    /* When the listening ends, what was heard goes to the assistant, and the reply is read aloud. */
    watch(listening, async (now) => {
        const said = heard.value.trim();
        if (now || !said) return;
        heard.value = '';
        await send(said, { path: path.value });
        readAloud(lastReply.value);
    });

    return { listening, speechSupported, heard, lastReply, showReply, talk };
}
