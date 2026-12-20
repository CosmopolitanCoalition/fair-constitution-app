<script setup>
/**
 * ShellV2/LearnFlyout — the Learn drawer body (ported from mockups/v3
 * shell-v2.js hydrateLearnDrawer, app-shaped; K-2 payload wired 2026-07-28,
 * V3 synthesis Wave 1 slices L1/L2/L4). The constitutional "why" and deep
 * references live HERE, never in the plain player chrome:
 *
 *   • the authored per-screen education (registry/education.js, GENERATED
 *     from docs/plans/education/K2_CONTENT_*.md): the learn sentence, the
 *     how-to steps (do / detail / cite) in the mockups' sop idiom, and the
 *     "why" callout — all resolved through i18n (c_education.json), with
 *     cite tokens LITERAL in every language;
 *   • "where this fits" — the workflow context this screen takes part in
 *     (registry/flows.js, the 80 flow walkthroughs inverted per screen);
 *   • the surface's machinery — the constitutional forms in play and the
 *     citation (from the injected SurfaceMeta, config/cga/surfaces.php);
 *   • Report an issue → /support/report?ref=<surface id> (the Phase-1 intake);
 *   • Full lessons and the existing video library.
 *
 * Pages without an authored entry fall back to the module-level line
 * (LEARN_BY_MODULE), so the drawer is never empty on any screen.
 */
import { computed, inject } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
// A pure SHA-256 of the same result as @noble/hashes, with no package import (W-0788).
import { sha256hex } from '@/lib/sha256hex.js';
import Icon from '@/Components/Ui/Icon.vue';
import { LEARN_BY_MODULE } from '@/registry/surfaces.js';
import { EDUCATION_BY_SURFACE } from '@/registry/education.js';
import { FLOWS_BY_SURFACE } from '@/registry/flows.js';
import { referenceLabel } from '@/lib/referenceLabels.js';
// Lane learn-text (W-0708, W-0520): Learn text by page row for pages with no authored K-2 entry.
import { PAGES, pageById } from '@/registry/surfaces.js';
import { pageForUrl, pageLearnKeys } from '@/registry/pageLearn.js';
import { setupGuideBySlug, setupGuideHref } from '@/lib/assistantSetup.js';
// Lane GF13: find a guide from any page, and the guides this page places. The frame has no
// search field of its own, so "Find a guide" lives here, in the Learn menu.
import FlowFinder from '@/Components/Flows/FlowFinder.vue';
import PageGuides from '@/Components/Flows/PageGuides.vue';

const { t } = useI18n();
const page = usePage();
const surface = inject('cga:surface', computed(() => page.props.surface ?? null));
const contentTarget = inject('cga:learn-target', null);
const text = (key, fallback) => t('c_learn.ui.' + key, fallback);
const label = (code, name = null) => referenceLabel(code, { name, translate: (key, fallback) => t(key, fallback) });

/* registry/flows.js is GENERATED, so it carries no i18n keys. Its strings live
   in the flows namespace under a key that is a pure function of the text:
   slug(text)_<first 8 hex of sha256(text)>. Keep in sync with
   scripts/i18n/extract_flows.mjs flowsKey(). The raw text is the fallback, so
   the English viewer sees no change. */
function flowsKey(raw) {
    const s = String(raw ?? '').replace(/\s+/g, ' ').trim();
    const slug = s.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 40) || 'step';
    return 'flows.' + slug + '_' + sha256hex(s).slice(0, 8);
}
const flowText = (raw) => (raw ? t(flowsKey(raw), raw) : raw);

/* The authored K-2 payload for this surface, when it exists. */
const education = computed(() => {
    const id = surface.value?.id;
    return (id && EDUCATION_BY_SURFACE[id]) || null;
});

/* Flow participations ("where this fits"), primary first (minStep sort is
   baked into the generated registry). */
const flows = computed(() => {
    const id = surface.value?.id;
    return (id && FLOWS_BY_SURFACE[id]) || [];
});
const primaryFlow = computed(() => flows.value[0] ?? null);
const moreFlows = computed(() => flows.value.slice(1));

/* This screen's step position inside one flow: "3" or "2–4". */
function stepLabel(flow) {
    const ns = flow.steps.map((s) => s.n);
    const lo = Math.min(...ns), hi = Math.max(...ns);
    return lo === hi ? String(lo) : `${lo}–${hi}`;
}
const prevOf = (flow) => flow.steps[0]?.prev ?? null;
const nextOf = (flow) => flow.steps[flow.steps.length - 1]?.next ?? null;

/* Pages without a SurfaceMeta entry (e.g. the support intake) fall back to
   the URL's first segment, mapped onto the registry's module vocabulary. */
const URL_MODULE = {
    civic: 'civic', elections: 'electoral', legislature: 'legislature',
    executive: 'executive', judiciary: 'judiciary', organizations: 'organizations',
    jurisdictions: 'jurisdictions', legislatures: 'jurisdictions', system: 'system',
    federation: 'federation', operator: 'operator', support: 'support',
    economy: 'economy', rooms: 'rooms', learn: 'learn', videos: 'learn',
};
const about = computed(() => {
    const s = surface.value;
    const urlModule = URL_MODULE[String(page.url ?? '/').split('?')[0].split('/')[1] ?? ''];
    const mod = (s?.module && LEARN_BY_MODULE[s.module]) ? s.module
        : (urlModule && LEARN_BY_MODULE[urlModule]) ? urlModule
            : null;
    return mod
        ? t('c_learn.module.' + mod, LEARN_BY_MODULE[mod])
        : t('c_learn.ui.about_fallback', 'A quick guide to this screen.');
});

/* Lane learn-text (W-0708, W-0520): when the surface has no authored entry, the page row found by
   the address gives the Learn text: what the page is for, the steps, what a person cannot do there
   and where to go instead, and the assistant set-up guide when the page names one. */
const pageLearn = computed(() => {
    if (education.value) return null;
    const row = pageForUrl(page.url, PAGES);
    const keys = row ? pageLearnKeys(row.id) : null;
    if (!keys) return null;
    const go = keys.go.map((id) => pageById(id)).filter((p) => p.href);
    const guide = keys.guide ? setupGuideBySlug(keys.guide) : null;
    return { ...keys, go, guide: guide ? { href: setupGuideHref(guide), title: 'c_personal.lrn_g_' + guide.id + '_title' } : null };
});

const forms = computed(() => surface.value?.forms ?? []);
const citation = computed(() => surface.value?.citation ?? null);

const reportHref = computed(() => {
    const ref = surface.value?.id || String(page.url ?? '/').split('?')[0];
    return '/support/report?ref=' + encodeURIComponent(ref);
});

/* LE-3 / W-0449: deep-link the video library chip to this surface's film
   (?v=<id>, preselected by VideoLibraryController). An operator assignment
   (surface.video, from media_surface_videos) wins over the authored registry
   entry; both fall back to the plain library when neither exists. The demo
   note shows only when the authored fallback film stands in for a
   not-yet-recorded lesson film AND no assignment overrides it. */
const assignedVideo = computed(() => surface.value?.video ?? null);
/* Work row W-1023 (the demo data boundary): the general demo recording stands in for a lesson
   film on a demo class box only. On a live box the chip opens the plain library and no demo
   note shows. */
const demoBox = computed(() => {
    const instance = page.props.shellInstance ?? page.props.instance ?? {};
    return instance.demo === true || instance.sandbox === true;
});
const authoredIsDefault = computed(() => education.value?.video?.source === 'default');
const videoHref = computed(() => {
    const authored = authoredIsDefault.value && !demoBox.value ? null : education.value?.video?.id;
    const id = assignedVideo.value?.id || authored;
    return id ? '/videos?v=' + encodeURIComponent(id) : '/videos';
});
const videoIsDefault = computed(() =>
    !assignedVideo.value && authoredIsDefault.value && demoBox.value);
</script>

<template>
    <div class="ld-body">
        <FlowFinder field-id="learn-flow-find" />
        <PageGuides />
        <nav class="cluster" :aria-label="text('resources', 'Learning resources')" style="gap: var(--space-1)">
            <Link class="form-chip" href="/learn"><Icon name="graduation-cap" size="sm" /> {{ text('full_lessons', 'Full lessons') }}</Link>
            <!-- Lane GF4: the guided flows, learnt by doing. -->
            <Link class="form-chip" href="/learn/flows"><Icon name="play" size="sm" /> {{ t('c_flow_launch.link') }}</Link>
            <Link class="form-chip" :href="videoHref"><Icon name="play" size="sm" /> {{ text('video_library', 'Video library') }}</Link>
        </nav>
        <!-- LE-3: honest note when the deep-linked film is the demo fallback. -->
        <p v-if="videoIsDefault" class="gloss ld-video-note">{{ text('lesson_video_demo_note', 'This lesson shows the general demo recording, not a video made for this lesson.') }}</p>
        <!-- The learn sentence (authored) — or the module fallback line. -->
        <p v-if="education" class="ld-learn">{{ t(education.learn) }}</p>
        <p v-else-if="!pageLearn" class="gloss">{{ about }}</p>
        <!-- Lane learn-text (W-0708, W-0520): the Learn text of the page row. -->
        <template v-if="pageLearn">
            <p class="ld-learn">{{ t(pageLearn.learn) }}</p>
            <section v-if="pageLearn.steps.length" class="sop">
                <span class="eyebrow"><Icon name="list-checks" size="sm" /> {{ text('how_to_use', 'How to use this page') }}</span>
                <ol class="sop-steps">
                    <li v-for="(step, i) in pageLearn.steps" :key="i">
                        <span class="sop-do">{{ t(step.do) }}</span>
                        <span class="sop-detail">{{ t(step.detail) }}</span>
                    </li>
                </ol>
            </section>
            <aside class="ld-why">
                <Icon name="flag" size="sm" />
                <p><strong>{{ t('c_personal.lrn_not_title') }}</strong> {{ t(pageLearn.not) }}</p>
            </aside>
            <p v-if="pageLearn.go.length" class="cluster" style="gap: var(--space-1)">
                <span>{{ t('c_personal.lrn_go_title') }}</span>
                <Link v-for="p in pageLearn.go" :key="p.id" class="form-chip" :href="p.href">{{ t(p.labelKey, p.label) }}</Link>
            </p>
            <p v-if="pageLearn.guide" class="cluster" style="gap: var(--space-1)">
                <Link class="form-chip" :href="pageLearn.guide.href"><Icon name="graduation-cap" size="sm" /> {{ t('c_personal.lrn_g_open') }}: {{ t(pageLearn.guide.title) }}</Link>
            </p>
        </template>

        <div v-if="contentTarget" :id="contentTarget.slice(1)" class="ld-page-content"></div>

        <!-- How to use this page — the mockups' sop idiom, verbatim classes. -->
        <section v-if="education && education.steps.length" class="sop">
            <span class="eyebrow"><Icon name="list-checks" size="sm" /> {{ text('how_to_use', 'How to use this page') }}</span>
            <ol class="sop-steps">
                <li v-for="(step, i) in education.steps" :key="i">
                    <span class="sop-do">{{ t(step.do) }}</span>
                    <span class="sop-detail">{{ t(step.detail) }}</span>
                    <span v-if="step.cite" class="citation">{{ step.cite }}</span>
                </li>
            </ol>
        </section>

        <!-- The constitutional why — the half that is never in the chrome. -->
        <aside v-if="education && education.why" class="ld-why">
            <Icon name="scale" size="sm" />
            <p><strong>{{ text('the_why', 'The why:') }}</strong> {{ t(education.why) }}</p>
        </aside>

        <!-- Where this fits — the flow(s) this screen takes part in. -->
        <section v-if="primaryFlow" class="ld-flow">
            <span class="ld-context-h"><Icon name="git-branch" size="sm" /> {{ text('where_this_fits', 'Where this fits') }}</span>
            <div class="ld-flow-row">
                <span class="ld-flow-name">
                    {{ flowText(primaryFlow.wfName) }}
                    <span class="ld-flow-fam">· {{ flowText(primaryFlow.familyLabel) }}</span>
                </span>
                <span class="ld-flow-pos">{{ t('c_learn.ui.step_of', { step: stepLabel(primaryFlow), total: primaryFlow.total }) }}</span>
                <span v-if="prevOf(primaryFlow)" class="ld-flow-adj">{{ t('c_learn.ui.before_this', { step: flowText(prevOf(primaryFlow)) }) }}</span>
                <span v-if="nextOf(primaryFlow)" class="ld-flow-adj">{{ t('c_learn.ui.after_this', { step: flowText(nextOf(primaryFlow)) }) }}</span>
            </div>
            <details v-if="moreFlows.length" class="ld-flow-more">
                <summary>{{ moreFlows.length === 1 ? t('c_learn.ui.also_part_one', { count: moreFlows.length }) : t('c_learn.ui.also_part_many', { count: moreFlows.length }) }}</summary>
                <div v-for="f in moreFlows" :key="f.wf" class="ld-flow-row">
                    <span class="ld-flow-name">{{ flowText(f.wfName) }} <span class="ld-flow-fam">· {{ flowText(f.familyLabel) }}</span></span>
                    <span class="ld-flow-pos">{{ t('c_learn.ui.step_of', { step: stepLabel(f), total: f.total }) }}</span>
                </div>
            </details>
        </section>

        <div v-if="forms.length || citation" class="ld-context">
            <span class="ld-context-h"><Icon name="scale" size="sm" /> {{ text('related_actions', 'Related actions and references') }}</span>
            <p v-if="forms.length" class="cluster" style="gap: var(--space-1)">
                <span v-for="f in forms" :key="f.id ?? f" class="form-chip">{{ label(f.id ?? f, f.name) }}</span>
            </p>
            <p v-if="citation" class="citation">{{ citation }}</p>
        </div>

        <details v-if="surface?.workflows?.length || forms.length || surface?.roles?.length || surface?.clocks?.length" class="ld-flow-more">
            <summary>{{ t('c_references.reference_codes', 'Reference codes') }}</summary>
            <ul>
                <li v-for="wf in surface.workflows || []" :key="wf">{{ label(wf) }} · <code>{{ wf }}</code></li>
                <li v-for="form in forms" :key="form.id ?? form">
                    {{ label(form.id ?? form, form.name) }} · <code>{{ form.id ?? form }}</code>
                    <template v-if="form.alias"> · {{ t('c_references.catalog_reference', 'Catalog reference') }} <code>{{ form.alias }}</code></template>
                </li>
                <li v-for="clock in surface.clocks || []" :key="clock">{{ label(clock) }} · <code>{{ clock }}</code></li>
                <li v-for="role in surface.roles || []" :key="role">{{ label(role) }} · <code>{{ role }}</code></li>
            </ul>
        </details>

        <div class="cluster" style="gap: var(--space-1)">
            <Link class="form-chip form-chip--report" :href="reportHref">
                <Icon name="flag" size="sm" /> {{ text('report_issue', 'Report an issue') }}
            </Link>
        </div>
    </div>
</template>

<style scoped>
/* Scoped on purpose: these blocks belong to the Learn drawer alone, so their
   styling travels with the component instead of widening the shared shell
   CSS (components-v2.css already carries the global .sop/.ld-* idiom). */
.ld-learn {
    color: var(--gov-fg);
    margin: 0;
}
.ld-video-note {
    margin: 0;
    font-size: var(--text-xs);
    color: var(--gov-fg-subtle);
}
.ld-page-content { display: grid; gap: var(--space-3); }
.ld-page-content:empty { display: none; }
.ld-why {
    display: flex;
    gap: var(--space-2);
    align-items: flex-start;
    background: var(--gov-surface);
    border: 1px solid var(--gov-border);
    border-inline-start: 3px solid var(--cc-gold-300);
    border-radius: var(--radius-md);
    padding: var(--space-3);
    color: var(--gov-fg-muted);
    font-size: var(--text-sm);
}
.ld-why .icon { color: var(--cc-gold-300); flex-shrink: 0; margin-block-start: 2px; }
.ld-why p { margin: 0; }
.ld-why strong { color: var(--gov-fg); }
.ld-flow {
    display: flex;
    flex-direction: column;
    gap: var(--space-2);
    border-block-start: 1px solid var(--gov-border);
    padding-block-start: var(--space-3);
}
.ld-flow-row { display: flex; flex-direction: column; gap: 2px; }
.ld-flow-name { color: var(--gov-fg); font-weight: var(--weight-semibold); font-size: var(--text-sm); }
.ld-flow-fam { color: var(--gov-fg-subtle); font-weight: normal; }
.ld-flow-pos { font-family: var(--font-mono); font-size: var(--text-xs); color: var(--gov-fg-muted); }
.ld-flow-adj { font-size: var(--text-xs); color: var(--gov-fg-subtle); }
.ld-flow-more summary {
    cursor: pointer;
    font-size: var(--text-xs);
    color: var(--gov-link);
    width: fit-content;
}
.ld-flow-more .ld-flow-row { margin-block-start: var(--space-2); }
</style>
