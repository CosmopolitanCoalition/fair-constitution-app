<script setup>
/**
 * Jurisdictions/Browse — walk the tree of places in the one frame (lane R4).
 *
 * One level at a time: the places inside the current place (or the worlds at the
 * root), a name search inside that level, and the walk trail back up. Each row opens
 * the place, goes one level deeper, or opens its legislative maps. On a box that does
 * not keep the community record, the linked nodes' communities show instead (lane
 * which-box, W-0550). Props and endpoints are unchanged.
 */
import { computed, ref, watch } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import AdmChip from '@/Components/Ui/AdmChip.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
// Lane which-box (W-0550): the notice and the box indicator for a box that does not keep the community record.
import NodeSourceNotice from '@/Components/Node/NodeSourceNotice.vue';

defineOptions({ layout: AppShellV2 });
const props = defineProps({
    places: { type: Object, required: true },
    parent: { type: Object, default: null },
    jurisdictionContext: { type: Object, default: null },
    filters: { type: Object, default: () => ({}) },
    scope: { type: String, default: null },
    // Lane which-box (W-0550): set when this box does not keep the community record. Null otherwise.
    node_source: { type: Object, default: null },
});
const { t, n } = useI18n({ useScope: 'global' });
const page = usePage();
const search = ref(props.filters?.search ?? '');
const loading = ref(false);
watch(() => props.filters?.search, value => { search.value = value ?? ''; });
const home = computed(() => page.props.homeJurisdiction?.current);
const chain = computed(() => props.jurisdictionContext?.chain ?? []);
const title = computed(() => props.parent ? t('places.inside', { name: props.parent.name }) : t('places.worlds'));
const parentBrowse = computed(() => {
    const ancestor = chain.value.at(-2);
    return ancestor ? `/jurisdictions?parent=${encodeURIComponent(ancestor.slug)}` : '/jurisdictions?scope=roots';
});
const browseHref = place => `/jurisdictions?parent=${encodeURIComponent(place.slug)}`;
const overviewHref = place => `/jurisdictions/${encodeURIComponent(place.slug)}`;
const levelWord = place => t(`places.level_${Math.min(Number(place.adm_level) || 0, 6)}`);
// Lane which-box (W-0550): the public summary of one community from a linked node, opened on request.
const summaries = ref({});
const sumOf = c => summaries.value[`${c.node?.server_id}:${c.id}`] || null;
async function showSummary(c) {
    const key = `${c.node?.server_id}:${c.id}`;
    if (summaries.value[key]?.summary) { summaries.value = { ...summaries.value, [key]: null }; return; }
    summaries.value = { ...summaries.value, [key]: { busy: true } };
    try {
        const r = await fetch(`/settings/runs-where/communities/${c.id}?node=${encodeURIComponent(c.node?.server_id || '')}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        const j = r.ok ? await r.json() : null;
        summaries.value = { ...summaries.value, [key]: j?.ok ? { summary: j.summary } : { failed: true } };
    } catch { summaries.value = { ...summaries.value, [key]: { failed: true } }; }
}
function findPlaces() {
    router.get('/jurisdictions', {
        parent: props.parent?.slug,
        scope: props.scope || undefined,
        search: search.value.trim() || undefined,
    }, { preserveState: true, preserveScroll: true, onStart: () => { loading.value = true; }, onFinish: () => { loading.value = false; } });
}
</script>

<template>
    <CivicPage :title="title" :area="t('c_civic_frame.area_places')">
        <template #intro>{{ t('places.intro') }}</template>
        <template #actions>
            <Link v-if="home?.slug" :href="overviewHref(home)" class="btn btn--primary">{{ t('places.my_place') }}</Link>
            <Link href="/jurisdictions" class="btn btn--ghost">{{ t('places.browse_world') }}</Link>
            <Link v-if="page.props.auth?.user?.is_operator" href="/jurisdictions?view=operations" class="btn btn--ghost">{{ t('places.host_registry') }}</Link>
        </template>

        <!-- Lane which-box (W-0550): this box does not keep the community record. -->
        <template v-if="node_source">
            <NodeSourceNotice :source="node_source" />
            <FrameCard v-if="node_source.state === 'linked'" :title="title">
                <ul v-if="node_source.communities.length" class="frame-list">
                    <li v-for="c in node_source.communities" :key="`${c.node?.server_id}:${c.id}`">
                        <div class="frame-row ra-row">
                            <span class="civ-row-mark" aria-hidden="true"><Icon name="globe" size="sm" /></span>
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ c.name }}</span>
                                <span class="frame-row-s">{{ t('c_personal.wbx_from_node', { node: c.node?.name || '' }) }}</span>
                                <span v-if="sumOf(c)?.busy" class="frame-row-s" role="status">{{ t('c_personal.wbx_summary_loading') }}</span>
                                <span v-else-if="sumOf(c)?.failed" class="frame-row-s" role="status">{{ t('c_personal.wbx_summary_failed') }}</span>
                                <template v-else-if="sumOf(c)?.summary">
                                    <span v-if="sumOf(c).summary.parent" class="frame-row-s">{{ t('c_personal.wbx_summary_parent', { name: sumOf(c).summary.parent }) }}</span>
                                    <span v-if="sumOf(c).summary.population" class="frame-row-s">{{ t('places.population', { count: n(Number(sumOf(c).summary.population)) }) }}</span>
                                    <ul class="ra-sum"><li v-for="(r, i) in sumOf(c).summary.records" :key="i">{{ r.title }}</li></ul>
                                </template>
                            </span>
                            <span class="frame-row-end">
                                <button type="button" class="btn btn--secondary btn--sm" :aria-expanded="sumOf(c)?.summary ? 'true' : 'false'" @click="showSummary(c)">{{ t('c_personal.wbx_summary') }}</button>
                            </span>
                        </div>
                    </li>
                </ul>
                <EmptyState v-else icon="globe" :title="t('c_personal.wbx_linked_empty')" />
            </FrameCard>
        </template>
        <template v-else>
            <FrameCard :title="t('c_civic_frame.ra_br_find')">
                <!-- The walk through the tree: this is the list's own position, one link per level. -->
                <nav v-if="chain.length" class="ra-trail" :aria-label="t('places.trail')">
                    <Link href="/jurisdictions?scope=roots">{{ t('places.worlds') }}</Link>
                    <template v-for="place in chain" :key="place.id">
                        <Icon name="chevron-right" size="sm" class="civ-row-chev" aria-hidden="true" />
                        <Link :href="browseHref(place)" :aria-current="place.id === parent?.id ? 'location' : undefined">{{ place.name }}</Link>
                    </template>
                </nav>
                <div v-if="parent" class="civ-actions ra-gap">
                    <Link :href="parentBrowse" class="btn btn--ghost btn--sm"><Icon name="arrow-up" size="sm" /> {{ t('places.up') }}</Link>
                    <Link :href="overviewHref(parent)" class="btn btn--secondary btn--sm">{{ t('places.open_place', { name: parent.name }) }}</Link>
                    <Link :href="`${overviewHref(parent)}/map`" class="btn btn--ghost btn--sm"><Icon name="map" size="sm" /> {{ t('places.boundary_map') }}</Link>
                </div>
                <form class="civ-form ra-gap" role="search" @submit.prevent="findPlaces">
                    <label class="field">
                        <span class="field-label">{{ parent ? t('places.search_inside', { name: parent.name }) : t('places.search_worlds') }}</span>
                        <input id="place-name" v-model="search" class="field-input" type="search" maxlength="120" :placeholder="t('places.name_placeholder')" />
                    </label>
                    <div class="civ-actions">
                        <Btn type="submit" variant="primary" :disabled="loading">{{ t('places.search') }}</Btn>
                        <Btn v-if="filters?.search" type="button" variant="ghost" @click="search = ''; findPlaces()">{{ t('places.clear') }}</Btn>
                    </div>
                </form>
            </FrameCard>

            <FrameCard :title="title">
                <div :aria-busy="loading ? 'true' : 'false'">
                    <ul v-if="places.data.length" class="frame-list">
                        <li v-for="place in places.data" :key="place.id">
                            <div class="frame-row ra-row">
                                <span class="frame-row-main">
                                    <Link :href="overviewHref(place)" class="frame-row-t">{{ place.name }}</Link>
                                    <span class="frame-row-s ra-meta">
                                        <AdmChip :level="place.adm_level" :label="levelWord(place)" />
                                        <span>{{ place.population > 0 ? t('places.population', { count: n(Number(place.population)) }) : t('places.population_unknown') }}</span>
                                    </span>
                                </span>
                                <span class="frame-row-end ra-end">
                                    <Link v-if="place.legislature_id" :href="`/legislatures/${place.legislature_id}/districts`" class="btn btn--ghost btn--sm">
                                        <Icon name="map" size="sm" /> {{ t('places.legislative_maps') }}
                                    </Link>
                                    <Link v-if="place.has_children" :href="browseHref(place)" class="btn btn--secondary btn--sm">
                                        {{ t('places.explore_inside') }} <Icon name="chevron-right" size="sm" />
                                    </Link>
                                    <Link v-else :href="overviewHref(place)" class="btn btn--secondary btn--sm">{{ t('places.open') }}</Link>
                                </span>
                            </div>
                        </li>
                    </ul>
                    <EmptyState v-else icon="globe" :title="filters?.search ? t('places.no_matches') : t('places.no_children')" :body="filters?.search ? t('places.try_name') : t('places.leaf_hint')">
                        <Link v-if="parent" :href="overviewHref(parent)" class="btn btn--secondary">{{ t('places.open_place', { name: parent.name }) }}</Link>
                    </EmptyState>
                </div>

                <nav v-if="places.prev_page_url || places.next_page_url" class="civ-actions frame-card-foot ra-pages" :aria-label="t('places.pagination')">
                    <Link v-if="places.prev_page_url" :href="places.prev_page_url" class="btn btn--secondary">{{ t('places.previous') }}</Link>
                    <span class="civ-note">{{ t('places.page', { number: places.current_page }) }}</span>
                    <Link v-if="places.next_page_url" :href="places.next_page_url" class="btn btn--secondary">{{ t('places.next') }}</Link>
                </nav>
            </FrameCard>
        </template>
    </CivicPage>
</template>

<style scoped>
.ra-gap { margin-block-start: var(--space-3); }
.ra-trail { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); overflow-wrap: anywhere; }
.ra-trail [aria-current] { font-weight: 700; }
.ra-row { flex-wrap: wrap; }
.ra-meta { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); }
.ra-end { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); }
.ra-pages { justify-content: center; }
.ra-sum { margin: var(--space-1) 0 0; padding-inline-start: var(--space-4); color: var(--gov-fg-muted); font-size: var(--text-sm); }
.frame-row-main { min-inline-size: 0; overflow-wrap: anywhere; flex: 1 1 14rem; }
</style>
