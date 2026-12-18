<script setup>
import { computed, nextTick, onMounted, ref } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { kitFilter } from '@/lib/nodeKits.js';
import { SETTINGS_NAV, settingsByGroup } from '@/registry/surfaces.js';
import AppearanceSettings from '@/Components/Settings/AppearanceSettings.vue';

const props = defineProps({ person: Object, state: Object, is_owner: { type: Boolean, default: false } });
const { t } = useI18n();
const operator = computed(() => !!usePage().props.auth?.user?.is_operator);
const s = computed(() => props.state || {});
/* Each tile says what the area is for in plain words, and its present state as a word, never as colour alone. */
const tiles = computed(() => [
    { href: '/civic/record?tab=settings', icon: 'user', title: t('c_personal.set_nav_profile'), body: t('c_personal.set_tile_profile'), pill: props.person?.name, ok: true },
    { href: '/connections/security', icon: 'lock', title: t('c_personal.set_nav_security'), body: t('c_personal.set_tile_security'),
        pill: s.value.two_factor || s.value.passkeys ? t('c_personal.set_state_protected') : t('c_personal.set_state_password_only'), ok: !!(s.value.two_factor || s.value.passkeys) },
    { href: '/connections/services', icon: 'globe', title: t('c_personal.set_nav_services'), body: t('c_personal.set_tile_services'),
        pill: s.value.services ? t('c_personal.set_state_connected', { n: s.value.services }) : t('c_personal.set_state_none'), ok: s.value.services > 0 },
    { href: '/connections', icon: 'key', title: t('c_personal.set_nav_keys'), body: t('c_personal.set_tile_keys'),
        pill: t('c_personal.set_state_stored', { n: s.value.secrets || 0 }), ok: s.value.secrets > 0 },
    { href: '/settings/interfaces', icon: 'sliders', title: t('c_personal.ifc_nav'), body: t('c_personal.ifc_tile'),
        pill: s.value.devices ? t('c_personal.ifc_tile_state', { n: s.value.devices }) : null, ok: s.value.devices > 0 },
    { href: '/system/app', icon: 'box', title: t('c_personal.set_nav_app'), body: t('c_personal.set_tile_app') },
    { href: '/system/accessibility', icon: 'languages', title: t('c_personal.set_nav_access'), body: t('c_personal.set_tile_access') },
    /* W-0774: setup for every person; the rehearsal for the box owner only. */
    { href: '/setup/stage/all', icon: 'list-checks', title: t('c_setupcard.tile_setup'), body: t('c_setupcard.tile_setup_body') },
    /* Lane S1: run the first start again (language, look, sound, assistant, voice). */
    { href: '/first-start?again=1', icon: 'sparkles', title: t('c_firststart.tile_title'), body: t('c_firststart.tile_body') },
    ...(props.is_owner ? [{ href: '/setup/rehearsal', icon: 'play', title: t('c_personal.srh_title'), body: t('c_setupcard.tile_rehearse_body') }] : []),
    ...(operator.value ? [{ href: '/node/people', icon: 'users', title: t('c_personal.set_nav_people'), body: t('c_personal.set_tile_people') }] : []),
]);

/* Lane F1 (the one frame): every setting in its group, with a search. "Box settings" opens this
   page at the This box group (/settings?group=box). The owner-only items show to the owner only. */
const page = usePage();
const query = ref('');
const groupParam = computed(() => new URLSearchParams(String(page.url || '').split('?')[1] || '').get('group'));
const all = computed(() => kitFilter(SETTINGS_NAV.filter((item) => item.id !== 'home' && (!item.operator || operator.value)), page.props.nodeKits?.off_paths)
    .map((item) => ({ ...item, text: t(item.labelKey), hint: t(item.hintKey) })));
const shownGroups = computed(() => {
    const q = query.value.trim().toLowerCase();
    return settingsByGroup(all.value.filter((item) => !q || item.text.toLowerCase().includes(q) || item.hint.toLowerCase().includes(q)));
});
const hits = computed(() => shownGroups.value.reduce((n, g) => n + g.items.length, 0));
onMounted(async () => {
    if (!groupParam.value) return;
    await nextTick();
    document.getElementById('set-grp-' + groupParam.value)?.scrollIntoView({ block: 'start' });
});
</script>

<template>
    <MePage settings :title="t('c_personal.set_title')">
        <template #intro>{{ t('c_personal.set_intro') }}</template>
        <p class="muted">{{ t('c_personal.set_signed_in_as', { name: person.name, email: person.email }) }}</p>
        <div class="frame-search">
            <label class="visually-hidden" for="set-search">{{ t('c_frame.set_search') }}</label>
            <Icon name="search" size="sm" />
            <input id="set-search" v-model="query" class="input" type="search" :placeholder="t('c_frame.set_search_hint')" autocomplete="off" />
        </div>
        <p class="visually-hidden" aria-live="polite">{{ query ? t('c_frame.set_found', { n: hits }) : '' }}</p>
        <div class="frame-grid settings-groups">
            <section v-for="g in shownGroups" :id="'set-grp-' + g.id" :key="g.id" class="frame-card" :class="['sp-' + g.space, { 'is-target': g.id === groupParam }]" :aria-labelledby="'set-gh-' + g.id">
                <div class="frame-card-head">
                    <span class="frame-mk" aria-hidden="true"><Icon :name="g.icon" size="sm" /></span>
                    <h2 :id="'set-gh-' + g.id">{{ t(g.labelKey, g.label) }}</h2>
                </div>
                <ul class="frame-list">
                    <li v-for="item in g.items" :key="item.id">
                        <Link :href="item.href" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t">{{ item.text }}</span><span class="frame-row-s">{{ item.hint }}</span></span>
                            <span v-if="item.operator" class="frame-chip frame-chip--info">{{ t('c_frame.owner_only') }}</span>
                            <Icon name="chevron-right" size="sm" />
                        </Link>
                    </li>
                </ul>
                <!-- Lane A0: Seeing and hearing (light or dark, contrast, colours, text size, screen) sits in Look and sound. -->
                <template v-if="g.id === 'look'"><AppearanceSettings /></template>
            </section>
            <p v-if="!shownGroups.length" class="frame-empty">{{ t('c_frame.set_none') }}</p>
        </div>
        <h2 class="settings-tiles-title">{{ t('c_frame.set_state') }}</h2>
        <div class="settings-tiles">
            <Link v-for="tile in tiles" :key="tile.href" :href="tile.href" class="settings-tile">
                <span class="settings-mark" aria-hidden="true"><Icon :name="tile.icon" /></span>
                <h3>{{ tile.title }}</h3>
                <p>{{ tile.body }}</p>
                <p v-if="tile.pill"><span class="frame-chip" :class="tile.ok ? 'frame-chip--ok' : 'frame-chip--muted'"><Icon :name="tile.ok ? 'check' : 'info'" size="sm" />{{ tile.pill }}</span></p>
            </Link>
        </div>
    </MePage>
</template>
