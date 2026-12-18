<script setup>
/**
 * Brand/StatecraftLogo: the one owner of the Statecraft brand mark (operator orders 2026-12-18).
 * The emblem of the approved design (public/design/first-start): a purple circle with a gold
 * ring. Inside it sits the real Cosmopolitan Coalition logo, the gold rotunda with its rings
 * and rays: the foreground shapes of mockups/assets/img/social-square-purple.svg (the Statecraft
 * social mark), copied unaltered. Its square purple ground and its empty image are left out, so
 * no corner shows; the circle of the emblem is the same purple.
 */
defineProps({
    /** The text read aloud. Empty when a name stands beside the mark. */
    alt: { type: String, default: '' },
});
</script>

<template>
    <svg class="brand-logo" viewBox="0 0 48 48" :role="alt ? 'img' : undefined" :aria-label="alt || undefined"
         :aria-hidden="alt ? undefined : 'true'" focusable="false">
        <!-- The purple ground is the brand purple of the logo, so its purple lines read as cut-outs. -->
        <circle cx="24" cy="24" r="21" fill="#643264" />
        <circle cx="24" cy="24" r="21" fill="none" stroke="var(--gov-gold)" stroke-width="2" />
        <!-- The gold disc (radius 75) fills the circle to just inside the gold ring. -->
        <svg x="4" y="4" width="40" height="40" viewBox="67.56 54 162 162">
            <ellipse cx="148.06" cy="135" rx="75" ry="75" fill="#d69d36" stroke="none" pointer-events="all"></ellipse>
            <ellipse cx="148.56" cy="135" rx="75" ry="75" fill="none" stroke="#643264" stroke-width="2" pointer-events="all"></ellipse>
            <ellipse cx="148.56" cy="135" rx="63" ry="63" fill="none" stroke="#643264" stroke-width="2" pointer-events="all"></ellipse>
            <ellipse cx="146.56" cy="135" rx="51" ry="51" fill="none" stroke="#643264" stroke-width="2" pointer-events="all"></ellipse>
            <ellipse cx="148.56" cy="135" rx="39" ry="39" fill="none" stroke="#643264" stroke-width="2" pointer-events="all"></ellipse>
            <ellipse cx="148.56" cy="135" rx="27" ry="27" fill="none" stroke="#643264" stroke-width="2" pointer-events="all"></ellipse>
            <ellipse cx="148.56" cy="135" rx="15" ry="15" fill="#643264" stroke="#643264" stroke-width="2" pointer-events="all"></ellipse>
            <path d="M 137.95 124.39 L 95.53 81.97" fill="none" stroke="#643264" stroke-width="2" stroke-miterlimit="10" pointer-events="stroke"></path>
            <path d="M 143.82 120.77 L 124.84 63.85" fill="none" stroke="#643264" stroke-width="2" stroke-miterlimit="10" pointer-events="stroke"></path>
            <path d="M 153.3 120.77 L 172.28 63.85" fill="none" stroke="#643264" stroke-width="2" stroke-miterlimit="10" pointer-events="stroke"></path>
            <path d="M 159.17 124.39 L 201.59 81.97" fill="none" stroke="#643264" stroke-width="2" stroke-miterlimit="10" pointer-events="stroke"></path>
            <path d="M 162.79 130.26 L 219.71 111.28" fill="none" stroke="#643264" stroke-width="2" stroke-miterlimit="10" pointer-events="stroke"></path>
            <path d="M 162.79 139.74 L 219.71 158.72" fill="none" stroke="#643264" stroke-width="2" stroke-miterlimit="10" pointer-events="stroke"></path>
            <path d="M 201.59 188.03 L 159.17 145.61" fill="none" stroke="#643264" stroke-width="2" stroke-miterlimit="10" pointer-events="stroke"></path>
            <path d="M 172.28 206.15 L 153.3 149.23" fill="none" stroke="#643264" stroke-width="2" stroke-miterlimit="10" pointer-events="stroke"></path>
            <path d="M 124.84 206.15 L 143.82 149.23" fill="none" stroke="#643264" stroke-width="2" stroke-miterlimit="10" pointer-events="stroke"></path>
            <path d="M 95.53 188.03 L 137.95 145.61" fill="none" stroke="#643264" stroke-width="2" stroke-miterlimit="10" pointer-events="stroke"></path>
            <path d="M 134.33 139.74 L 77.41 158.72" fill="none" stroke="#643264" stroke-width="2" stroke-miterlimit="10" pointer-events="stroke"></path>
            <path d="M 134.33 130.26 L 77.41 111.28" fill="none" stroke="#643264" stroke-width="2" stroke-miterlimit="10" pointer-events="stroke"></path>
        </svg>
    </svg>
</template>
