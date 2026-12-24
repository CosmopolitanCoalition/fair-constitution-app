<script setup>
/**
 * W-1050: the toolkit page of a site at /settings/toolkits: the requests and their states, the parcel
 * address, the orders, how the toolkits are made, and the old list. The form and the public map are
 * blocks of the site, so the page links to the editor for them.
 */
import { ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import ToolkitRequestsCard from '@/Components/Sites/ToolkitRequestsCard.vue';
import ToolkitPrintCard from '@/Components/Sites/ToolkitPrintCard.vue';

const props = defineProps({ sites: { type: Array, default: () => [] }, site: { type: String, default: null }, view: { type: Object, required: true }, print: { type: Object, required: true } });
const { t } = useI18n();
const view = ref(props.view), print = ref(props.print);
watch(() => props.view, (v) => { view.value = v; });
watch(() => props.print, (p) => { print.value = p; });
const list = ref(null);

const pick = (event) => router.visit(`/settings/toolkits?site=${event.target.value}`);
/* A card did something: the page takes the new counts and settings. */
function worked(j, again = false) {
    if (j.view) view.value = j.view;
    if (j.print) print.value = j.print;
    if (again) list.value?.reload();
}
</script>

<template>
    <MePage page="settings-toolkits" :title="t('c_zo_sites.tkp_title')" settings>
        <template #intro>{{ t('c_zo_sites.tkp_intro') }}</template>
        <template #actions>
            <Btn v-if="site" :as="Link" variant="secondary" size="sm" :href="`/settings/sites/${site}`">{{ t('c_zo_sites.tkp_edit_site') }}</Btn>
        </template>

        <EmptyState v-if="!view.ready" icon="list-checks" :title="t('c_zo_sites.tkp_not_ready_t')" :body="t('c_zo_sites.tkp_not_ready_b')" />
        <EmptyState v-else-if="!site" icon="globe" :title="t('c_zo_sites.tkp_no_site_t')" :body="t('c_zo_sites.tkp_no_site_b')">
            <Btn :as="Link" variant="primary" href="/settings/sites">{{ t('c_zo_sites.tkp_make_site') }}</Btn>
        </EmptyState>
        <template v-else>
            <Field v-if="sites.length > 1" id="tk-site" :label="t('c_zo_sites.tkp_f_site')"><template #control="{ id }">
                <select :id="id" class="select" :value="site" @change="pick">
                    <option v-for="s in sites" :key="s.id" :value="s.id">{{ s.title }} ({{ s.owner }})</option>
                </select>
            </template></Field>
            <ToolkitRequestsCard ref="list" :key="`r-${site}`" :site-id="site" :view="view" :print="print" open @worked="worked($event)" />
            <ToolkitPrintCard v-if="print.ready" :key="`p-${site}`" :site-id="site" :print="print" @worked="worked($event, true)" />
        </template>
    </MePage>
</template>
