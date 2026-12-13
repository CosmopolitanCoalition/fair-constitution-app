<script setup>
/**
 * The page where people watch a broadcast on this node. Anyone with the link may open it.
 * The stream is HLS from the node's stream server. Safari plays it itself; other browsers use hls.js.
 */
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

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
    <main class="flex min-h-screen flex-col items-center justify-center gap-4 bg-black p-4 text-white">
        <h1 class="text-xl font-semibold">{{ broadcast.title }}</h1>
        <p class="text-sm text-gray-300">{{ broadcast.by }}</p>
        <div class="w-full" :class="broadcast.framing === 'portrait' ? 'max-w-sm' : 'max-w-5xl'">
            <video v-show="state === 'playing'" ref="video" :aria-label="broadcast.title" controls autoplay playsinline muted class="w-full rounded-xl bg-black"
                :style="{ aspectRatio: broadcast.width + ' / ' + broadcast.height }"></video>
            <p v-if="state === 'waiting'" class="rounded-xl bg-white/10 p-8 text-center" role="status">{{ tx('watch_waiting', 'The broadcast has not started sending yet. This page will show it when it does.') }}</p>
            <p v-if="state === 'ended'" class="rounded-xl bg-white/10 p-8 text-center" role="status">{{ tx('watch_ended', 'This broadcast has ended.') }}</p>
        </div>
    </main>
</template>
