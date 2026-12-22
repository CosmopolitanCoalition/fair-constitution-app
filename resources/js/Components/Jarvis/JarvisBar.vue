<script setup>
/* The Jarvis screen bar: big touch tabs and a clock, like the Jarvis dashboard on the TV.
   It shows on every page while the session is a TV kiosk or the person switched it on. */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import DeviceControls from '@/Components/Jarvis/DeviceControls.vue';
import TabGroupBar from '@/Components/Display/TabGroupBar.vue';
import SpeakerPrompt from '@/Components/Display/SpeakerPrompt.vue'; // Lane people-at-screen (W-0538)
import TouchGestureHost from '@/Components/Display/TouchGestureHost.vue'; // Lane display-box (W-0740)
import DriveNotice from '@/Components/Display/DriveNotice.vue'; // Lane display-box (W-0741)
import { remoteKeys } from '@/lib/remoteKeys';
import { useDisplayIdle } from '@/composables/useDisplayIdle';
import { JARVIS_GROUPS } from '@/registry/surfaces.js';

const { t, locale } = useI18n();
const page = usePage();
/* Screens in groups, as on the living room screen: pick a group, then a screen in it.
   The groups, the tabs and every address come from the page registry (registry/surfaces.js, JARVIS_MENU). */
const GROUPS = JARVIS_GROUPS;
const path = computed(() => page.url.split('?')[0]);
const on = href => href === '/workspace' ? path.value === '/workspace' : path.value === href || path.value.startsWith(href + '/');
const here = computed(() => GROUPS.find(g => g.tabs.some(tab => on(tab.href)))?.key ?? 'home');
const picked = ref(null);
const group = computed(() => picked.value ?? here.value);
const tabs = computed(() => GROUPS.find(g => g.key === group.value).tabs);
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
        <a class="jbrand" href="/workspace?part=community" data-no-i18n>Statecraft</a>
        <div class="jgroups">
            <button v-for="g in GROUPS" :key="g.key" type="button" class="jtab" :class="{ on: g.key === group }" :aria-pressed="g.key === group" @click="picked = g.key">{{ t(`c_personal.grp_${g.key}`) }}</button>
        </div>
        <div class="jtabs">
            <Link v-for="tab in tabs" :key="tab.id" :href="tab.href" class="jtab" :class="{ on: on(tab.href) }" :aria-current="on(tab.href) ? 'page' : undefined">
                <span aria-hidden="true">{{ tab.glyph }}</span> {{ t(tab.labelKey, tab.label) }}
            </Link>
        </div>
        <div class="jright">
            <DeviceControls v-if="page.props.roomControls" />
            <a v-if="page.props.kiosk" class="jtab" href="/display">{{ t('c_personal.gst_switch') }}</a>
            <a class="jtab" href="/jarvis/bar/off?to=/civic">{{ t('c_personal.jbar_off') }}</a>
            <span class="jclock">{{ clock }}</span>
        </div>
        <!-- The person's own tab groups on this display, and the way to the app launcher. -->
        <TabGroupBar />
        <!-- Lane people-at-screen (W-0538): who is speaking at this shared display, and what it asks first. -->
        <SpeakerPrompt v-if="page.props.kiosk" />
        <!-- Lane display-box (W-0740, W-0741): edge swipes for the bars, a long press to close an open app, and the USB drive notice. -->
        <TouchGestureHost v-if="page.props.kiosk" />
        <DriveNotice v-if="page.props.kiosk" />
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
