<script setup>
/*
 * The Statecraft emblem: the purple circle with the gold ring (from the approved first-start design)
 * and, inside it, the logo artwork of the Cosmopolitan Coalition (the rings and rays of the rotunda).
 * The artwork is the white foreground of mockups/assets/img/logo-gold-white.svg, unaltered, centred
 * with padding. The one owner of the logo in the product.
 */
defineProps({
    // The accessible name. Empty: the emblem is decoration beside a visible name.
    label: { type: String, default: '' },
})
</script>

<template>
    <svg class="sc-logo" viewBox="0 0 48 48" :role="label ? 'img' : null" :aria-label="label || null" :aria-hidden="label ? null : 'true'" focusable="false">
        <circle cx="24" cy="24" r="21" fill="var(--gov-primary)" />
        <circle cx="24" cy="24" r="21" fill="none" stroke="var(--gov-gold)" stroke-width="2" />
        <!-- logo-gold-white.svg foreground, centre (114.4, 85), outer ring 63 + rays to 75: scaled into r 16. -->
        <g transform="translate(24 24) scale(0.2133) translate(-114.4 -85)">
            <ellipse cx="114.4" cy="85" rx="75" ry="75" fill="none" stroke="#ffffff" stroke-width="2"></ellipse>
            <ellipse cx="114.4" cy="85" rx="27" ry="27" fill="none" stroke="#ffffff" stroke-width="2"></ellipse>
            <ellipse cx="114.4" cy="85" rx="39" ry="39" fill="none" stroke="#ffffff" stroke-width="2"></ellipse>
            <ellipse cx="112.4" cy="85" rx="51" ry="51" fill="none" stroke="#ffffff" stroke-width="2"></ellipse>
            <ellipse cx="114.4" cy="85" rx="15" ry="15" fill="#ffffff" stroke="#ffffff" stroke-width="2"></ellipse>
            <ellipse cx="114.4" cy="85" rx="63" ry="63" fill="none" stroke="#ffffff" stroke-width="2"></ellipse>
            <path d="M 103.79 74.39 L 61.37 31.97" fill="none" stroke="#ffffff" stroke-width="2" stroke-miterlimit="10"></path>
            <path d="M 109.66 70.77 L 90.68 13.85" fill="none" stroke="#ffffff" stroke-width="2" stroke-miterlimit="10"></path>
            <path d="M 119.14 70.77 L 138.12 13.85" fill="none" stroke="#ffffff" stroke-width="2" stroke-miterlimit="10"></path>
            <path d="M 125.01 74.39 L 167.43 31.97" fill="none" stroke="#ffffff" stroke-width="2" stroke-miterlimit="10"></path>
            <path d="M 128.63 80.26 L 185.55 61.28" fill="none" stroke="#ffffff" stroke-width="2" stroke-miterlimit="10"></path>
            <path d="M 128.63 89.74 L 185.55 108.72" fill="none" stroke="#ffffff" stroke-width="2" stroke-miterlimit="10"></path>
            <path d="M 167.43 138.03 L 125.01 95.61" fill="none" stroke="#ffffff" stroke-width="2" stroke-miterlimit="10"></path>
            <path d="M 138.12 156.15 L 119.14 99.23" fill="none" stroke="#ffffff" stroke-width="2" stroke-miterlimit="10"></path>
            <path d="M 90.68 156.15 L 109.66 99.23" fill="none" stroke="#ffffff" stroke-width="2" stroke-miterlimit="10"></path>
            <path d="M 61.37 138.03 L 103.79 95.61" fill="none" stroke="#ffffff" stroke-width="2" stroke-miterlimit="10"></path>
            <path d="M 100.17 89.74 L 43.25 108.72" fill="none" stroke="#ffffff" stroke-width="2" stroke-miterlimit="10"></path>
            <path d="M 100.17 80.26 L 43.25 61.28" fill="none" stroke="#ffffff" stroke-width="2" stroke-miterlimit="10"></path>
        </g>
    </svg>
</template>
