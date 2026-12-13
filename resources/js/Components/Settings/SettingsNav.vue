<script setup>
/**
 * Settings/SettingsNav — the one navigation every personal settings page shares.
 *
 * Use it through SettingsShell on a page that belongs wholly to Settings. A page that keeps its own
 * layout (the personal record, app permissions) places SettingsNav alone at its top.
 */
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { kitFilter } from '@/lib/nodeKits.js';

const props = defineProps({ current: { type: String, default: '' } });
const { t } = useI18n();
const page = usePage();
// A page of a kit that is switched off on this node is left out (W-0533).
const items = computed(() => kitFilter([
    { id: 'home', href: '/settings', label: t('c_personal.set_nav_home'), hint: t('c_personal.set_nav_home_hint') },
    { id: 'profile', href: '/civic/record?tab=settings', label: t('c_personal.set_nav_profile'), hint: t('c_personal.set_nav_profile_hint') },
    { id: 'household', href: '/household', label: t('c_personal.set_nav_household'), hint: t('c_personal.set_nav_household_hint') },
    { id: 'audience', href: '/settings/audience', label: t('c_personal.aur_nav'), hint: t('c_personal.aur_nav_hint') },
    { id: 'posts', href: '/posts', label: t('c_personal.cpo_nav'), hint: t('c_personal.cpo_nav_hint') },
    { id: 'tools', href: '/settings/tools', label: t('c_personal.set_nav_tools'), hint: t('c_personal.set_nav_tools_hint') },
    { id: 'memory', href: '/settings/memory', label: t('c_personal.set_nav_memory'), hint: t('c_personal.set_nav_memory_hint') },
    { id: 'security', href: '/connections/security', label: t('c_personal.set_nav_security'), hint: t('c_personal.set_nav_security_hint') },
    { id: 'services', href: '/connections/services', label: t('c_personal.set_nav_services'), hint: t('c_personal.set_nav_services_hint') },
    { id: 'keys', href: '/connections', label: t('c_personal.set_nav_keys'), hint: t('c_personal.set_nav_keys_hint') },
    { id: 'assistant-keys', href: '/assistant-keys', label: t('c_personal.aks_nav'), hint: t('c_personal.aks_nav_hint') },
    { id: 'interfaces', href: '/settings/interfaces', label: t('c_personal.ifc_nav'), hint: t('c_personal.ifc_nav_hint') },
    { id: 'notifications', href: '/settings/notifications', label: t('c_personal.phn_nav'), hint: t('c_personal.phn_nav_hint') },
    { id: 'sound', href: '/settings/sound', label: t('c_personal.mdp_nav'), hint: t('c_personal.mdp_nav_hint') },
    { id: 'app', href: '/system/app', label: t('c_personal.set_nav_app'), hint: t('c_personal.set_nav_app_hint') },
    { id: 'boxes', href: '/settings/boxes', label: t('c_personal.nbx_nav'), hint: t('c_personal.nbx_nav_hint') },
    { id: 'sharing', href: '/settings/sharing', label: t('c_personal.cns_nav'), hint: t('c_personal.cns_nav_hint') },
    { id: 'copies', href: '/settings/copies', label: t('c_personal.rep_nav'), hint: t('c_personal.rep_nav_hint') },
    { id: 'outside', href: '/outside', label: t('c_personal.olc_nav'), hint: t('c_personal.olc_nav_hint') },
    { id: 'domains', href: '/settings/domains', label: t('c_personal.adr_nav'), hint: t('c_personal.adr_nav_hint') },
    { id: 'runs-where', href: '/settings/runs-where', label: t('c_personal.ncp_nav'), hint: t('c_personal.ncp_nav_hint') },
    { id: 'access', href: '/system/accessibility', label: t('c_personal.set_nav_access'), hint: t('c_personal.set_nav_access_hint') },
    ...(page.props.auth?.user?.is_operator ? [{ id: 'people', href: '/node/people', label: t('c_personal.set_nav_people'), hint: t('c_personal.set_nav_people_hint') }] : []),
    ...(page.props.auth?.user?.is_operator ? [{ id: 'backups', href: '/node/backups', label: t('c_personal.set_nav_backups'), hint: t('c_personal.set_nav_backups_hint') }] : []),
    ...(page.props.auth?.user?.is_operator ? [{ id: 'reach', href: '/node/reach', label: t('c_personal.tun_nav'), hint: t('c_personal.tun_nav_hint') }] : []),
    ...(page.props.auth?.user?.is_operator ? [{ id: 'zone', href: '/node/zone', label: t('c_personal.znr_nav'), hint: t('c_personal.znr_nav_hint') }] : []),
    ...(page.props.auth?.user?.is_operator ? [{ id: 'assistant_shared', href: '/node/assistant/shared', label: t('c_personal.afl_nav'), hint: t('c_personal.afl_nav_hint') }] : []),
    ...(page.props.auth?.user?.is_operator ? [{ id: 'agent', href: '/node/assistant/agent', label: t('c_personal.cab_nav'), hint: t('c_personal.cab_nav_hint') }] : []),
    ...(page.props.auth?.user?.is_operator ? [{ id: 'commands', href: '/node/commands', label: t('c_personal.acl_nav_commands'), hint: t('c_personal.acl_nav_commands_hint') }] : []),
    ...(page.props.auth?.user?.is_operator ? [{ id: 'lab', href: '/node/lab', label: t('c_personal.acl_nav_lab'), hint: t('c_personal.acl_nav_lab_hint') }] : []),
], page.props.nodeKits?.off_paths));
</script>

<template>
    <nav class="settings-nav" :aria-label="t('c_personal.set_nav_label')">
        <Link v-for="item in items" :key="item.id" :href="item.href" :aria-current="item.id === props.current ? 'page' : undefined">
            <span>{{ item.label }}<small>{{ item.hint }}</small></span>
        </Link>
    </nav>
</template>
