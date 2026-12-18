<script setup>
/**
 * System/Accessibility — the accessibility statement (design contract:
 * mockups/v3/shared/accessibility.html).
 *
 * Surface id `shared/accessibility` (module `shared`) — matches the mockup
 * CGA_PAGE id and the authored Learn copy in registry/education.js, so the
 * Learn drawer resolves. Routed at /system/accessibility (public read) — the
 * footer's Accessibility link and every `· as implemented` citation can
 * appear before sign-in, so this honest public document must be reachable
 * without a session.
 *
 * READ-ONLY. This records the accessibility contract of the app and the
 * limitations that are still open. (The mockup-era limitations were removed
 * in the one-frame pass: the app is translated and its maps are live.)
 */
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import { Link } from '@inertiajs/vue3';
import CivicPage from '@/Components/Community/CivicPage.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';

defineOptions({ layout: AppShellV2 });

const { t } = useI18n();

defineProps({
    surface: { type: Object, required: true },
});

/* What is built in: one row per commitment, with the standard it meets. */
const BUILT_IN = [
    { label: ['c_system.accessibility.keyboard_label', 'Keyboard.'], body: ['c_system.accessibility.keyboard_body', 'Every interaction works without a pointer: a skip link is the first focusable element on every page, header menus are native disclosure widgets (Escape closes them), the ranked ballot uses move buttons rather than drag-only ordering, and flow walkthroughs are plain buttons and links.'], cite: 'WCAG 2.1.1 · 2.1.2 · 2.4.1 · 2.5.7' },
    { label: ['c_system.accessibility.focus_label', 'Visible focus.'], body: ['c_system.accessibility.focus_body', 'A 3-pixel gold ring marks focus on every control; under Windows contrast themes the same outline renders in the system highlight color. Sticky chrome reserves scroll padding so the focused element is never hidden behind it.'], cite: 'WCAG 2.4.7 · 2.4.11 · 2.4.13' },
    { label: ['c_system.accessibility.reflow_label', 'Reflow.'], body: ['c_system.accessibility.reflow_body', 'Layouts hold from 320 CSS pixels (and at 400% zoom) through phone, tablet, and large monitors, portrait or landscape, with no horizontal scrolling and no orientation lock.'], cite: 'WCAG 1.3.4 · 1.4.4 · 1.4.10' },
    { label: ['c_system.accessibility.touch_label', 'Touch targets.'], body: ['c_system.accessibility.touch_body', 'Interactive elements are at least 24×24 CSS pixels including the compact chip controls.'], cite: 'WCAG 2.5.8' },
    { label: ['c_system.accessibility.structure_label', 'Structure.'], body: ['c_system.accessibility.structure_body', 'Every page declares its language, carries a unique title, one h1, ordered heading levels, and the full landmark set (banner, navigation, main, contentinfo); status updates are announced through a persistent polite live region.'], cite: 'WCAG 1.3.1 · 2.4.2 · 3.1.1 · 4.1.3' },
    { label: ['c_system.accessibility.i18n_label', 'Internationalization.'], own: 'c_civic_frame.rc_ax_i18n', cite: 'WCAG 3.1.1 · 3.1.2 · UAX #9' },
    { label: ['c_system.accessibility.offline_label', 'Offline-capable.'], body: ['c_system.accessibility.offline_body', 'Fonts are self-hosted (SIL OFL 1.1) and no resource loads from any external service — the site runs fully on a LAN with no internet access, on low-power hardware.'], cite: '' },
];
const sys = (pair) => t(pair[0], pair[1]);
</script>

<template>
    <CivicPage :surface="surface">
        <template #intro>{{ t('c_civic_frame.rc_ax_intro') }}</template>
        <template #actions>
            <Link href="/support/report?ref=shared/accessibility" class="btn btn--secondary">{{ t('c_system.accessibility.feedback_report', 'file an accessibility report') }}</Link>
        </template>

        <p class="civ-note" data-no-i18n>WCAG 2.2 AA · EN 301 549</p>

        <!-- ─────────────────────────────────────── what is built in ── -->
        <FrameCard :title="t('c_system.accessibility.builtin_title', 'What is built in')">
            <dl class="civ-facts ax-facts">
                <template v-for="item in BUILT_IN" :key="item.label[0]">
                    <dt>{{ sys(item.label) }}</dt>
                    <dd>{{ item.own ? t(item.own) : sys(item.body) }}<span v-if="item.cite" class="civ-note ax-cite" data-no-i18n>{{ item.cite }}</span></dd>
                </template>
                <dt>{{ t('c_system.accessibility.contrast_label', 'Contrast.') }}</dt>
                <dd>
                    {{ t('c_system.accessibility.contrast_body_a', 'Text and interface colors are token-pairs checked against the AA ratios (4.5:1 text, 3:1 components); the quiet text tiers step up automatically under') }} <code data-no-i18n>prefers-contrast: more</code>{{ t('c_system.accessibility.contrast_body_b', '. Color never carries meaning alone — every status pairs a label or icon with its hue, and the map layers use the Wong colorblind-safe palette.') }}
                    <span class="civ-note ax-cite" data-no-i18n>WCAG 1.4.1 · 1.4.3 · 1.4.11</span>
                </dd>
                <dt>{{ t('c_system.accessibility.motion_label', 'Motion.') }}</dt>
                <dd>
                    {{ t('c_system.accessibility.motion_body_a', 'Animations are sub-300ms, nothing flashes, and') }} <code data-no-i18n>prefers-reduced-motion</code> {{ t('c_system.accessibility.motion_body_b', 'disables all non-essential transitions.') }}
                    <span class="civ-note ax-cite" data-no-i18n>WCAG 2.3.1 · 2.3.3</span>
                </dd>
            </dl>
        </FrameCard>

        <!-- ─────────────────────────────────────── known limitations ── -->
        <FrameCard :title="t('c_system.accessibility.limits_title', 'Known limitations')">
            <ul class="ax-list">
                <li>{{ t('c_civic_frame.rc_ax_limit_translation') }}</li>
                <li>{{ t('c_civic_frame.rc_ax_limit_testing') }}</li>
            </ul>
        </FrameCard>

        <!-- ─────────────────────────────────────────────── feedback ── -->
        <FrameCard :title="t('c_system.accessibility.feedback_title', 'Feedback')">
            <p>{{ t('c_civic_frame.rc_ax_feedback') }}</p>
            <div class="civ-actions frame-card-foot">
                <Link href="/support/report?ref=shared/accessibility" class="btn btn--secondary btn--sm">{{ t('c_system.accessibility.feedback_report', 'file an accessibility report') }}</Link>
                <a href="https://www.cosmopolitancoalition.org" class="btn btn--ghost btn--sm" rel="external noopener">{{ t('c_system.accessibility.feedback_coalition', 'Cosmopolitan Coalition') }}</a>
            </div>
            <p class="civ-note frame-card-foot">
                {{ t('c_system.accessibility.feedback_cite', 'Voting and candidacy require nothing beyond living in the place you are voting in — the interface must not add barriers the constitution forbids · Art. I') }}
            </p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.ax-cite { display: block; }
.ax-list { margin: 0; padding-inline-start: var(--space-5); display: flex; flex-direction: column; gap: var(--space-2); }
</style>
