<script setup>
/**
 * Lane V1 (W-0973): the voice contract of the page in front, for every page in the shell.
 * It draws nothing. While the shell is mounted it keeps the reader of the labelled controls of the
 * page (lib/pageVoice.js) where the overlay reports from, and it runs a spoken act the overlay
 * passes on ("press save", "go to the members tab", "set name to Ann").
 */
import { onBeforeUnmount, onMounted } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { startPageVoice } from '@/lib/pageVoice.js';

const page = usePage();
let stop = null;
onMounted(() => { stop = startPageVoice({ win: window, doc: document, path: () => String(page.url ?? '').split('?')[0] }); });
onBeforeUnmount(() => { stop?.(); stop = null; });
</script>

<template>
    <span hidden data-page-voice />
</template>
