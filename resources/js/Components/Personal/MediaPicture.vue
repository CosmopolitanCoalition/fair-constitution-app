<script>
import { watch as watchAll } from 'vue';
import { pictureQueue } from '@/lib/pictureQueue';
import { player as thePlayer } from '@/lib/player';

/* One line for all tiles of the page. A film on the whole screen goes first. */
const line = pictureQueue();
watchAll(() => !!(thePlayer.item && thePlayer.full), on => line.hold(on), { immediate: true });
</script>

<script setup>
/**
 * The picture of one tile of the media library: a small still one, read when the tile comes into sight. With moving
 * pictures on, a GIF moves while its tile is in sight and no film fills the screen (operator, 2026-12-31).
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import Icon from '@/Components/Ui/Icon.vue';
import { mediaSrc, player } from '@/lib/player';
import { scrollerOf, stillSrc } from '@/lib/pictureQueue';

const props = defineProps({
    /** The path of the picture, or null: the tile shows its mark. */
    path: { type: String, default: null },
    icon: { type: String, required: true },
    moving: { type: Boolean, default: false },
});
const box = ref(null), near = ref(false), still = ref(false), moves = ref(false);
const wantsMove = computed(() => props.moving && near.value && still.value && /\.gif$/i.test(props.path || '') && !(player.item && player.full));
let look = null, offStill = null, offMove = null;
watch([near, () => props.path], ([on, path], old) => {
    if (path !== old?.[1]) still.value = false;
    offStill?.(); offStill = null;
    if (on && path && !still.value) offStill = line.want(stillSrc(path), good => { offStill = null; still.value = good; });
}, { immediate: true });
watch(wantsMove, on => {
    offMove?.(); offMove = null; moves.value = false;
    if (on) offMove = line.want(mediaSrc({ path: props.path }), good => { offMove = null; moves.value = good; });
});
onMounted(() => {
    if (typeof IntersectionObserver !== 'function') { near.value = true; return; }
    look = new IntersectionObserver(e => { near.value = e.at(-1).isIntersecting; }, { root: scrollerOf(box.value), rootMargin: '150px' });
    look.observe(box.value);
});
onBeforeUnmount(() => { look?.disconnect(); offStill?.(); offMove?.(); });
</script>

<template>
    <span ref="box" class="md-pic" aria-hidden="true">
        <img v-if="path && still" :src="moves ? mediaSrc({ path }) : stillSrc(path)" alt="">
        <Icon v-else :name="icon" />
    </span>
</template>

<style scoped>
.md-pic { display: grid; place-items: center; inline-size: 100%; aspect-ratio: 16 / 9; overflow: hidden; border-radius: var(--radius-md); background: color-mix(in oklch, var(--gov-gold) 14%, var(--gov-surface)); color: var(--gov-gold); }
.md-pic img { inline-size: 100%; block-size: 100%; object-fit: cover; }
.md-pic :deep(svg) { inline-size: 2.5rem; block-size: 2.5rem; }
</style>
