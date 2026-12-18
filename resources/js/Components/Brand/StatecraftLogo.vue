<script setup>
/**
 * Brand/StatecraftLogo: the one owner of the Statecraft brand mark, the golden rotunda with the
 * leaves (operator order 2026-12-18). The two files are the Cosmopolitan Coalition logo files,
 * copied unaltered from mockups/assets/img: logo-gold-white.svg for dark grounds,
 * logo-gold-purple.svg for light grounds. ground "auto" follows the theme of the page.
 */
import onDark from './logo-gold-white.svg?url';
import onLight from './logo-gold-purple.svg?url';

defineProps({
    /** 'auto' follows the theme; 'dark' or 'light' names the ground the mark sits on. */
    ground: { type: String, default: 'auto', validator: (v) => ['auto', 'dark', 'light'].includes(v) },
    /** The text read aloud. Empty when a name stands beside the mark. */
    alt: { type: String, default: '' },
});
</script>

<template>
    <span class="brand-logo" :class="'brand-logo--' + ground" :role="alt ? 'img' : undefined" :aria-label="alt || undefined"
          :aria-hidden="alt ? undefined : 'true'">
        <img v-if="ground !== 'light'" class="brand-logo-dark" :src="onDark" alt="" decoding="async">
        <img v-if="ground !== 'dark'" class="brand-logo-light" :src="onLight" alt="" decoding="async">
    </span>
</template>
