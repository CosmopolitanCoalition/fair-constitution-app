<script setup>
/**
 * Work row W-1119: the small window of a stream inside the app. The player belongs to the app
 * (lib/streamPlayer.js). While the watch page shows the stream, this window stays away. When the
 * person opens another page, the stream plays on here with its sound. Anyone may watch, so it needs
 * no sign-in.
 */
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import StreamTopButton from '@/Components/Shell/StreamTopButton.vue';
import { top } from '@/lib/keepOnTop.js';
import { closeStream, seat, stream } from '@/lib/streamPlayer.js';

const { t } = useI18n();
const slot = ref(null);
const shown = computed(() => !!stream.item && !stream.onPage);
const away = computed(() => top.kind === 'stream' && top.means === 'window'); // the picture is in the window on top
watch(slot, (node) => seat('dock', node), { flush: 'sync' });
onBeforeUnmount(() => seat('dock', null));
</script>

<template>
    <!-- Kept on the page while a stream is open, so the picture has its place before the watch page goes. -->
    <section v-if="stream.item" v-show="shown" class="stream-win" :aria-label="t('c_dock.stream_region')">
        <header class="stream-win__head">
            <strong class="stream-win__title">{{ stream.item.title }}</strong>
            <button type="button" class="btn btn--ghost btn--sm" :aria-label="t('c_dock.stream_close')" @click="closeStream()"><Icon name="x" size="sm" /></button>
        </header>
        <div v-show="stream.state === 'playing' && !away" ref="slot" class="stream-win__slot"></div>
        <p v-if="stream.state !== 'playing'" class="stream-win__note" role="status">{{ stream.state === 'ended' ? t('c_rooms.broadcast.watch_ended') : t('c_rooms.broadcast.watch_waiting_short') }}</p>
        <p v-else-if="away" class="stream-win__note" role="status">{{ t('c_dock.top_stream_there') }}</p>
        <div class="stream-win__acts">
            <StreamTopButton v-if="stream.state === 'playing'" />
            <Link v-if="stream.href" :href="stream.href" class="btn btn--ghost btn--sm">{{ t('c_dock.stream_page') }}</Link>
        </div>
    </section>
</template>

<style scoped>
.stream-win { background: var(--gov-surface); color: var(--gov-fg); border: 1px solid var(--gov-border); border-radius: 0.75rem; box-shadow: var(--shadow-lg);
    inline-size: min(20rem, calc(100vw - 1.5rem)); overflow: hidden; flex: none; }
.stream-win__head, .stream-win__acts { display: flex; align-items: center; flex-wrap: wrap; gap: 0.4rem; padding: 0.35rem 0.6rem; }
.stream-win__head { flex-wrap: nowrap; }
.stream-win__title { flex: 1; min-inline-size: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.stream-win__slot { display: flex; background: var(--surface-sunken); }
.stream-win__slot :deep(.stream-video) { inline-size: 100%; max-block-size: 40dvh; }
.stream-win__note { margin: 0; padding: 0.4rem 0.75rem; font-size: 0.85rem; }
@media (max-width: 40rem) { .stream-win { inline-size: auto; } }
:global([data-screen="tv"] .stream-win) { inline-size: min(32rem, 40vw); }
</style>
