<script setup>
/**
 * ShellV2/MenuNav: the one menu of the shell, for all five device modes.
 *
 * placement "shell"   the entries that are always in sight. The form follows the device
 *                     mode: a bar along the bottom on a phone, a rail down the side on a
 *                     tablet and a desktop, a large bar on a television, a very large bar
 *                     in a car. The entries and the mark of the current page are the same
 *                     in all five (Layouts/shellMenu.js).
 * placement "flyout"  the full menu inside the Menu button: the same entries first, then
 *                     the shortcuts, the control that sets the mode of this screen by hand,
 *                     and every other page by area.
 */
import { computed, nextTick, onMounted, ref, useId, watch } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import { PLAYER_NAV, SITEMAP, pageById } from '@/registry/surfaces.js';
import { useTour } from '@/composables/useTour.js';
import { useAssistant } from '@/composables/useAssistant.js';
import { kitAllows } from '@/lib/nodeKits.js';
import { useDeviceMode } from '@/lib/deviceMode.js';
import { MODE_CHOICES, bodyEntries, choiceToMode, choiceValue, currentEntryId, menuEntries, menuForm } from '@/Layouts/shellMenu.js';

const props = defineProps({
    roles: { type: Array, default: () => [] },
    currentNavId: { type: String, default: null },
    sandbox: { type: Boolean, default: false },
    setupIncomplete: { type: Boolean, default: false },
    /** 'flyout' is the full menu. 'shell' is the bar or the rail of the device mode. */
    placement: { type: String, default: 'flyout', validator: (v) => ['flyout', 'shell'].includes(v) },
    /** Lane F1 (the one frame): the header holds the one Learn entry, so the bar leaves its Learn page out. */
    omitLearn: { type: Boolean, default: false },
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
        // Work row W-1023: a page of demo data shows on a demo class box only.
        && (!i.demoBox || instance.value.demo === true || instance.value.sandbox === true)
        && (s.key !== 'node' || ['setup-wizard', 'operator-home'].includes(i.id))),
})));
// Two pages of the full map that also show as shortcuts. Their addresses come from the registry.
const shortcuts = ['legislatures', 'role-explorer'].map(pageById);
// Lane body-homes (W-0624): one entry for each household and organization of the person, from the shared page data.
const bodies = computed(() => (props.setupIncomplete ? [] : bodyEntries(page.props.bodies, page.props.nodeKits?.off_paths)));
const bodyHere = item => (page.url || '') === item.href;
const bodyLabel = item => (item.labelKey ? t(item.labelKey) : item.label);
// Every page names the key of its own label (registry/surfaces.js).
const label = item => t(item.labelKey ?? 'c_navigation.' + item.id, item.label);
function target(item) {
    const place = page.props.jurisdictionContext?.current?.id;
    const scoped = ['/rooms', '/explore', '/civic/square', '/civic/halls', '/civic/petitions', '/civic/commons/square', '/civic/commons/halls',
        '/elections', '/elections/open-ballot', '/elections/candidacy', '/elections/ranked-ballot', '/elections/results', '/organizations'];
    return place && scoped.includes(item.href) ? item.href + '?jurisdiction=' + encodeURIComponent(place) : item.href;
}
/* ------------------------------------------------ the bar or the rail of the shell */
const { mode, detected, chosen, carSession, setDeviceMode } = useDeviceMode();
const form = computed(() => menuForm(mode.value));
// The same entries in every mode. A screen paired with the car layout has its own short set.
const shellEntries = computed(() => menuEntries({ offPaths: page.props.nodeKits?.off_paths, carPages: page.props.car?.pages }));
// Lane F1: an entry the bar leaves out because the header already holds it (the one Learn entry).
const omitted = item => props.omitLearn && (item.href === '/learn' || String(item.href || '').startsWith('/learn/'));
const currentId = computed(() => currentEntryId(shellEntries.value, { navId: props.currentNavId, path: page.url }));
// The car set is open at all times, as it was in the car frame before.
const usable = item => !!page.props.car || allowed(item);
const menuEl = ref(null);
/* In a bar the row can be longer than the screen. The current entry is brought into sight.
   Only the row itself moves. scrollIntoView() moved the page too: on a phone the start of every line was cut. */
function showCurrent() {
    const box = menuEl.value;
    const el = box?.querySelector?.('[aria-current="page"]');
    if (!el?.getBoundingClientRect || !box.getBoundingClientRect) return;
    const e = el.getBoundingClientRect();
    const b = box.getBoundingClientRect();
    if (form.value === 'side-rail') {
        if (e.top < b.top) box.scrollTop += e.top - b.top;
        else if (e.bottom > b.bottom) box.scrollTop += e.bottom - b.bottom;
    } else {
        box.scrollLeft += e.left + e.width / 2 - (b.left + b.width / 2);
    }
}
onMounted(showCurrent);
watch([currentId, form], () => nextTick(showCurrent));

/* --------------------------------------------- the mode of this screen, set by hand */
const modeFieldId = 'shell-mode-' + useId();
function onModeChange(event) {
    setDeviceMode(choiceToMode(event.target.value));
}

function allowed(item) {
    return kitOn(item) && (!props.setupIncomplete || ['/setup', '/jurisdictions', '/learn', '/operator', '/support', '/explore']
        .some(p => item.href === p || item.href.startsWith(p + '/') || item.href.startsWith(p + '?')));
}
</script>

<template>
    <nav v-if="placement === 'shell'" ref="menuEl" class="shell-menu" :class="'shell-menu--' + form" :data-menu-form="form"
         :aria-label="t('c_personal.shm_menu')">
        <div class="shell-menu-items">
            <template v-for="item in shellEntries" :key="item.id">
                <template v-if="omitted(item)"></template>
                <Link v-else-if="usable(item)" class="shell-menu-item" :href="target(item)" :data-entry="item.id"
                      :aria-current="currentId === item.id ? 'page' : undefined">
                    <span v-if="item.glyph" class="shell-menu-glyph" aria-hidden="true">{{ item.glyph }}</span>
                    <Icon v-else :name="item.icon" size="sm" />
                    <span class="shell-menu-lbl">{{ label(item) }}</span>
                </Link>
                <span v-else class="shell-menu-item shell-menu-item--disabled" aria-disabled="true" :data-entry="item.id"
                      :title="t('c_navigation.after_setup', 'Available after setup')">
                    <Icon :name="item.icon" size="sm" />
                    <span class="shell-menu-lbl">{{ label(item) }}</span>
                </span>
            </template>
            <!-- More buttons of the same row: the car bar adds Navigation and the voice button. -->
            <slot />
        </div>
    </nav>
    <nav v-else class="sidebar-nav" :aria-label="t('c_navigation.primary', 'Primary')">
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
        <!-- Lane body-homes (W-0624): the person's households and organizations, each opening its home page. -->
        <div v-if="bodies.length" class="sidebar-section body-homes" data-menu="bodies">
            <span class="sidebar-title">{{ t('c_personal.bhm_menu_title') }}</span>
            <Link v-for="item in bodies" :key="item.id" class="sidebar-link" :href="item.href" :data-entry="item.id"
                  :aria-current="bodyHere(item) ? 'page' : undefined">
                <Icon :name="item.icon" size="sm" />{{ bodyLabel(item) }}
            </Link>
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
        <!-- The mode of this screen. A screen paired with the car layout is always a car. -->
        <div v-if="!carSession" class="sidebar-section shell-mode">
            <label class="field-label" :for="modeFieldId">{{ t('c_personal.shm_mode_label') }}</label>
            <select :id="modeFieldId" class="select" :value="choiceValue(chosen)" @change="onModeChange">
                <option v-for="choice in MODE_CHOICES" :key="choice" :value="choice">
                    {{ choice === 'auto' ? t('c_personal.shm_mode_auto', { mode: t('c_personal.shm_mode_' + detected) }) : t('c_personal.shm_mode_' + choice) }}
                </option>
            </select>
            <p class="field-hint">{{ t('c_personal.shm_mode_hint') }}</p>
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
.shell-mode { display: grid; gap: var(--space-1); }
.shell-mode .field-hint { margin: 0; }
summary { min-height: 44px; cursor: pointer; padding-block: .65rem; }
@media (max-width: 380px) { .player-destinations { grid-template-columns: 1fr; } }
</style>
