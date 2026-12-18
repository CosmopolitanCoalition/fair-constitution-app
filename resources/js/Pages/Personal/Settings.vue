<script setup>
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import AppearanceSettings from '@/Components/Settings/AppearanceSettings.vue';

const props = defineProps({ person: Object, state: Object, is_owner: { type: Boolean, default: false } });
const { t } = useI18n();
const operator = computed(() => !!usePage().props.auth?.user?.is_operator);
const s = computed(() => props.state || {});
/* Each tile says what the area is for in plain words, and its present state as a word, never as colour alone. */
const tiles = computed(() => [
    { href: '/civic/record?tab=settings', mark: '☺', title: t('c_personal.set_nav_profile'), body: t('c_personal.set_tile_profile'), pill: props.person?.name, ok: true },
    { href: '/connections/security', mark: '🔒', title: t('c_personal.set_nav_security'), body: t('c_personal.set_tile_security'),
        pill: s.value.two_factor || s.value.passkeys ? t('c_personal.set_state_protected') : t('c_personal.set_state_password_only'), ok: !!(s.value.two_factor || s.value.passkeys) },
    { href: '/connections/services', mark: '⇄', title: t('c_personal.set_nav_services'), body: t('c_personal.set_tile_services'),
        pill: s.value.services ? t('c_personal.set_state_connected', { n: s.value.services }) : t('c_personal.set_state_none'), ok: s.value.services > 0 },
    { href: '/connections', mark: '🗝', title: t('c_personal.set_nav_keys'), body: t('c_personal.set_tile_keys'),
        pill: t('c_personal.set_state_stored', { n: s.value.secrets || 0 }), ok: s.value.secrets > 0 },
    { href: '/settings/interfaces', mark: '⌁', title: t('c_personal.ifc_nav'), body: t('c_personal.ifc_tile'),
        pill: s.value.devices ? t('c_personal.ifc_tile_state', { n: s.value.devices }) : null, ok: s.value.devices > 0 },
    { href: '/system/app', mark: '▣', title: t('c_personal.set_nav_app'), body: t('c_personal.set_tile_app') },
    { href: '/system/accessibility', mark: 'Aa', title: t('c_personal.set_nav_access'), body: t('c_personal.set_tile_access') },
    /* W-0774: setup for every person; the rehearsal for the box owner only. */
    { href: '/setup/stage/all', mark: '✓', title: t('c_setupcard.tile_setup'), body: t('c_setupcard.tile_setup_body') },
    /* Lane S1: run the first start again (language, look, sound, assistant, voice). */
    { href: '/first-start?again=1', mark: '★', title: t('c_firststart.tile_title'), body: t('c_firststart.tile_body') },
    ...(props.is_owner ? [{ href: '/setup/rehearsal', mark: '▷', title: t('c_personal.srh_title'), body: t('c_setupcard.tile_rehearse_body') }] : []),
    ...(operator.value ? [{ href: '/node/people', mark: '☰', title: t('c_personal.set_nav_people'), body: t('c_personal.set_tile_people') }] : []),
]);
</script>

<template>
    <SettingsShell current="home" :title="t('c_personal.set_title')">
        <template #intro>{{ t('c_personal.set_intro') }}</template>
        <p class="muted">{{ t('c_personal.set_signed_in_as', { name: person.name, email: person.email }) }}</p>
        <div class="settings-tiles">
            <Link v-for="tile in tiles" :key="tile.href" :href="tile.href" class="settings-tile">
                <span class="settings-mark" aria-hidden="true">{{ tile.mark }}</span>
                <h3>{{ tile.title }}</h3>
                <p>{{ tile.body }}</p>
                <p v-if="tile.pill"><span class="settings-pill" :class="{ 'settings-pill--ok': tile.ok }">{{ tile.pill }}</span></p>
            </Link>
        </div>
        <!-- Lane A0: Seeing and hearing (light or dark, contrast, colours, text size, screen). -->
        <AppearanceSettings />
    </SettingsShell>
</template>
