<script setup>
/**
 * Organizations/Mine — every organization the person belongs to (lane body-homes W-0624; frame lane R3).
 * Each row opens the home of that organization. A person with none sees how to start one or join one.
 */
import { ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import MembershipTools from '@/Components/Organizations/MembershipTools.vue'; // Wave W (W-1095 to W-1101)
import DiscordRoles from '@/Components/Organizations/DiscordRoles.vue'; // W-1106
import { bodyHref, pageHref } from '@/registry/surfaces.js';
import { csrfHeaders } from '@/lib/csrf';

const props = defineProps({ organizations: { type: Array, default: () => [] }, offers: { type: Array, default: () => [] } });
const { t } = useI18n();
// Wave W (W-1101): an organization the person left goes off the list at once.
const gone = ref([]);

// W-1045: offers of membership from an imported member list, and the import for an officer.
const openOffers = ref([...props.offers]);
const message = ref('');
async function post(url, body) {
    const r = await fetch(url, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', ...csrfHeaders() }, body });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) { message.value = j.message || t('c_orgspace.mem_failed'); return null; }
    return j;
}
async function answer(offer, how) {
    const j = await post(`/membership-offers/${offer.id}/${how}`, null);
    if (j) { openOffers.value = j.offers; message.value = how === 'accept' ? t('c_orgspace.mem_accepted', { name: offer.organization }) : t('c_orgspace.mem_declined'); }
}
const files = ref({});
async function importList(o) {
    const f = files.value[o.id];
    if (!f) return;
    const fd = new FormData();
    fd.append('file', f);
    const j = await post(`/organizations/${o.id}/members/import`, fd);
    if (j) message.value = t('c_orgspace.mem_imported', { offered: j.offered, count: j.offered, updated: j.updated, bad: j.bad_lines.length });
}
const registryHref = pageHref('org-registry');
const JOIN_HREF = '/setup/walk/S2.7';
</script>

<template>
    <div class="frame-page">
        <SpaceHead space="organizations" :title="t('c_personal.bhm_org_mine')" :intro="t('c_personal.bhm_org_mine_intro')">
            <Link :href="registryHref" class="btn btn--ghost btn--sm">{{ t('c_personal.bhm_org_find') }}</Link>
        </SpaceHead>

        <EmptyState v-if="!organizations.length" icon="building" :title="t('c_personal.bhm_org_none')" :body="t('c_orgspace.mine_none_body')">
            <Link :href="registryHref + '?start=1'" class="btn btn--primary btn--sm">{{ t('c_orgspace.start_org') }}</Link>
            <Link :href="JOIN_HREF" class="btn btn--ghost btn--sm">{{ t('c_orgspace.join_org') }}</Link>
        </EmptyState>

        <p v-if="message" class="muted" role="status">{{ message }}</p>
        <FrameCard v-if="openOffers.length" :title="t('c_orgspace.mem_offers')">
            <ul class="frame-list">
                <li v-for="o in openOffers" :key="o.id" class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-t">{{ o.level ? t('c_orgspace.mem_offer_level', { name: o.organization, level: o.level }) : o.organization }}</span></span>
                    <button type="button" class="btn btn--primary btn--sm" @click="answer(o, 'accept')">{{ t('c_orgspace.mem_accept') }}</button>
                    <button type="button" class="btn btn--ghost btn--sm" @click="answer(o, 'decline')">{{ t('c_orgspace.mem_decline') }}</button>
                </li>
            </ul>
        </FrameCard>

        <FrameCard v-if="organizations.length" :title="t('c_personal.bhm_org_mine')">
            <ul class="frame-list">
                <li v-for="o in organizations" v-show="!gone.includes(o.id)" :key="o.id">
                    <Link :href="bodyHref('organization', o.id)" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ o.name }}</span></span>
                        <span v-if="o.officer" class="frame-chip frame-chip--info"><Icon name="key" size="sm" />{{ t('c_personal.bhm_agent') }}</span>
                        <Icon name="chevron-right" size="sm" />
                    </Link>
                    <details v-if="o.officer" class="mem-import">
                        <summary>{{ t('c_orgspace.mem_import') }}</summary>
                        <p class="muted">{{ t('c_orgspace.mem_import_hint') }}</p>
                        <label :for="`mem-csv-${o.id}`">{{ t('c_orgspace.mem_import_file') }}</label>
                        <input :id="`mem-csv-${o.id}`" type="file" accept=".csv,text/csv" @change="files[o.id] = $event.target.files[0]">
                        <button type="button" class="btn btn--ghost btn--sm" @click="importList(o)">{{ t('c_orgspace.mem_import_go') }}</button>
                    </details>
                    <MembershipTools v-if="!gone.includes(o.id)" :organization="o" @left="gone = [...gone, o.id]" />
                    <DiscordRoles v-if="!gone.includes(o.id)" :organization="o" />
                </li>
            </ul>
        </FrameCard>
    </div>
</template>

<style scoped>
.frame-row:focus-visible, .btn:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: 2px; }
.btn { min-block-size: var(--frame-target, 2.75rem); }
</style>
