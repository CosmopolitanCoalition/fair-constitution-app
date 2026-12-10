<script setup>
/* The Jarvis screen bar: big touch tabs and a clock, like the Jarvis dashboard on the TV.
   It shows on every page while the session is a TV kiosk or the person switched it on. */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import DeviceControls from '@/Components/Jarvis/DeviceControls.vue';
import { remoteKeys } from '@/lib/remoteKeys';

const { t, locale } = useI18n();
const page = usePage();
const TABS = [
    ['workspace-home', '/workspace', '⌂'], ['workspace-phone', '/workspace/phone', '☎'], ['workspace-calendar', '/workspace/calendar', '▦'],
    ['workspace-texts', '/workspace/texts', '✉'], ['workspace-contacts', '/workspace/contacts', '☺'], ['workspace-inbox', '/workspace/inbox', '✉'],
    ['workspace-jarvis', '/workspace/jarvis', '✦'], ['workspace-voice', '/workspace/voice', '●'], ['workspace-pipelines', '/workspace/pipelines', '⇄'],
    ['workspace-media', '/workspace/media', '▶'], ['workspace-notes', '/workspace/notes', '✎'], ['workspace-tasks', '/workspace/tasks', '✓'],
    ['node-health', '/node/health', '◔'], ['workspace-devices', '/workspace/devices', '⌂'], ['workspace-questions', '/workspace/questions', '?'],
    ['workspace-services', '/connections/services', '⚙'],
];
const path = computed(() => page.url.split('?')[0]);
const on = href => href === '/workspace' ? path.value === '/workspace' : path.value === href || path.value.startsWith(href + '/');
const now = ref(new Date());
let timer = null;
onMounted(() => { timer = setInterval(() => { now.value = new Date(); }, 15000); });
onMounted(() => { if (page.props.kiosk) window.addEventListener('keydown', remoteKeys); });
onBeforeUnmount(() => { clearInterval(timer); window.removeEventListener('keydown', remoteKeys); });
const clock = computed(() => now.value.toLocaleString(locale.value, { weekday: 'short', hour: 'numeric', minute: '2-digit' }));
</script>

<template>
    <nav class="jbar" :aria-label="t('c_personal.jbar_label')">
        <a class="jbrand" href="/civic">Statecraft</a>
        <div class="jtabs">
            <Link v-for="[id, href, glyph] in TABS" :key="id" :href="href" class="jtab" :class="{ on: on(href) }" :aria-current="on(href) ? 'page' : undefined">
                <span aria-hidden="true">{{ glyph }}</span> {{ t(`c_navigation.${id}`) }}
            </Link>
        </div>
        <div class="jright">
            <DeviceControls v-if="page.props.kiosk" />
            <a class="jtab" href="/jarvis/bar/off?to=/civic">{{ t('c_personal.jbar_off') }}</a>
            <span class="jclock">{{ clock }}</span>
        </div>
    </nav>
</template>

<style scoped>
.jbar { display: flex; flex-wrap: wrap; gap: 0.4rem; align-items: center; padding: 0.5rem 0.75rem; position: sticky; top: 0; z-index: 50;
    background: var(--gov-surface, Canvas); color: var(--gov-fg, CanvasText); border-bottom: 1px solid var(--gov-border, currentColor); }
.jbrand { font-weight: 700; margin-inline-end: 0.75rem; white-space: nowrap; color: inherit; text-decoration: none; }
.jtab { display: inline-flex; align-items: center; gap: 0.4rem; padding: 0.6rem 1rem; min-height: 3rem; border-radius: 0.75rem; border: 1px solid transparent;
    color: inherit; text-decoration: none; white-space: nowrap; font-size: 1.05rem; }
.jtab:hover { border-color: var(--gov-border-strong, currentColor); }
.jtab:focus-visible { outline: 3px solid var(--gov-focus, Highlight); outline-offset: 1px; }
.jtab.on { background: var(--gov-primary, Highlight); color: var(--gov-primary-fg, HighlightText); }
.jtabs { display: flex; flex-wrap: wrap; gap: 0.4rem; flex: 1 1 100%; order: 3; }
.jright { display: flex; flex-wrap: wrap; align-items: center; gap: 0.4rem; margin-inline-start: auto; }
.jclock { opacity: 0.7; white-space: nowrap; padding-inline: 0.5rem; }
</style>
