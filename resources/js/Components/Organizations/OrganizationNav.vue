<script setup>
/**
 * Organizations/OrganizationNav — the head of every page inside one organization (lane R3).
 *
 * The frame gives the space, the page name and the person. Inside one organization this is the
 * ONE local row: the organization's name (the page's h1), one line about it, and a single row of
 * its sections. Pages inside an organization render this and no head of their own.
 *
 * Members, Work and Accounts are sections of the organization home (OrgDetail ?section=…). A
 * common good corporation has its own home (/cgc), which holds none of those three sections, so
 * the row leaves them out for it.
 */
import { computed } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

const { t } = useI18n({ useScope: 'global' });

const props = defineProps({
    organization: { type: Object, required: true },
    current: { type: String, required: true },
    /** One line under the name. Empty: the organization's purpose, when it has one. */
    intro: { type: String, default: '' },
});

const id = computed(() => encodeURIComponent(props.organization.id));
const base = computed(() => '/organizations/' + id.value);
const home = computed(() => base.value + (props.organization.is_cgc ? '/cgc' : ''));
const links = computed(() => {
    const cgc = Boolean(props.organization.is_cgc);
    return [
        { key: 'overview', label: t('c_institution_components.organization_nav.overview', 'Overview'), href: home.value },
        !cgc && { key: 'members', label: t('c_orgspace.sec_members'), href: base.value + '?section=members' },
        !cgc && { key: 'work', label: t('c_orgspace.sec_work'), href: base.value + '?section=work' },
        { key: 'board', label: t('c_institution_components.organization_nav.board', 'Board & elections'), href: base.value + '/board-elections' },
        { key: 'finances', label: t('c_institution_components.organization_nav.finances', 'Finances'), href: base.value + '/economy' },
        { key: 'books', label: t('c_orgspace.sec_books'), href: base.value + '/open-accounts' }, // W-1120
        { key: 'representation', label: t('c_institution_components.organization_nav.representation', 'Worker representation'), href: '/organizations/co-determination?org=' + id.value },
        { key: 'ownership', label: t('c_institution_components.organization_nav.ownership', 'Ownership changes'), href: '/organizations/transfers-conversions?org=' + id.value },
        !cgc && { key: 'accounts', label: t('c_orgspace.sec_accounts'), href: base.value + '?section=accounts' },
        { key: 'rooms', label: t('c_outsocial.gr_title'), href: base.value + '/groups-rooms' },
        { key: 'proceedings', label: t('c_orgspace.sec_proceedings'), href: base.value + '/proceedings' },
    ].filter(Boolean);
});
const currentLabel = computed(() => links.value.find((l) => l.key === props.current)?.label ?? '');
const headTitle = computed(() => (props.current === 'overview' || !currentLabel.value
    ? props.organization.name
    : currentLabel.value + ' · ' + props.organization.name));
const line = computed(() => props.intro || props.organization.purpose || '');
</script>

<template>
    <Head :title="headTitle" />
    <header class="frame-page-head sp-organizations org-head">
        <div class="frame-ph-text">
            <p class="frame-eyebrow"><span class="frame-dotmark" aria-hidden="true"></span>{{ t('c_frame.space_organizations', 'Organizations') }}</p>
            <h1>{{ organization.name }}</h1>
            <p v-if="line" class="frame-intro">{{ line }}</p>
        </div>
        <div v-if="$slots.default" class="frame-card-foot"><slot /></div>
    </header>
    <nav class="org-sections" :aria-label="t('c_institution_components.organization_nav.workspace_aria', '{name} workspace', { named: { name: organization.name } })">
        <ul>
            <li v-for="item in links" :key="item.key">
                <Link :href="item.href" :aria-current="current === item.key ? 'page' : undefined">{{ item.label }}</Link>
            </li>
        </ul>
    </nav>
</template>

<style scoped>
/* One row of sections. It scrolls inside itself on a narrow screen; it never pushes the page sideways. */
.org-sections { margin-block-start: calc(var(--space-2) * -1); border-block-end: 1px solid var(--gov-border); overflow-x: auto; scrollbar-width: thin; }
.org-sections ul { list-style: none; margin: 0; padding: 0 0 var(--space-1); display: flex; gap: var(--space-1); inline-size: max-content; min-inline-size: 100%; }
.org-sections a {
    display: inline-flex; align-items: center; white-space: nowrap;
    min-block-size: var(--frame-target, 2.75rem); padding: var(--space-1) var(--space-3);
    border-radius: var(--radius-md); color: var(--gov-fg-muted); text-decoration: none; font-weight: 600;
}
.org-sections a:hover { color: var(--gov-fg); background: color-mix(in oklch, var(--gov-fg) 6%, transparent); }
.org-sections a:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: -3px; }
/* The current section: a gold underline AND bold text AND aria-current, never colour alone. */
.org-sections a[aria-current="page"] { color: var(--gov-fg); background: var(--gov-surface-2, var(--gov-surface)); box-shadow: inset 0 -3px 0 var(--gov-gold); }
[data-theme="hc"] .org-sections a[aria-current="page"] { outline: 2px solid var(--gov-fg); outline-offset: -2px; }
.org-head h1 { overflow-wrap: anywhere; }
</style>
