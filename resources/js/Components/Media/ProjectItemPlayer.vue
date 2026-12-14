<script setup>
/**
 * Lane project-files. Shows the file of one content project item in the page: a thumbnail as a
 * picture, an audio file in a sound player, and a recording, a master or a cut in a video player
 * with its caption files as tracks. The files come from the project's file route, which checks
 * that the reader sees the project. Nothing loads until the person presses play.
 */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { pjfCaptionUrl, pjfCaptionsOf, pjfFileUrl, pjfShowAs } from '@/lib/projectFiles';

const props = defineProps({
    projectId: { type: String, required: true },
    item: { type: Object, required: true },
    items: { type: Array, default: () => [] },
});
const { t } = useI18n();

const as = computed(() => pjfShowAs(props.item));
const src = computed(() => pjfFileUrl(props.projectId, props.item.id));
const tracks = computed(() => pjfCaptionsOf(props.items, props.item.id));
</script>

<template>
    <img v-if="as === 'picture'" :src="src" :alt="t('c_personal.pjf_picture_alt', { name: item.name })" loading="lazy" class="pjf-picture">
    <audio v-else-if="as === 'audio'" controls preload="none" :src="src" class="pjf-player" :aria-label="t('c_personal.pjf_play_label', { name: item.name })" />
    <video v-else-if="as === 'video'" controls preload="none" playsinline :src="src" class="pjf-player" :aria-label="t('c_personal.pjf_play_label', { name: item.name })">
        <track v-for="c in tracks" :key="c.id" kind="subtitles" :srclang="c.lang || 'und'" :label="c.lang || t('c_personal.pjf_captions')" :src="pjfCaptionUrl(projectId, c.id)">
    </video>
</template>

<style scoped>
.pjf-picture { display: block; max-width: min(100%, 20rem); height: auto; border-radius: 4px; }
.pjf-player { display: block; width: 100%; max-width: 40rem; }
</style>
