<script setup>
/**
 * The page where people watch a broadcast on this node. Anyone with the link may open it.
 * The stream is HLS from the node's stream server. Safari plays it itself; other browsers use hls.js.
 * Lane R2: the page sits in the one frame (Household space), with token styles and a state chip.
 */
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import HomeIcon from '@/Components/Household/HomeIcon.vue';

const props = defineProps({ broadcast: { type: Object, required: true } });
const { t } = useI18n();
const tx = (k, f) => t('c_rooms.broadcast.' + k, f);
const video = ref(null);
const state = ref(props.broadcast.status === 'ended' ? 'ended' : 'waiting'); // waiting | playing | ended
let hls = null;
let timer = null;

async function attach() {
    const el = video.value;
    if (!el || state.value === 'ended') return;
    if (el.canPlayType('application/vnd.apple.mpegurl')) {
        el.src = props.broadcast.hls_url;
        el.addEventListener('playing', () => { state.value = 'playing'; }, { once: true });
        el.addEventListener('error', () => { timer = setTimeout(attach, 3000); }, { once: true });
        el.play().catch(() => {});
        return;
    }
    const { default: Hls } = await import('hls.js');
    if (!Hls.isSupported()) return;
    hls?.destroy();
    hls = new Hls({ liveSyncDurationCount: 3 });
    hls.on(Hls.Events.MANIFEST_PARSED, () => { state.value = 'playing'; el.play().catch(() => {}); });
    hls.on(Hls.Events.ERROR, (_, d) => { if (d.fatal) { hls.destroy(); hls = null; if (state.value !== 'ended') { state.value = 'waiting'; timer = setTimeout(attach, 3000); } } });
    hls.loadSource(props.broadcast.hls_url);
    hls.attachMedia(el);
}

// The stream stops when the broadcast ends. Ask the node so the page can say so.
const check = setInterval(async () => {
    const r = await fetch(`/live/${props.broadcast.id}/state`, { headers: { Accept: 'application/json' } }).then((x) => x.json()).catch(() => null);
    if (r?.status === 'ended') { state.value = 'ended'; hls?.destroy(); clearInterval(check); }
}, 10000);

onMounted(attach);
onBeforeUnmount(() => { hls?.destroy(); clearTimeout(timer); clearInterval(check); });
</script>

<template>
    <Head :title="broadcast.title" />
    <div class="frame-page lwt">
        <header class="frame-page-head">
            <p class="frame-eyebrow"><span class="frame-dotmark" aria-hidden="true"></span>{{ broadcast.by }}</p>
            <h1>{{ broadcast.title }}</h1>
            <p class="lwt-state">
                <span class="frame-chip" :class="state === 'playing' ? 'frame-chip--ok' : state === 'ended' ? 'frame-chip--muted' : 'frame-chip--info'">
                    <HomeIcon :name="state === 'playing' ? 'radio' : state === 'ended' ? 'stop' : 'pause'" />{{ state === 'playing' ? tx('watch_live', 'Live') : state === 'ended' ? tx('watch_ended_short', 'Ended') : tx('watch_waiting_short', 'Waiting to start') }}
                </span>
            </p>
        </header>
        <div class="lwt-stage" :class="broadcast.framing === 'portrait' ? 'lwt-stage--portrait' : ''">
            <video v-show="state === 'playing'" ref="video" :aria-label="broadcast.title" controls autoplay playsinline muted class="lwt-video"
                :style="{ aspectRatio: broadcast.width + ' / ' + broadcast.height }"></video>
            <p v-if="state === 'waiting'" class="frame-empty lwt-msg" role="status">{{ tx('watch_waiting', 'The broadcast has not started sending yet. This page will show it when it does.') }}</p>
            <p v-if="state === 'ended'" class="frame-empty lwt-msg" role="status">{{ tx('watch_ended', 'This broadcast has ended.') }}</p>
        </div>
    </div>
</template>

<style scoped>
.lwt-state { margin: 0; }
.lwt-stage { inline-size: 100%; max-inline-size: 64rem; }
.lwt-stage--portrait { max-inline-size: 24rem; }
.lwt-video { display: block; inline-size: 100%; max-block-size: calc(100dvh - var(--frame-head-h, 0rem) - var(--frame-foot-h, 0rem) - 12rem); border-radius: var(--radius-lg); background: var(--surface-sunken); }
.lwt-msg { padding: var(--space-6); text-align: center; }
[data-screen="tv"] .lwt-stage { max-inline-size: none; }
</style>
