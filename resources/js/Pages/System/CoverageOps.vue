<script setup>
import SortedRows from '@/Components/Ui/SortedRows.vue';
import SortTh from '@/Components/Ui/SortTh.vue';
/**
 * System/CoverageOps — the dense build-team drift matrix (design contract:
 * mockups/v3/shared/coverage-ops.html).
 *
 * The row-by-row sibling of /coverage: every registered surface, every registry
 * nav row, and every tour stop, each with its resolution status against the
 * app's ground truth (routes served + surfaces registered, both props). Same
 * verdict, more detail — this is where you find the offending row.
 *
 * Public read (build-team info only), reachable from "For the build team".
 */
import { computed } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import Card from '@/Components/Ui/Card.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import Banner from '@/Components/Ui/Banner.vue';
import { PLAYER_NAV, SITEMAP, TOUR } from '@/registry/surfaces.js';
import { flattenRegistryNav, computeCoverageDrift, NAV_ALLOWLIST } from '@/registry/coverage.js';

defineOptions({ layout: AppShellV2 });

const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    routes: { type: Array, default: () => [] },
    surfaces: { type: Array, default: () => [] },
});

const navRows = computed(() => flattenRegistryNav(PLAYER_NAV, SITEMAP));
const drift = computed(() =>
    computeCoverageDrift({ surfaces: props.surfaces, routes: props.routes, nav: navRows.value, tour: TOUR }),
);

const routeSet = computed(() => new Set(props.routes));
const registryIds = computed(() => new Set(navRows.value.map((n) => n.id)));

const staticPath = (href) => (!href || String(href).startsWith('tour:') ? null : String(href).split('?')[0]);
const isConcrete = (p) => !!p && !p.includes('{');

/* Registry nav rows with a resolution verdict. */
const navMatrix = computed(() =>
    navRows.value.map((n) => {
        const p = staticPath(n.href);
        let status = 'planned';
        if (n.href && String(n.href).startsWith('tour:')) status = 'special';
        else if (p && isConcrete(p)) status = routeSet.value.has(p) ? 'served' : 'dead';
        return { id: n.id, section: n.section, href: n.href, roles: n.roles || null, status };
    }),
);

/* Surfaces with a nav-resolution verdict. */
const surfaceMatrix = computed(() =>
    props.surfaces.map((s) => ({
        ...s,
        navStatus:
            s.nav == null || s.nav === '' ? 'none'
            : registryIds.value.has(s.nav) ? 'resolves'
            : NAV_ALLOWLIST[s.nav] ? 'allowlisted'
            : 'unresolved',
    })),
);

/* The words of a tour stop and its act come from the tour word list (the registry text is the fallback), as on Tour/Index. */
const actKey = (act) => 'c_tour.act.' + act.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '');

/* Tour stops with a route verdict. */
const tourMatrix = computed(() =>
    TOUR.map((stop, i) => {
        const p = staticPath(stop.href);
        return { i: i + 1, act: t(actKey(stop.act), stop.act), title: t('c_tour.stop.' + i + '.title', stop.title), href: stop.href, served: isConcrete(p) && routeSet.value.has(p) };
    }),
);

const sectionKeys = Object.fromEntries(SITEMAP.map((s) => [s.key, s.titleKey]));
const sectionWord = (key) => t(sectionKeys[key] ?? 'c_system.coverage_ops.section_player');
const STATUS_KEYS = {
    served: 'c_system.coverage_ops.served',
    dead: 'c_system.coverage_ops.dead',
    planned: 'c_system.coverage_ops.status_planned',
    special: 'c_system.coverage_ops.status_special',
    resolves: 'c_system.coverage_ops.status_resolves',
    allowlisted: 'c_system.coverage_ops.status_allowlisted',
    unresolved: 'c_system.coverage_ops.status_unresolved',
    none: 'c_system.coverage_ops.status_none',
};
const statusWord = (s) => t(STATUS_KEYS[s]);

const tone = (s) =>
    ({ served: 'success', resolves: 'success', dead: 'danger', unresolved: 'danger', allowlisted: 'info', planned: 'neutral', special: 'info', none: 'neutral' })[s] || 'neutral';
</script>

<template>
    <PageScaffold :surface="surface">
        <template #intro>
            {{ t('c_system.coverage_ops.intro', 'Live proof of coverage, row by row: every surface, every registry nav row, and every tour stop against the routes the app serves. Each build stage turns its scope green before it commits — that green is what "done" means.') }}
        </template>

        <p class="citation"><Link href="/coverage">{{ t('c_system.coverage_ops.back_link', '← back to the coverage dashboard') }}</Link></p>

        <Banner v-if="!drift.ok" tone="emergency" :title="t('c_system.coverage_ops.drift_title', 'Drift detected')">
            {{ t('c_system.coverage_ops.drift_body', '{dead} dead nav link(s) · {tour} dead tour stop(s) · {nav} unresolved surface nav(s).', { named: { dead: drift.deadNavLinks.length, tour: drift.deadTourStops.length, nav: drift.navUnresolved.length } }) }}
        </Banner>
        <Banner v-else tone="info" :title="t('c_system.coverage_ops.all_resolve_title', 'All rows resolve')">
            {{ t('c_system.coverage_ops.all_resolve_body', 'Every registry row, tour stop, and surface nav resolves against the running app.') }}
        </Banner>

        <!-- ─────────────────────────────── registry nav rows ── -->
        <Card as="section" :title="t('c_system.coverage_ops.nav_rows_title', 'Registry nav rows → routes')">
            <!-- W-0338: these tables scroll sideways at narrow widths; the wrapper is a named, focusable region. -->
            <div class="table-wrap" tabindex="0" role="region" :aria-label="t('c_system.coverage_ops.nav_rows_region', 'Registry nav rows (scrollable)')">
                <SortedRows :rows="navMatrix" :pick="false" v-slot="{ rows: sortedRows, sort: tableSort }"><table class="table">
                    <thead><tr><SortTh :sort="tableSort" col="id">{{ t('c_system.coverage_ops.col_id', 'ID') }}</SortTh><SortTh :sort="tableSort" col="section" :value="(r) => sectionWord(r.section)">{{ t('c_system.coverage_ops.col_section', 'Section') }}</SortTh><SortTh :sort="tableSort" col="href">{{ t('c_system.coverage_ops.col_href', 'Href') }}</SortTh><SortTh :sort="tableSort" col="roles" :value="(r) => (r.roles ? r.roles.join('/') : null)">{{ t('c_system.coverage_ops.col_roles', 'Roles') }}</SortTh><SortTh :sort="tableSort" col="status" :value="(r) => statusWord(r.status)">{{ t('c_system.coverage_ops.col_status', 'Status') }}</SortTh></tr></thead>
                    <tbody>
                        <tr v-for="r in sortedRows" :key="r.section + ':' + r.id">
                            <td class="mono" data-no-i18n>{{ r.id }}</td>
                            <td>{{ sectionWord(r.section) }}</td>
                            <td class="mono" data-no-i18n>{{ r.href ?? noneWord() }}</td>
                            <td class="mono" data-no-i18n>{{ r.roles ? r.roles.join('/') : noneWord() }}</td>
                            <td><StatusBadge :tone="tone(r.status)">{{ statusWord(r.status) }}</StatusBadge></td>
                        </tr>
                    </tbody>
                </table></SortedRows>
            </div>
        </Card>

        <!-- ─────────────────────────────── surfaces → nav ── -->
        <Card as="section" :title="t('c_system.coverage_ops.surfaces_title', 'Registered surfaces → menu id (SurfaceMeta::ids())')">
            <div class="table-wrap" tabindex="0" role="region" :aria-label="t('c_system.coverage_ops.surfaces_region', 'Registered surfaces (scrollable)')">
                <SortedRows :rows="surfaceMatrix" :pick="false" v-slot="{ rows: sortedRows, sort: tableSort }"><table class="table">
                    <thead><tr><SortTh :sort="tableSort" col="id">{{ t('c_system.coverage_ops.col_surface_id', 'Surface id') }}</SortTh><SortTh :sort="tableSort" col="module">{{ t('c_system.coverage_ops.col_module', 'Module') }}</SortTh><SortTh :sort="tableSort" col="nav">{{ t('c_system.coverage_ops.col_nav', 'Nav') }}</SortTh><SortTh :sort="tableSort" col="navStatus" :value="(s) => statusWord(s.navStatus)">{{ t('c_system.coverage_ops.col_status', 'Status') }}</SortTh></tr></thead>
                    <tbody>
                        <tr v-for="s in sortedRows" :key="s.id">
                            <td class="mono" data-no-i18n>{{ s.id }}</td>
                            <td class="mono" data-no-i18n>{{ s.module ?? noneWord() }}</td>
                            <td class="mono" data-no-i18n>{{ s.nav ?? noneWord() }}</td>
                            <td><StatusBadge :tone="tone(s.navStatus)">{{ statusWord(s.navStatus) }}</StatusBadge></td>
                        </tr>
                    </tbody>
                </table></SortedRows>
            </div>
        </Card>

        <!-- ─────────────────────────────── tour stops → routes ── -->
        <Card as="section" :title="t('c_system.coverage_ops.tour_title', 'Tour stops → routes')">
            <div class="table-wrap" tabindex="0" role="region" :aria-label="t('c_system.coverage_ops.tour_region', 'Tour stops (scrollable)')">
                <SortedRows :rows="tourMatrix" :pick="false" v-slot="{ rows: sortedRows, sort: tableSort }"><table class="table">
                    <thead><tr><SortTh :sort="tableSort" col="i">{{ t('c_system.coverage_ops.col_hash', '#') }}</SortTh><SortTh :sort="tableSort" col="act">{{ t('c_system.coverage_ops.col_act', 'Act') }}</SortTh><SortTh :sort="tableSort" col="title">{{ t('c_system.coverage_ops.col_stop', 'Stop') }}</SortTh><SortTh :sort="tableSort" col="href">{{ t('c_system.coverage_ops.col_href', 'Href') }}</SortTh><SortTh :sort="tableSort" col="served">{{ t('c_system.coverage_ops.col_status', 'Status') }}</SortTh></tr></thead>
                    <tbody>
                        <tr v-for="row in sortedRows" :key="row.i">
                            <td class="mono" data-no-i18n>{{ row.i }}</td>
                            <td>{{ row.act }}</td>
                            <td>{{ row.title }}</td>
                            <td class="mono" data-no-i18n>{{ row.href }}</td>
                            <td><StatusBadge :tone="row.served ? 'success' : 'danger'">{{ row.served ? t('c_system.coverage_ops.served') : t('c_system.coverage_ops.dead') }}</StatusBadge></td>
                        </tr>
                    </tbody>
                </table></SortedRows>
            </div>
        </Card>
    </PageScaffold>
</template>

<style scoped>
/* Each table scrolls in its own frame, so the whole frame is on the screen when the Tab key reaches it. */
.table-wrap { max-block-size: 70vh; overflow: auto; }
</style>
