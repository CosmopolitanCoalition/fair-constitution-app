<script setup>
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import { parseTs, wapi } from '@/lib/workspaceApi';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';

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
const MAIL_HINTS = ['mail', 'reply', 'people'];
const HINTS = ['nav', 'cal', 'lists', 'media', 'room', 'call', 'phone', 'home', 'screen', 'tools', 'notes', 'ask', 'style', 'dictate', 'approve'];
const when = m => parseTs(m.created_at).toLocaleString(locale.value, { dateStyle: 'short', timeStyle: 'short' });
</script>

<template>
    <PageScaffold>
        <template #intro>{{ t('c_personal.voice_intro') }}</template>
        <section class="app-setting-card" aria-labelledby="vs">
            <h2 id="vs">{{ t('c_personal.voice_settings') }}</h2>
            <form @submit.prevent="save">
                <CheckboxField v-model="prefs.short">{{ t('c_personal.voice_short') }}</CheckboxField>
                <CheckboxField v-model="prefs.read_aloud">{{ t('c_personal.voice_read') }}</CheckboxField>
                <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.svc_save') }}</Btn>
            </form>
        </section>
        <section class="app-setting-card" aria-labelledby="vh">
            <h2 id="vh">{{ t('c_personal.say_title') }}</h2>
            <ul class="ws-list"><li v-for="h in HINTS" :key="h">{{ t(`c_personal.say_${h}`) }}</li><li v-for="h in MAIL_HINTS" :key="h">{{ t(`c_personal.mal_say_${h}`) }}</li></ul>
        </section>
        <section class="app-setting-card" aria-labelledby="vr">
            <h2 id="vr">{{ t('c_personal.voice_recent') }}</h2>
            <p v-if="!runs.length" class="muted">{{ t('c_personal.notes_none') }}</p>
            <ul class="ws-list"><li v-for="m in runs" :key="m.id"><span class="muted">{{ when(m) }} · {{ m.role === 'user' ? t('c_personal.jarvis_you') : 'Jarvis' }}:</span> {{ m.body }}</li></ul>
        </section>
        <p v-if="notice" role="status">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </PageScaffold>
</template>
