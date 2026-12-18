<script setup>
/**
 * Brand/StatecraftLogo: the one owner of the Statecraft brand mark (operator orders 2026-12-18).
 * The emblem of the approved design (public/design/first-start): a purple circle with a gold
 * ring. Inside it sits the real Cosmopolitan Coalition logo, the gold rotunda with its rings
 * and rays: the foreground shapes of mockups/assets/img/logo-gold-white.svg, copied unaltered
 * (its white ground and its empty image are left out), centred with padding.
 */
defineProps({
    /** The text read aloud. Empty when a name stands beside the mark. */
    alt: { type: String, default: '' },
});
</script>

<template>
    <svg class="brand-logo" viewBox="0 0 48 48" :role="alt ? 'img' : undefined" :aria-label="alt || undefined"
         :aria-hidden="alt ? undefined : 'true'" focusable="false">
        <circle cx="24" cy="24" r="21" fill="var(--gov-primary)" />
        <circle cx="24" cy="24" r="21" fill="none" stroke="var(--gov-gold)" stroke-width="2" />
        <svg x="9" y="9" width="30" height="30" viewBox="36 7 156 156">
                <ellipse cx="113.9" cy="85" rx="75" ry="75" fill="#d69d36" stroke="none" pointer-events="all"></ellipse>
                <ellipse cx="114.4" cy="85" rx="75" ry="75" fill="none" stroke="#ffffff" stroke-width="2" pointer-events="all"></ellipse>
                <ellipse cx="114.4" cy="85" rx="27" ry="27" fill="none" stroke="#ffffff" stroke-width="2" pointer-events="all"></ellipse>
                <ellipse cx="114.4" cy="85" rx="39" ry="39" fill="none" stroke="#ffffff" stroke-width="2" pointer-events="all"></ellipse>
                <ellipse cx="112.4" cy="85" rx="51" ry="51" fill="none" stroke="#ffffff" stroke-width="2" pointer-events="all"></ellipse>
                <ellipse cx="114.4" cy="85" rx="15" ry="15" fill="#ffffff" stroke="#ffffff" stroke-width="2" pointer-events="all"></ellipse>
                <ellipse cx="114.4" cy="85" rx="63" ry="63" fill="none" stroke="#ffffff" stroke-width="2" pointer-events="all"></ellipse>
                <path d="M 103.79 74.39 L 61.37 31.97" fill="none" stroke="#ffffff" stroke-width="2" stroke-miterlimit="10" pointer-events="stroke"></path>
                <path d="M 109.66 70.77 L 90.68 13.85" fill="none" stroke="#ffffff" stroke-width="2" stroke-miterlimit="10" pointer-events="stroke"></path>
                <path d="M 119.14 70.77 L 138.12 13.85" fill="none" stroke="#ffffff" stroke-width="2" stroke-miterlimit="10" pointer-events="stroke"></path>
                <path d="M 125.01 74.39 L 167.43 31.97" fill="none" stroke="#ffffff" stroke-width="2" stroke-miterlimit="10" pointer-events="stroke"></path>
                <path d="M 128.63 80.26 L 185.55 61.28" fill="none" stroke="#ffffff" stroke-width="2" stroke-miterlimit="10" pointer-events="stroke"></path>
                <path d="M 128.63 89.74 L 185.55 108.72" fill="none" stroke="#ffffff" stroke-width="2" stroke-miterlimit="10" pointer-events="stroke"></path>
                <path d="M 167.43 138.03 L 125.01 95.61" fill="none" stroke="#ffffff" stroke-width="2" stroke-miterlimit="10" pointer-events="stroke"></path>
                <path d="M 138.12 156.15 L 119.14 99.23" fill="none" stroke="#ffffff" stroke-width="2" stroke-miterlimit="10" pointer-events="stroke"></path>
                <path d="M 90.68 156.15 L 109.66 99.23" fill="none" stroke="#ffffff" stroke-width="2" stroke-miterlimit="10" pointer-events="stroke"></path>
                <path d="M 61.37 138.03 L 103.79 95.61" fill="none" stroke="#ffffff" stroke-width="2" stroke-miterlimit="10" pointer-events="stroke"></path>
                <path d="M 100.17 89.74 L 43.25 108.72" fill="none" stroke="#ffffff" stroke-width="2" stroke-miterlimit="10" pointer-events="stroke"></path>
                <path d="M 100.17 80.26 L 43.25 61.28" fill="none" stroke="#ffffff" stroke-width="2" stroke-miterlimit="10" pointer-events="stroke"></path>
        </svg>
    </svg>
</template>
