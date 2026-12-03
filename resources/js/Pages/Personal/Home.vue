<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import { parseTs, wapi } from '@/lib/workspaceApi';

const { t, locale } = useI18n();
const page = usePage();
const now = ref(null), error = ref('');
let timer = null;
async function load() { try { now.value = await wapi('/now'); error.value = ''; } catch (e) { error.value = e.message; } }
onMounted(() => { load(); timer = setInterval(load, 30000); });
onBeforeUnmount(() => clearInterval(timer));
const tm = v => parseTs(v).toLocaleTimeString(locale.value, { hour: 'numeric', minute: '2-digit' });
const TILES = [
    ['workspace-phone', '/workspace/phone'], ['workspace-calendar', '/workspace/calendar'], ['workspace-texts', '/workspace/texts'],
    ['workspace-contacts', '/workspace/contacts'], ['workspace-inbox', '/workspace/inbox'], ['workspace-jarvis', '/workspace/jarvis'],
    ['workspace-voice', '/workspace/voice'], ['workspace-pipelines', '/workspace/pipelines'], ['workspace-media', '/workspace/media'],
    ['workspace-notes', '/workspace/notes'], ['workspace-tasks', '/workspace/tasks'], ['node-health', '/node/health'],
    ['workspace-devices', '/workspace/devices'], ['workspace-questions', '/workspace/questions'], ['workspace-services', '/connections/services'],
];
</script>

<template>
    <PageScaffold>
        <template #intro>{{ t('c_personal.home_intro') }}</template>

        <section v-if="now" class="app-setting-card" aria-labelledby="rn">
            <h2 id="rn">{{ t('c_personal.home_now') }}</h2>
            <p v-if="!now.events.length">{{ t('c_personal.home_free') }}</p>
            <ul v-else><li v-for="e in now.events" :key="e.id"><strong>{{ tm(e.starts_at) }}</strong> {{ e.title }}<span v-if="e.location" class="muted"> · {{ e.location }}</span></li></ul>
            <p>
                {{ t('c_personal.home_tasks', { n: now.tasks_open }) }} · {{ t('c_personal.home_mail', { n: now.mail_unread }) }} · {{ t('c_personal.home_questions', { n: now.questions }) }}
            </p>
        </section>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>

        <nav class="tiles" :aria-label="t('c_personal.home_tiles')">
            <Link v-for="[id, href] in TILES" :key="id" :href="href" class="tile">{{ t(`c_navigation.${id}`) }}</Link>
            <a class="tile" href="/civic">Statecraft</a>
        </nav>
        <p>
            <a v-if="!page.props.jarvis" class="btn btn--secondary" href="/jarvis/bar/on?to=/workspace">{{ t('c_personal.jbar_on') }}</a>
            <a v-else class="btn btn--secondary" href="/jarvis/bar/off?to=/workspace">{{ t('c_personal.jbar_off') }}</a>
        </p>
    </PageScaffold>
</template>

<style scoped>
.tiles { display: grid; grid-template-columns: repeat(auto-fill, minmax(11rem, 1fr)); gap: 1rem; margin-block: 1rem; }
.tile { display: flex; align-items: center; justify-content: center; min-height: 7rem; border-radius: 1rem; border: 1px solid var(--gov-border, currentColor);
    background: var(--gov-surface, Canvas); color: inherit; text-decoration: none; font-size: 1.2rem; text-align: center; padding: 0.75rem; }
.tile:hover { border-color: var(--gov-primary, currentColor); }
.tile:focus-visible { outline: 3px solid var(--gov-focus, Highlight); outline-offset: 2px; }
</style>
