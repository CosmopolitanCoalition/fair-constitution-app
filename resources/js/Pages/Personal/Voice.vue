<script setup>
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import { parseTs, wapi } from '@/lib/workspaceApi';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue'; // lane GF11: the box guide of this page
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import MicCheck from '@/Components/Ui/MicCheck.vue'; // lane P1: the one microphone check (also the guest join page and the voice guide)

const { t, locale } = useI18n();
const busy = ref(false), error = ref(''), notice = ref('');
const prefs = ref({ short: false, read_aloud: true });
const runs = ref([]);
async function load() {
    prefs.value = await wapi('/voice/settings');
    // Spoken turns are in the person's one conversation (W-0588). A box before that change has a voice conversation.
    const all = (await wapi('/conversations')).data;
    const list = all.find(c => c.channel === 'main') || all.find(c => c.channel === 'voice');
    runs.value = list ? (await wapi(`/conversations/${list.id}`)).messages.filter(m => list.channel !== 'main' || m.channel === 'spoken').slice(-30).reverse() : [];
}
async function run(action) { busy.value = true; error.value = ''; notice.value = ''; try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = false; } }
onMounted(() => run(load));
const save = () => run(async () => { prefs.value = await wapi('/voice/settings', 'PUT', prefs.value); notice.value = t('c_personal.ws_saved'); });
// Mail read aloud, the dictated reply, and the contact and calendar questions.
const MAIL_HINTS = ['mail', 'reply', 'drafts', 'people'];
const HINTS = ['nav', 'cal', 'lists', 'media', 'room', 'call', 'phone', 'home', 'screen', 'tools', 'notes', 'ask', 'style', 'dictate', 'approve'];
const when = m => parseTs(m.created_at).toLocaleString(locale.value, { dateStyle: 'short', timeStyle: 'short' });
</script>

<template>
    <MePage page="workspace-voice">
        <template #intro>{{ t('c_personal.voice_intro') }}</template>
        <FlowLaunchCards surface="workspace.voice" :level="2" />
        <div class="frame-grid">
            <section class="frame-card" aria-labelledby="vs">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="sliders" size="sm" /></span><h2 id="vs">{{ t('c_personal.voice_settings') }}</h2></div>
                <form class="me-form" @submit.prevent="save">
                    <CheckboxField v-model="prefs.short">{{ t('c_personal.voice_short') }}</CheckboxField>
                    <CheckboxField v-model="prefs.read_aloud">{{ t('c_personal.voice_read') }}</CheckboxField>
                    <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.svc_save') }}</Btn></div>
                </form>
                <p v-if="notice" role="status" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ notice }}</p>
            </section>
            <section class="frame-card" aria-labelledby="vm">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="mic" size="sm" /></span><h2 id="vm">{{ t('c_personal.voice_mic_title') }}</h2></div>
                <p class="frame-row-s">{{ t('c_personal.voice_mic_note') }}</p>
                <MicCheck :label="t('c_personal.voice_mic_button')" :listening="t('c_personal.voice_mic_listening')" :heard="t('c_personal.voice_mic_heard')"
                          :quiet="t('c_personal.voice_mic_quiet')" :none="t('c_personal.voice_mic_none')" />
            </section>
            <section class="frame-card" aria-labelledby="vh">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="message-square" size="sm" /></span><h2 id="vh">{{ t('c_personal.say_title') }}</h2></div>
                <ul class="frame-list vh-list">
                    <li v-for="h in HINTS.slice(0, 4)" :key="h" class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ t(`c_personal.say_${h}`) }}</span></span></li>
                </ul>
                <details class="vh-more">
                    <summary>{{ t('c_me.voice_more_hints', { n: HINTS.length - 4 + MAIL_HINTS.length }) }}</summary>
                    <ul class="frame-list vh-list">
                        <li v-for="h in HINTS.slice(4)" :key="h" class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ t(`c_personal.say_${h}`) }}</span></span></li>
                        <li v-for="h in MAIL_HINTS" :key="h" class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ t(`c_personal.mal_say_${h}`) }}</span></span></li>
                    </ul>
                </details>
            </section>
        </div>
        <section class="frame-card" aria-labelledby="vr">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="clock" size="sm" /></span><h2 id="vr">{{ t('c_personal.voice_recent') }}</h2></div>
            <EmptyState v-if="!runs.length" icon="message-square" :title="t('c_me.voice_none')" :body="t('c_me.voice_none_body')" />
            <ul v-else class="frame-list">
                <li v-for="m in runs" :key="m.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-s">{{ m.role === 'user' ? t('c_personal.jarvis_you') : t('c_frame.assistant') }} · {{ when(m) }}</span>
                        <span class="frame-row-t vr-body" dir="auto">{{ m.body }}</span>
                    </span>
                </li>
            </ul>
        </section>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </MePage>
</template>

<style scoped>
.vh-list .frame-row-t { font-weight: 400; }
.vh-more > summary { cursor: pointer; font-weight: 600; min-block-size: var(--frame-target, 2.75rem); display: flex; align-items: center; }
.vr-body { font-weight: 400; white-space: pre-wrap; }
</style>
