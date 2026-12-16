<script setup>
/**
 * ShellV2/LearnLink — a link that opens the Learn drawer (setup flow S8.6, W-0788). The click is
 * kept from the document, so the command bar's click-outside rule does not close the drawer it
 * just opened. Without a command bar the link goes to the Learn page.
 */
import { LEARN_FALLBACK_HREF, openLearnDrawer } from '@/lib/learnDrawer.js';

function open(ev) {
    if (openLearnDrawer()) {
        ev.preventDefault();
        ev.stopPropagation();
    }
}
</script>

<template>
    <a :href="LEARN_FALLBACK_HREF" @click="open"><slot /></a>
</template>
