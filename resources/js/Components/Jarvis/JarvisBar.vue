<script setup>
/* The Jarvis screen bar: big touch tabs and a clock, like the Jarvis dashboard on the TV.
   It shows on every page while the session is a TV kiosk or the person switched it on. */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import DeviceControls from '@/Components/Jarvis/DeviceControls.vue';
import TabGroupBar from '@/Components/Display/TabGroupBar.vue';
import { remoteKeys } from '@/lib/remoteKeys';
import { useDisplayIdle } from '@/composables/useDisplayIdle';

const { t, locale } = useI18n();
const page = usePage();
/* Screens in groups, as on the living room screen: pick a group, then a screen in it. */
const GROUPS = [
    ['home', [['workspace-home', '/workspace', '⌂'], ['workspace-questions', '/workspace/questions', '?']]],
    ['talk', [['workspace-jarvis', '/workspace/jarvis', '✦'], ['workspace-voice', '/workspace/voice', '●'], ['workspace-phone', '/workspace/phone', '☎'], ['workspace-receptionist', '/workspace/receptionist', '☏'],
        ['workspace-texts', '/workspace/texts', '✉'], ['workspace-inbox', '/workspace/inbox', '✉'], ['workspace-contacts', '/workspace/contacts', '☺']]],
    ['plan', [['workspace-calendar', '/workspace/calendar', '▦'], ['workspace-tasks', '/workspace/tasks', '✓'], ['workspace-notes', '/workspace/notes', '✎']]],
    ['media', [['workspace-media', '/workspace/media', '▶']]],
    ['system', [['node-health', '/node/health', '◔'], ['workspace-devices', '/workspace/devices', '⌂'], ['workspace-pipelines', '/workspace/pipelines', '⇄'],
        ['workspace-services', '/connections/services', '⚙']]],
];
const path = computed(() => page.url.split('?')[0]);
const on = href => href === '/workspace' ? path.value === '/workspace' : path.value === href || path.value.startsWith(href + '/');
const here = computed(() => GROUPS.find(([, tabs]) => tabs.some(([, href]) => on(href)))?.[0] ?? 'home');
const picked = ref(null);
const group = computed(() => picked.value ?? here.value);
const tabs = computed(() => GROUPS.find(([g]) => g === group.value)[1]);
watch(path, () => { picked.value = null; });
const now = ref(new Date());
let timer = null;
onMounted(() => { timer = setInterval(() => { now.value = new Date(); }, 15000); });
onMounted(() => { if (page.props.kiosk) window.addEventListener('keydown', remoteKeys); });
/* A shared display goes back to the person picker when nobody uses it. */
useDisplayIdle(() => !!page.props.kiosk);
onBeforeUnmount(() => { clearInterval(timer); window.removeEventListener('keydown', remoteKeys); });
const clock = computed(() => now.value.toLocaleString(locale.value, { weekday: 'short', hour: 'numeric', minute: '2-digit' }));
</script>

<template>
    <nav class="jbar" :aria-label="t('c_personal.jbar_label')">
        <a class="jbrand" href="/civic">Statecraft</a>
        <div class="jgroups">
            <button v-for="[g] in GROUPS" :key="g" type="button" class="jtab" :class="{ on: g === group }" :aria-pressed="g === group" @click="picked = g">{{ t(`c_personal.grp_${g}`) }}</button>
        </div>
        <div class="jtabs">
            <Link v-for="[id, href, glyph] in tabs" :key="id" :href="href" class="jtab" :class="{ on: on(href) }" :aria-current="on(href) ? 'page' : undefined">
                <span aria-hidden="true">{{ glyph }}</span> {{ t(`c_navigation.${id}`) }}
            </Link>
        </div>
        <div class="jright">
            <DeviceControls v-if="page.props.kiosk" />
            <a v-if="page.props.kiosk" class="jtab" href="/display">{{ t('c_personal.gst_switch') }}</a>
            <a class="jtab" href="/jarvis/bar/off?to=/civic">{{ t('c_personal.jbar_off') }}</a>
            <span class="jclock">{{ clock }}</span>
        </div>
        <!-- The person's own tab groups on this display, and the way to the app launcher. -->
        <TabGroupBar />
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
.jgroups { display: flex; flex-wrap: wrap; gap: 0.25rem; }
button.jtab { background: transparent; cursor: pointer; font: inherit; }
button.jtab.on { background: var(--gov-primary, Highlight); }
.jtabs { display: flex; flex-wrap: wrap; gap: 0.4rem; flex: 1 1 100%; order: 3; }
.jright { display: flex; flex-wrap: wrap; align-items: center; gap: 0.4rem; margin-inline-start: auto; }
.jclock { opacity: 0.7; white-space: nowrap; padding-inline: 0.5rem; }
</style>
