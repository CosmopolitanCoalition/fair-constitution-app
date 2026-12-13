<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Shell/AppFooter — .app-footer with the page's constitutional citation,
 * instance identity, the audit-chain chip, and the site-wide help links
 * (V3 synthesis S5, per the mockup footer: Accessibility + Report an issue
 * carrying ?ref=<surface> so the intake knows which screen it came from).
 *
 * The surface is INJECTED (both shells `provide('cga:surface', …)`) rather
 * than threaded as a prop, so the links ride every page of both shells with
 * no shell edits. Accessibility now links to /system/accessibility (the page
 * landed in Wave 2); Report-an-issue carries ?ref=<surface>.
 */
import { computed, inject } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import ReferenceText from '@/Components/Ui/ReferenceText.vue';

const props = defineProps({
    collapseOnMobile: { type: Boolean, default: false },
    /** The surface's constitutional citation line (mono). */
    citation: { type: String, default: null },
    /** { host, authoritativeFor } */
    instance: { type: Object, required: true },
    /** Latest audit-chain sequence number; chip hidden when null. */
    auditSeq: { type: Number, default: null },
});

const { t } = useI18n({ useScope: 'global' });

const instanceLine = computed(() =>
    t('c_gap_shell_operator.app_footer.instance_line', {
        host: props.instance.host,
        authoritativeFor: props.instance.authoritativeFor,
    }),
);

/* Which screen a report arrives from. Surface id when the page ships one;
   the path otherwise — the intake wants a hint, not a guarantee. */
const surface = inject('cga:surface', null);
const reportHref = computed(() => {
    const ref =
        surface?.value?.id ??
        (typeof window !== 'undefined' ? window.location.pathname : 'page');
    return `/support/report?ref=${encodeURIComponent(ref)}`;
});
</script>

<template>
    <footer class="app-footer" :class="{ 'app-footer--collapsible': collapseOnMobile }">
        <details v-if="collapseOnMobile" class="footer-mobile-help">
            <summary>{{ t('c_navigation.site_help', 'Help & site information') }}</summary>
            <div class="footer-mobile-help-content">
                <a href="/system/app">{{ t('c_app.settings', 'App & permissions') }}</a>
                <a href="/system/accessibility">{{ t('c_gap_shell_operator.app_footer.accessibility', 'Accessibility') }}</a>
                <a :href="reportHref">{{ t('c_gap_shell_operator.app_footer.report_issue', 'Report an issue') }}</a>
                <span v-if="citation" class="footer-citation"><ReferenceText>{{ citation }}</ReferenceText></span>
                <span class="footer-instance">{{ instanceLine }}</span>
                <span v-if="auditSeq !== null">{{ t('footer.audit', { n: localeFmt.number(auditSeq) }) }}</span>
            </div>
        </details>
        <div class="footer-standard">
        <span v-if="citation" class="footer-citation"><ReferenceText>{{ citation }}</ReferenceText></span>
        <span class="header-spacer"></span>
        <slot />
        <a href="/system/app">{{ t('c_app.settings', 'App & permissions') }}</a>
        <!-- Accessibility statement — the page landed in Wave 2 (/system/accessibility). -->
        <a href="/system/accessibility">{{ t('c_gap_shell_operator.app_footer.accessibility', 'Accessibility') }}</a>
        <a :href="reportHref"><Icon name="flag" size="sm" /> {{ t('c_gap_shell_operator.app_footer.report_issue', 'Report an issue') }}</a>
        <span class="footer-instance">{{ instanceLine }}</span>
        <span v-if="auditSeq !== null" class="audit-chip">
            {{ t('footer.audit', { n: localeFmt.number(auditSeq) }) }}
            <Icon name="check" size="sm" :label="t('c_gap_shell_operator.app_footer.verified', 'verified')" />
        </span>
        </div>
    </footer>
</template>

<style scoped>
.footer-standard { display: contents; }
.footer-mobile-help { display: none; }
@media (max-width: 64rem) {
    .app-footer--collapsible { position: relative; padding-block: 0; }
    .app-footer--collapsible > .footer-standard { display: none; }
    .footer-mobile-help { display: block; inline-size: 100%; }
    .footer-mobile-help summary { min-block-size: 44px; align-content: center; cursor: pointer; }
    .footer-mobile-help-content { position: absolute; inset-inline: 0; inset-block-end: 100%; z-index: 1100; display: grid; gap: .75rem; padding: 1rem; max-block-size: 60dvh; overflow-y: auto; background: var(--gov-surface); border: 1px solid var(--gov-border); box-shadow: 0 -4px 16px color-mix(in oklch, var(--cc-black) 27%, transparent); }
    .footer-mobile-help-content a { min-block-size: 44px; }
}
</style>
