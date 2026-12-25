<script setup>
/**
 * ShellV2/CmdBar — the harmonized floating command bar (ported from
 * mockups/v3 shell-v2.js renderCommandBar). Fixed to the bottom; carries the
 * three flyouts — Menu (the two-tier player nav), Learn (the drawer), and
 * Demo (demo mode's one home; renders only when the world runs in
 * sandbox/demo mode — V3 synthesis S3). The guided-tour controls ride the
 * floating HEADER (TourBar), not here, so they are never squished alongside
 * the flyouts.
 *
 * Behavior contract (wireEvents port): one flyout open at a time; Escape
 * closes and refocuses the summary; clicking outside closes.
 */
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
// Setup flow S8.6 (W-0788): a page link opens the Learn drawer (Components/ShellV2/LearnLink.vue).
import { LEARN_OPEN_EVENT } from '@/lib/learnDrawer.js';

const { t } = useI18n();
import MenuNav from '@/Components/ShellV2/MenuNav.vue';
import LearnFlyout from '@/Components/ShellV2/LearnFlyout.vue';
import FlowOfferBadge from '@/Components/Flows/FlowOfferBadge.vue';
import DemoFlyout from '@/Components/ShellV2/DemoFlyout.vue';

defineProps({
    /** Legacy operator/dev shells keep their own menu but share Learn. */
    learnOnly: { type: Boolean, default: false },
    /** Lane F1 (the one frame): false hides the Menu flyout. The space navigation is the menu; Learn and Demo stay. */
    menu: { type: Boolean, default: true },
    roles: { type: Array, default: () => ['R-00'] },
    currentNavId: { type: String, default: null },
    /** Demo/Dev mode is ON for this world (instance.sandbox — or an
     *  impersonation is already active, so the way back stays reachable). */
    demo: { type: Boolean, default: false },
    /** { name } of the impersonated user, or null. */
    impersonating: { type: Object, default: null },
    /** { name } of the real (impersonating) user. */
    realUser: { type: Object, default: null },
    /** Setup still in progress — MenuNav locks what cannot work yet. */
    setupIncomplete: { type: Boolean, default: false },
});

const rootEl = ref(null);
let stopNavigation;

function flies() {
    return rootEl.value ? Array.from(rootEl.value.querySelectorAll('.cmdbar-fly')) : [];
}
function onToggle(ev) {
    const t = ev.target;
    if (!t.classList?.contains('cmdbar-fly') || !t.open) return;
    for (const d of flies()) if (d !== t && d.open) d.removeAttribute('open');
}
function onKeydown(ev) {
    if (ev.key !== 'Escape') return;
    for (const d of flies()) {
        if (!d.open) continue;
        d.removeAttribute('open');
        d.querySelector('summary')?.focus();
    }
}
function onDocClick(ev) {
    for (const d of flies()) {
        if (d.open && !d.contains(ev.target)) d.removeAttribute('open');
    }
}
/* A LearnLink asked for the drawer: open it, close the others, and say it opened. */
function onLearnOpen(ev) {
    const learn = rootEl.value?.querySelector('#cmd-learn');
    if (!learn) return;
    for (const d of flies()) if (d !== learn && d.open) d.removeAttribute('open');
    learn.open = true;
    if (ev?.detail && typeof ev.detail === 'object') ev.detail.opened = true;
}
onMounted(() => {
    document.addEventListener(LEARN_OPEN_EVENT, onLearnOpen);
    stopNavigation = router.on('navigate', () => {
        for (const flyout of flies()) flyout.removeAttribute('open');
    });
    document.addEventListener('keydown', onKeydown);
    document.addEventListener('click', onDocClick);
});
onBeforeUnmount(() => {
    stopNavigation?.();
    document.removeEventListener(LEARN_OPEN_EVENT, onLearnOpen);
    document.removeEventListener('keydown', onKeydown);
    document.removeEventListener('click', onDocClick);
});
</script>

<template>
    <!-- A name needs a role. Inside the header of the frame the bar is a group. On the sign-in pages it stands outside every
         landmark, so there it is a region of its own. Without the menu there is no navigation in it. -->
    <div ref="rootEl" class="cmdbar" :role="learnOnly ? 'region' : 'group'" :aria-label="learnOnly || !menu ? t('c_shell_components.cmd_bar.aria_learn', 'Learn') : t('c_shell_components.cmd_bar.aria_nav_learn', 'Navigation and learn')" @toggle.capture="onToggle">
        <div class="cmdbar-flies">
            <details v-if="!learnOnly && menu" class="cmdbar-fly" id="cmd-menu">
                <summary class="cmdbar-btn">
                    <Icon name="menu" size="sm" /><span class="cmdbar-lbl">{{ t('c_shell_components.cmd_bar.menu', 'Menu') }}</span>
                    <Icon name="chevron-down" size="sm" class="cmdbar-caret" />
                </summary>
                <div class="cmdbar-panel cmdbar-panel--menu">
                    <MenuNav :roles="roles" :current-nav-id="currentNavId" :sandbox="demo"
                             :setup-incomplete="setupIncomplete" />
                </div>
            </details>

            <details class="cmdbar-fly" id="cmd-learn">
                <summary class="cmdbar-btn">
                    <Icon name="graduation-cap" size="sm" /><span class="cmdbar-lbl">{{ t('c_shell_components.cmd_bar.learn', 'Learn') }}</span>
                    <!-- Lane GF8: the guides offered to the person and not shown yet. -->
                    <FlowOfferBadge :enabled="roles.includes('R-01')" />
                    <Icon name="chevron-down" size="sm" class="cmdbar-caret" />
                </summary>
                <div class="cmdbar-panel cmdbar-panel--learn">
                    <LearnFlyout />
                </div>
            </details>

            <details v-if="demo && !learnOnly" class="cmdbar-fly" id="cmd-demo">
                <summary class="cmdbar-btn" :title="impersonating ? t('c_shell_components.cmd_bar.impersonating_title', { name: impersonating.name }) : undefined">
                    <Icon name="sliders" size="sm" /><span class="cmdbar-lbl">{{ t('c_shell_components.cmd_bar.demo', 'Demo') }}<template v-if="impersonating"> {{ t('c_shell_components.cmd_bar.demo_as', { name: impersonating.name }) }}</template></span>
                    <Icon name="chevron-down" size="sm" class="cmdbar-caret" />
                </summary>
                <div class="cmdbar-panel cmdbar-panel--demo">
                    <DemoFlyout :impersonating="impersonating" :real-user="realUser" :roles="roles" />
                </div>
            </details>
        </div>
    </div>
</template>
