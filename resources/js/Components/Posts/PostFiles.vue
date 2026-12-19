<script setup>
/**
 * Lane posts-reach (W-0541): the pictures, the video or the sound file of one post.
 * Each address asks the server again, and the server sends the file only to a reader of the post.
 * The author of a post on this node can remove a file. A post from a linked node has no remove button.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';

const props = defineProps({ files: { type: Array, default: () => [] }, postId: { type: String, default: '' }, mine: { type: Boolean, default: false } });
const emit = defineEmits(['changed']);
const { t } = useI18n();
const busy = ref(false), error = ref('');

async function removeFile(f) {
    busy.value = true; error.value = '';
    try {
        const r = await csrfFetch(`/posts/${props.postId}/files/${f.id}`, { method: 'DELETE', headers: { Accept: 'application/json' } });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        emit('changed', j);
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
</script>

<template>
    <div v-if="files.length" class="stack">
        <p v-if="error" role="alert"><span class="frame-chip frame-chip--danger"><Icon name="alert-triangle" size="sm" />{{ error }}</span></p>
        <figure v-for="f in files" :key="f.id" style="margin: 0">
            <img v-if="f.kind === 'picture'" :src="f.url" :alt="t('c_personal.prc_picture_alt', { name: f.name })" loading="lazy" style="max-width: 100%; height: auto; border-radius: 6px">
            <video v-else-if="f.kind === 'video'" :src="f.url" controls preload="metadata" style="max-width: 100%" :aria-label="t('c_personal.prc_video_label', { name: f.name })"></video>
            <audio v-else-if="f.kind === 'sound'" :src="f.url" controls preload="metadata" :aria-label="t('c_personal.prc_sound_label', { name: f.name })"></audio>
            <figcaption v-if="mine" class="cluster">
                <span class="muted">{{ f.name }}</span>
                <Btn variant="ghost" :disabled="busy" @click="removeFile(f)">{{ t('c_personal.prc_remove_file') }}</Btn>
            </figcaption>
        </figure>
    </div>
</template>
