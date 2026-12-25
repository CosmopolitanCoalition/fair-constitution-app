<script setup>
/** Work row W-1119: "Keep on top" of a stream, on the watch page and in its small window. */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import { closeTop, openTop, top, topMeans } from '@/lib/keepOnTop.js';
import { stream, streamVideo } from '@/lib/streamPlayer.js';

const { t } = useI18n();
const means = topMeans();
const isTop = computed(() => top.kind === 'stream');
const flip = () => (isTop.value ? closeTop() : openTop('stream', { width: 480, height: stream.item?.framing === 'portrait' ? 640 : 330, video: streamVideo() }));
</script>

<template>
    <Btn v-if="means !== 'none'" variant="secondary" size="sm" @click="flip">{{ isTop ? t('c_dock.top_back') : t('c_dock.top_keep_stream') }}</Btn>
    <span v-if="top.fault" role="alert">{{ t('c_dock.top_failed') }}</span>
</template>
