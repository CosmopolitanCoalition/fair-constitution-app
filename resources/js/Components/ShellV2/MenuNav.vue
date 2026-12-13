<script setup>
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import { PLAYER_NAV, SITEMAP, pageById } from '@/registry/surfaces.js';
import { useTour } from '@/composables/useTour.js';
import { useAssistant } from '@/composables/useAssistant.js';
import { kitAllows } from '@/lib/nodeKits.js';

const props = defineProps({
    roles: { type: Array, default: () => [] },
    currentNavId: { type: String, default: null },
    sandbox: { type: Boolean, default: false },
    setupIncomplete: { type: Boolean, default: false },
});
const page = usePage();
const instance = computed(() => page.props.shellInstance ?? page.props.instance ?? {});
const { t } = useI18n();
const { active: tourActive, toggle: toggleTour } = useTour();
const { isOpen: assistantOpen, toggle: toggleAssistant } = useAssistant();
// A kit that is switched off on this node has no menu entries (W-0533).
const kitOn = item => kitAllows(item.href, page.props.nodeKits?.off_paths);
const playerNav = computed(() => PLAYER_NAV.filter(kitOn));
const sections = computed(() => SITEMAP.filter(s => !['node', 'build-team'].includes(s.key)).map(s => ({
    ...s,
    // Primary destinations and shortcuts already have a home above. Unbuilt
    // routes remain in the development inventory, outside player navigation.
    items: s.items.filter(i => i.href && i.href !== 'tour:start' && !PLAYER_NAV.some(p => p.id === i.id)
        && !['legislatures', 'role-explorer'].includes(i.id) && kitOn(i)),
})).filter(s => s.items.length));
const hostSections = computed(() => SITEMAP.filter(s => ['node', 'build-team'].includes(s.key)).map(s => ({
    ...s, items: s.items.filter(i => i.href && (!i.sandbox || instance.value.localTools === true)
        && (s.key !== 'node' || ['setup-wizard', 'operator-home'].includes(i.id))),
})));
// Two pages of the full map that also show as shortcuts. Their addresses come from the registry.
const shortcuts = ['legislatures', 'role-explorer'].map(pageById);
// Every page names the key of its own label (registry/surfaces.js).
const label = item => t(item.labelKey ?? 'c_navigation.' + item.id, item.label);
function target(item) {
    const place = page.props.jurisdictionContext?.current?.id;
    const scoped = ['/rooms', '/explore', '/civic/square', '/civic/halls', '/civic/petitions', '/civic/commons/square', '/civic/commons/halls',
        '/elections', '/elections/open-ballot', '/elections/candidacy', '/elections/ranked-ballot', '/elections/results', '/organizations'];
    return place && scoped.includes(item.href) ? item.href + '?jurisdiction=' + encodeURIComponent(place) : item.href;
}
function allowed(item) {
    return kitOn(item) && (!props.setupIncomplete || ['/setup', '/jurisdictions', '/learn', '/operator', '/support', '/explore']
        .some(p => item.href === p || item.href.startsWith(p + '/') || item.href.startsWith(p + '?')));
}
</script>

<template>
    <nav class="sidebar-nav" :aria-label="t('c_navigation.primary', 'Primary')">
        <div class="sidebar-section player-destinations">
            <template v-for="item in playerNav" :key="item.id">
                <Link v-if="allowed(item)" class="sidebar-link" :href="target(item)"
                      :aria-current="currentNavId === item.id ? 'page' : undefined">
                    <Icon :name="item.icon" size="sm" />{{ label(item) }}
                </Link>
                <span v-else class="sidebar-link sidebar-link--disabled" aria-disabled="true">
                    <Icon :name="item.icon" size="sm" />{{ label(item) }}
                    <small>{{ t('c_navigation.after_setup', 'Available after setup') }}</small>
                </span>
            </template>
        </div>
        <div class="sidebar-section">
            <button type="button" class="sidebar-link sidebar-link--btn" :aria-pressed="assistantOpen" aria-controls="assistant-input" @click="toggleAssistant">
                <Icon name="message-square" size="sm" />{{ t('c_navigation.assistant', 'Assistant') }}
            </button>
            <Link v-for="item in shortcuts.filter(allowed)" :key="item.id" class="sidebar-link" :href="target(item)">
                <Icon :name="item.icon" size="sm" />{{ label(item) }}
            </Link>
            <button type="button" class="sidebar-link sidebar-link--btn" :aria-pressed="tourActive" @click="toggleTour">
                <Icon name="graduation-cap" size="sm" />
                {{ tourActive ? t('c_navigation.end_tour', 'End guided tour') : t('c_navigation.tour', 'Guided tour') }}
            </button>
        </div>
        <details class="sidebar-more">
            <summary class="sidebar-title eyebrow">{{ t('c_navigation.browse', 'Browse activities') }}<Icon name="chevron-down" size="sm" /></summary>
            <details v-for="section in sections" :key="section.key" class="activity-section">
                <summary class="sidebar-title">{{ t(section.titleKey, section.title) }}<Icon name="chevron-down" size="sm" /></summary>
                <Link v-for="item in section.items.filter(allowed)" :key="item.id" class="sidebar-link" :href="target(item)">
                    <Icon :name="item.icon" size="sm" />{{ label(item) }}
                </Link>
            </details>
        </details>
        <details class="sidebar-more">
            <summary class="sidebar-title eyebrow">{{ t('c_navigation.host', 'Host & development') }}<Icon name="chevron-down" size="sm" /></summary>
            <div v-for="section in hostSections" :key="section.key" class="sidebar-section">
                <span class="sidebar-title">{{ t(section.titleKey, section.title) }}</span>
                <Link v-for="item in section.items" :key="item.id" class="sidebar-link" :href="item.href">
                    <Icon :name="item.icon" size="sm" />{{ label(item) }}
                </Link>
            </div>
            <Link v-if="page.props.auth?.user?.is_operator" class="sidebar-link" href="/jurisdictions?view=operations">
                {{ t('c_navigation.place_operations', 'Place activation & operations') }}
            </Link>
        </details>
    </nav>
</template>

<style scoped>
.player-destinations { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .25rem; }
.player-destinations .sidebar-link { min-height: 3rem; }
.activity-section { margin-inline-start: .75rem; }
summary { min-height: 44px; cursor: pointer; padding-block: .65rem; }
@media (max-width: 380px) { .player-destinations { grid-template-columns: 1fr; } }
</style>
