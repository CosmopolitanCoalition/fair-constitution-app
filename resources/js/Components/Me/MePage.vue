<script setup>
/**
 * Me/MePage — the page of the Me space inside the one frame (lane R1, design public/design/frame).
 *
 * The frame (Layouts/AppShellV2.vue) gives the space, the page name, the back button and the person.
 * This wrapper gives the page only its head: the space eyebrow, ONE h1 and one intro line, and the
 * page's actions at the end of the head. It has no navigation of its own: no second bar, no side
 * list, no breadcrumb. A settings page carries one link back to Settings among its actions.
 *
 * Slots: #intro (one line), #actions (buttons at the end of the head), #tabs (the one local row of
 * tabs or filters a page may keep), #about (the Learn flyout of the frame) and the page body.
 *
 * `compact` gives the short head (a smaller title and tight gaps): a page whose working card must fit the first screen uses it.
 *
 * `settings` keeps the shared form look of the Settings pages (.settings scope of settings.css and
 * surface.css) in one column, so a settings page reads the same as before without its side list.
 */
import { computed, inject, useSlots } from 'vue';
import { claimFrameTitle } from '@/lib/frameTitle.js';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { pathOf, spaceById, spaceOfUrl } from '@/lib/spaces.js';
import { pageById } from '@/registry/surfaces.js';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import LearnContent from '@/Components/Surface/LearnContent.vue';
import ReferenceText from '@/Components/Ui/ReferenceText.vue';

const props = defineProps({
    /** The h1. Without it: the `surface` page prop, then the page registry row named by `page`,
        then the page name the frame shows. A page always has an h1. */
    title: { type: String, default: null },
    /** The id of this page in the page registry, for example 'workspace-tasks'. */
    page: { type: String, default: '' },
    /** A Settings page: one column in the shared settings look, and a link back to Settings. */
    settings: { type: Boolean, default: false },
    /** The registry SurfaceMeta, when a page passes one by hand. */
    surface: { type: Object, default: null },
    /** A short head (a smaller h1, a smaller intro, tight gaps), for a page whose working card must
        start high, such as a step of the provider wizard on a TV-class screen. */
    compact: { type: Boolean, default: false },
});
const { t } = useI18n({ useScope: 'global' });
const slots = useSlots();
const injected = inject('cga:surface', null);
const frameTitle = inject('cga:page-title', null);
const registry = computed(() => { try { return props.page ? pageById(props.page) : null; } catch { return null; } });
claimFrameTitle(() => props.title
    || (props.surface ?? injected?.value)?.title
    || (registry.value ? t(registry.value.labelKey, registry.value.label) : ''));
const pageTitle = computed(() => props.title
    || (props.surface ?? injected?.value)?.title
    || (registry.value ? t(registry.value.labelKey, registry.value.label) : '')
    || frameTitle?.value
    || '');
const page = usePage();
/* The space of the address, as the frame shows it: the guided setup of an organization is in Organizations. */
const space = computed(() => spaceById(spaceOfUrl(page.url ?? '/')) ?? spaceById('me'));
/* The link back to Settings shows on every settings page but Settings itself. */
const backToSettings = computed(() => props.settings && pathOf(page.url ?? '/') !== '/settings');
const hasActions = computed(() => backToSettings.value || !!slots.actions);
</script>

<template>
    <Head :title="pageTitle" />
    <div class="frame-page me-page" :class="['sp-' + space.id, { 'me-page--compact': compact }]">
        <header class="frame-page-head">
            <div class="frame-ph-text">
                <p class="frame-eyebrow"><span class="frame-dotmark" aria-hidden="true"></span>{{ t(space.labelKey, space.label) }}</p>
                <h1>{{ pageTitle }}</h1>
                <p v-if="$slots.intro" class="frame-intro"><ReferenceText><slot name="intro" /></ReferenceText></p>
            </div>
            <div v-if="hasActions" class="frame-card-foot me-page-actions">
                <slot name="actions" />
                <Link v-if="backToSettings" href="/settings" class="btn btn--ghost btn--sm"><Icon name="sliders" size="sm" />{{ t('c_me.all_settings') }}</Link>
            </div>
        </header>

        <LearnContent v-if="$slots.about"><ReferenceText><slot name="about" /></ReferenceText></LearnContent>

        <div v-if="$slots.tabs" class="me-page-tabs"><slot name="tabs" /></div>

        <div v-if="settings" class="settings me-page-settings"><div class="settings-body"><slot /></div></div>
        <div v-else class="me-page-body"><slot /></div>
    </div>
</template>

<style>
/* The Me pages (lane R1). Every value is a shared token, so theme, contrast, scheme, text size and
   the screen class (data-screen) carry through. These rules are read only by pages of the Me space. */

/* A quiet line on any Me page: the muted text colour. */
.me-page .muted { color: var(--gov-fg-muted); }

/* The short head (prop compact): one row, a smaller h1, a smaller intro and tight gaps, so the
   working card starts high on every screen class, a TV with a large root font included. */
.me-page--compact { gap: var(--space-3); }
.me-page--compact .frame-page-head { align-items: center; gap: var(--space-2) var(--space-4); }
.me-page--compact .frame-eyebrow { margin: 0; }
.me-page--compact .frame-page-head h1, [data-screen="tv"] .me-page--compact .frame-page-head h1 { font-size: var(--text-2xl); }
/* The intro is read whole at every width: it wraps and is never cut. */
.me-page--compact .frame-intro { font-size: var(--text-base); margin: 0; }
.me-page--compact .settings.me-page-settings, .me-page--compact .settings-body { gap: var(--space-3); }

/* One column: the settings look without the side list (settings.css gives .settings two columns). */
.me-page .settings.me-page-settings { grid-template-columns: minmax(0, 1fr); }
.me-page-body { display: grid; gap: var(--space-5); min-inline-size: 0; }
.me-page-body > *, .me-page .settings-body > * { min-inline-size: 0; }

/* The cards of the old pages take the card of the design: the shared surface, a round edge, a title. */
.me-page .app-setting-card { background: var(--gov-surface); border: 1px solid var(--gov-border); border-radius: var(--radius-xl); }
[data-theme="hc"] .me-page .app-setting-card { border: 2px solid var(--gov-fg); }
.me-page .app-setting-card > h2 { font-size: var(--text-lg); line-height: 1.3; overflow-wrap: anywhere; }

/* Long words and addresses wrap; nothing is cut off. */
.me-page :is(p, li, td, th, dd, dt, h2, h3, label, .settings-pill) { overflow-wrap: anywhere; }
.me-page pre { white-space: pre-wrap; overflow-wrap: anywhere; font-size: var(--text-sm); }
.me-page img, .me-page video { max-inline-size: 100%; }
.me-prose { white-space: pre-wrap; overflow-wrap: anywhere; }
.me-thumb { object-fit: cover; border-radius: var(--radius-sm); flex: none; }

/* A table becomes stacked rows on a narrow screen (each cell names its column through data-label). */
.me-table { inline-size: 100%; border-collapse: collapse; }
.me-table :is(th, td) { text-align: start; padding: var(--space-2); border-block-start: 1px solid var(--gov-border); vertical-align: top; }
.me-table thead th { border-block-start: 0; color: var(--gov-fg-muted); font-size: var(--text-sm); }
@media (max-width: 40rem) {
  .me-table thead { position: absolute; inline-size: 1px; block-size: 1px; overflow: hidden; clip-path: inset(50%); }
  /* The "Sort" list above the rows does the work of these buttons, so an unseen one takes no focus. */
  .me-table thead .table-sort { visibility: hidden; }
  .me-table, .me-table tbody, .me-table tr, .me-table td, .me-table th { display: block; inline-size: 100%; }
  .me-table tr { border-block-start: 1px solid var(--gov-border); padding-block: var(--space-2); }
  .me-table :is(td, th) { border: 0; padding: var(--space-1) 0; }
  .me-table td[data-label]::before { content: attr(data-label); display: block; font-size: var(--text-xs); color: var(--gov-fg-muted); font-weight: 600; }
}

/* A row whose action sits at the row end; the frame row (frame.css) holds the look. */
.me-row-check { display: flex; align-items: center; gap: var(--space-3); flex: 1; min-inline-size: 0; }
.me-row-check input[type="checkbox"] { inline-size: 1.4rem; block-size: 1.4rem; flex: none; accent-color: var(--gov-gold); }
.me-row-check .checkbox { display: flex; align-items: center; gap: var(--space-3); flex: 1; min-inline-size: 0; font-weight: inherit; }
.me-row-check .frame-row-main { cursor: pointer; }
.frame-row.is-done .frame-row-t { text-decoration: line-through; color: var(--gov-fg-muted); }

/* Forms of the Me pages: one column, pairs side by side where they fit. */
.me-form { display: grid; gap: var(--space-3); max-inline-size: 40rem; }
.me-form-pair { display: grid; gap: var(--space-3); grid-template-columns: repeat(auto-fit, minmax(min(100%, 9rem), 1fr)); }
.me-seg { display: flex; flex-wrap: wrap; gap: var(--space-2); }

/* The one local row of tabs or filters. */
.me-page-tabs { display: flex; gap: var(--space-2); flex-wrap: wrap; align-items: flex-end; }
.me-page-tabs .field { margin: 0; }

/* Tiles of the Me home: a mark and a word, a target a thumb reaches. */
.me-tiles { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--space-3); grid-template-columns: repeat(auto-fill, minmax(min(100%, 11rem), 1fr)); }
.me-tile { display: flex; align-items: center; gap: var(--space-3); min-block-size: calc(var(--frame-target, 2.75rem) * 1.4); padding: var(--space-3); border-radius: var(--radius-lg);
  border: 1px solid var(--gov-border); background: var(--gov-surface-2, var(--gov-surface)); color: var(--gov-fg); text-decoration: none; font-weight: 600; }
.me-tile:hover { border-color: var(--gov-fg-muted); text-decoration: none; }
.me-tile .frame-mk { inline-size: 2.25rem; block-size: 2.25rem; }
.me-counts { display: flex; flex-wrap: wrap; gap: var(--space-2); margin: var(--space-3) 0 0; padding: 0; list-style: none; }

/* Focus is always seen, on every screen class. */
.me-page :is(a, button, input, select, textarea, summary, [tabindex]):focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: var(--focus-ring-offset, 2px); }

/* Small touch screen (1024 x 600): large targets, nothing wider than the screen. */
[data-screen="touch"] .me-page :is(.btn, button, select, input:not([type="checkbox"]):not([type="radio"]), summary) { min-block-size: var(--frame-target); }
[data-screen="touch"] .me-page { max-inline-size: 100%; overflow-x: clip; }

/* TV: readable at three metres, three cards a row, a thick focus ring. */
[data-screen="tv"] .me-page :is(a, button, input, select, textarea, summary, [tabindex]):focus-visible { outline-width: 4px; outline-color: var(--gov-gold); outline-offset: 3px; }
[data-screen="tv"] .me-page :is(.btn, button, select, input:not([type="checkbox"]):not([type="radio"])) { min-block-size: var(--frame-target); }
[data-screen="tv"] .me-tiles { grid-template-columns: repeat(3, minmax(0, 1fr)); }
[data-screen="tv"] .me-page .tv-skip { display: none; }

/* Phone (360 wide): one column. */
@media (max-width: 40rem) {
  .me-page-actions { inline-size: 100%; }
  .me-tiles { grid-template-columns: 1fr 1fr; }
  .me-page .app-setting-card { padding: var(--space-3); }
}
</style>
