<script setup>
/**
 * The page where people watch a broadcast on this node. Anyone with the link may open it.
 * The stream is HLS from the node's stream server. Safari plays it itself; other browsers use hls.js.
 * Lane R2: the page sits in the one frame (Household space), with token styles and a state chip.
 *
 * Work row W-1119: the player is the app's one stream player (lib/streamPlayer.js). This page gives it a
 * place. When the person goes to another page the stream plays on in a small window (StreamWindow.vue).
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import StreamTopButton from '@/Components/Shell/StreamTopButton.vue';
import { top } from '@/lib/keepOnTop.js';
import { leaveStreamPage, openStream, stream } from '@/lib/streamPlayer.js';

const props = defineProps({ broadcast: { type: Object, required: true } });
const { t } = useI18n();
const tx = (k, f) => t('c_rooms.broadcast.' + k, f);
const page = usePage();
const slot = ref(null);
const mine = computed(() => stream.item?.id === props.broadcast.id);
const state = computed(() => (mine.value ? stream.state : props.broadcast.status === 'ended' ? 'ended' : 'waiting')); // waiting | playing | ended
const onTop = computed(() => mine.value && top.kind === 'stream' && top.means === 'window'); // the picture is in the window on top

const start = () => openStream(props.broadcast, slot.value, page.url);
onMounted(start);
onBeforeUnmount(() => leaveStreamPage(props.broadcast.id));
</script>

<template>
    <Head :title="broadcast.title" />
    <div class="frame-page lwt">
        <header class="frame-page-head">
            <p class="frame-eyebrow"><span class="frame-dotmark" aria-hidden="true"></span>{{ broadcast.by }}</p>
            <h1>{{ broadcast.title }}</h1>
            <p class="lwt-state">
                <span class="frame-chip" :class="state === 'playing' ? 'frame-chip--ok' : state === 'ended' ? 'frame-chip--muted' : 'frame-chip--info'">
                    <Icon :name="state === 'playing' ? 'radio' : state === 'ended' ? 'stop' : 'pause'" />{{ state === 'playing' ? tx('watch_live', 'Live') : state === 'ended' ? tx('watch_ended_short', 'Ended') : tx('watch_waiting_short', 'Waiting to start') }}
                </span>
            </p>
        </header>
        <div class="lwt-stage" :class="broadcast.framing === 'portrait' ? 'lwt-stage--portrait' : ''">
            <div v-show="state === 'playing' && !onTop" ref="slot" class="lwt-slot" :style="{ aspectRatio: broadcast.width + ' / ' + broadcast.height }"></div>
            <p v-if="onTop" class="frame-empty lwt-msg" role="status">{{ t('c_dock.top_stream_there') }}</p>
            <p v-if="state === 'waiting'" class="frame-empty lwt-msg" role="status">{{ tx('watch_waiting', 'The broadcast has not started sending yet. This page will show it when it does.') }}</p>
            <p v-if="state === 'ended'" class="frame-empty lwt-msg" role="status">{{ tx('watch_ended', 'This broadcast has ended.') }}</p>
        </div>
        <div v-if="mine && state === 'playing'" class="lwt-acts">
            <StreamTopButton />
            <p class="lwt-note">{{ t('c_dock.stream_follows') }}</p>
        </div>
    </div>
</template>

<style scoped>
.lwt-state { margin: 0; }
.lwt-stage { inline-size: 100%; max-inline-size: 64rem; }
.lwt-stage--portrait { max-inline-size: 24rem; }
.lwt-slot { display: block; inline-size: 100%; max-block-size: calc(100dvh - var(--frame-head-h, 0rem) - var(--frame-foot-h, 0rem) - 12rem); border-radius: var(--radius-lg); background: var(--surface-sunken); }
.lwt-slot :deep(.stream-video) { display: block; inline-size: 100%; block-size: 100%; border-radius: inherit; }
.lwt-acts { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-3); margin-block-start: var(--space-3); }
.lwt-note { margin: 0; }
.lwt-msg { padding: var(--space-6); text-align: center; }
[data-screen="tv"] .lwt-stage { max-inline-size: none; }
</style>
