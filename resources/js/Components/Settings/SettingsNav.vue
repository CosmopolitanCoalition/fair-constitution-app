<script setup>
/**
 * Settings/SettingsNav — the one navigation every personal settings page shares.
 *
 * Use it through SettingsShell on a page that belongs wholly to Settings. A page that keeps its own
 * layout (the personal record, app permissions) places SettingsNav alone at its top.
 *
 * The list and every address come from the page registry (registry/surfaces.js, SETTINGS_MENU).
 */
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { kitFilter } from '@/lib/nodeKits.js';
import { SETTINGS_NAV } from '@/registry/surfaces.js';

const props = defineProps({ current: { type: String, default: '' } });
const { t } = useI18n();
const page = usePage();
// A page of a kit that is switched off on this node is left out (W-0533). An item for the node
// operator is shown to an operator only.
const items = computed(() => kitFilter(SETTINGS_NAV.filter(item => !item.operator || page.props.auth?.user?.is_operator), page.props.nodeKits?.off_paths)
    .map(item => ({ ...item, label: t(item.labelKey), hint: t(item.hintKey) })));
</script>

<template>
    <nav class="settings-nav" :aria-label="t('c_personal.set_nav_label')">
        <Link v-for="item in items" :key="item.id" :href="item.href" :aria-current="item.id === props.current ? 'page' : undefined">
            <span>{{ item.label }}<small>{{ item.hint }}</small></span>
        </Link>
    </nav>
</template>
