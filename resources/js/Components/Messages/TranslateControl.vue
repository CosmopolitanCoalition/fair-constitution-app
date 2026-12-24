<script setup>
/**
 * Lane translate-button (W-0694). The translate control under one message.
 *
 * It shows only when the message is in a language other than the reader's. Pressing Translate
 * asks the server, which reads the message itself, checks that the reader may read it, and picks
 * an engine under the privacy rule. The translation shows under the message with a "machine
 * translated" mark; "Show original" hides it again. The reader can choose to always translate
 * this language in this conversation. A reader who chose "translate all incoming text" under
 * Connections gets every such message translated; the original stays one press away.
 *
 * An end-to-end encrypted message is never sent to the server. It is translated in this browser
 * when the browser has a translation engine of its own, and the control is not shown otherwise.
 * The translated text is shown as plain text, never as markup.
 */
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import { baseLanguage, detectLanguage, languageName, shouldOffer } from '@/lib/messageLanguage.js';
import { browserCanTranslate, setAlways, translateInBrowser, translateOnServer, translateStatus } from '@/lib/messageTranslate.js';

const props = defineProps({
    kind: { type: String, required: true }, // dm | room
    source: { type: String, default: null }, // the conversation id or the Matrix room id
    message: { type: String, required: true }, // the message id or the Matrix event id
    text: { type: String, default: '' },
    e2ee: { type: Boolean, default: false },
});
const { t, locale } = useI18n();

const status = translateStatus(props.kind, props.source);
const detected = computed(() => detectLanguage(props.text));
const reader = computed(() => baseLanguage(status.target) || baseLanguage(locale.value) || 'en');
const offered = computed(() => status.loaded && !status.failed && shouldOffer(detected.value, reader.value));
const encrypted = computed(() => props.e2ee || Boolean(status.e2ee));
const browserOk = ref(false);
const usable = computed(() => (encrypted.value ? browserOk.value : Boolean(status.available)));
const name = computed(() => languageName(detected.value, reader.value));
// Work row W-1020: the reader's one choice to have all incoming text translated (set under Connections).
const all = computed(() => status.all === true);
const always = computed(() => all.value || (Array.isArray(status.always) && status.always.includes(detected.value)));

const shown = ref(false);
const translated = ref('');
const engine = ref('');
const busy = ref(false);
const error = ref('');

const engineLabel = computed(() => ({
    node: t('c_personal.trb_engine_node'),
    own_key: t('c_personal.trb_engine_own'),
    self_hosted: t('c_personal.trb_engine_local'),
    browser: t('c_personal.trb_engine_browser'),
}[engine.value] || ''));
// The sentence when this reader cannot translate here. An encrypted message shows nothing instead.
const unavailable = computed(() => (status.private ? t('c_personal.trb_private_none') : t('c_personal.trb_public_none')));

async function go() {
    if (translated.value) { shown.value = true; return; }
    busy.value = true;
    error.value = '';
    try {
        if (encrypted.value) {
            translated.value = await translateInBrowser(props.text, detected.value, reader.value);
            engine.value = 'browser';
        } else {
            const out = await translateOnServer(props.kind, props.source, props.message, reader.value);
            translated.value = out.text;
            engine.value = out.engine;
        }
        shown.value = true;
    } catch (e) {
        error.value = e?.message || t('c_personal.trb_failed');
    } finally {
        busy.value = false;
    }
}

async function toggleAlways(event) {
    const on = Boolean(event.target.checked);
    error.value = '';
    try {
        await setAlways(props.kind, props.source, detected.value, on);
        if (on && !shown.value) go();
    } catch (e) {
        event.target.checked = !on;
        error.value = e?.message || t('c_personal.trb_failed');
    }
}

// The status loads after mount: an encrypted conversation may be known only then. Ask the browser
// engine whenever the encryption, the language or the reader's language becomes known.
watch(() => [encrypted.value, detected.value, reader.value], async ([enc, from, to]) => {
    browserOk.value = enc && from ? await browserCanTranslate(from, to) : false;
}, { immediate: true });
watch(() => [offered.value, usable.value, always.value], ([o, u, a]) => {
    if (o && u && a && !shown.value && !busy.value && !error.value) go();
}, { immediate: true });
</script>

<template>
    <div v-if="offered && (usable || !encrypted)" class="trb">
        <template v-if="usable">
            <div class="trb-row">
                <Btn v-if="!shown" variant="ghost" size="sm" :disabled="busy" @click="go">{{ busy ? t('c_personal.trb_working') : t('c_personal.trb_translate', { language: name }) }}</Btn>
                <Btn v-else variant="ghost" size="sm" @click="shown = false">{{ t('c_personal.trb_show_original') }}</Btn>
                <label v-if="!all" class="trb-always"><input type="checkbox" :checked="always" @change="toggleAlways"> {{ t('c_personal.trb_always', { language: name }) }}</label>
                <a v-else href="/connections#cns-transcript-services" class="muted trb-mark">{{ t('c_transcript.svc_incoming_on') }}</a>
            </div>
            <div v-if="shown && translated" class="trb-out">
                <p :lang="reader" style="white-space: pre-wrap; overflow-wrap: anywhere">{{ translated }}</p>
                <p class="muted trb-mark">{{ t('c_personal.trb_machine') }}<template v-if="engineLabel"> ({{ engineLabel }})</template></p>
            </div>
            <p v-if="error" class="trb-error" role="alert">{{ error }}</p>
        </template>
        <p v-else class="muted trb-mark">{{ unavailable }}</p>
    </div>
</template>

<style scoped>
.trb { margin-top: .25rem; font-size: .875rem; }
.trb-row { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; }
.trb-always { display: inline-flex; gap: .25rem; align-items: center; }
.trb-out { margin-top: .25rem; padding-inline-start: .5rem; border-inline-start: 2px solid currentColor; }
.trb-mark { font-size: .8125rem; }
.trb-error { color: var(--danger); }
</style>
