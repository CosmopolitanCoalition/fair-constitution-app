<script setup>
/**
 * W-1114: "Your posts from other places". A person or an organization brings home what they posted on
 * other services: from the export file of a service, or from a connected account that is switched on.
 * Everything stays private until the owner opens a post to others.
 */
import { ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Icon from '@/Components/Ui/Icon.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import OwnerSelect from '@/Components/Social/OwnerSelect.vue';
import ArchivePosts from '@/Components/Social/ArchivePosts.vue';
import ArchiveUpload from '@/Components/Social/ArchiveUpload.vue';
import ArchiveAccounts from '@/Components/Social/ArchiveAccounts.vue';
import ExportHelp from '@/Components/Social/ExportHelp.vue';

const props = defineProps({ owners: { type: Array, default: () => [] }, owner: { type: String, default: 'me' }, exports: { type: Array, default: () => [] } });
const { t } = useI18n();
const owner = ref(props.owner), fresh = ref(0);
/** An organization's files and accounts are for the people who may act for it. */
const mayBring = () => props.owners.find((o) => o.owner === owner.value)?.can_approve !== false;
</script>

<template>
    <MePage page="workspace-post-archive">
        <template #intro>{{ t('c_outsocial.ar_intro') }}</template>
        <template #actions>
            <a v-if="mayBring()" href="#so-up" class="btn btn--primary btn--sm car-hide"><Icon name="plus" size="sm" />{{ t('c_outsocial.up_title') }}</a>
            <Link href="/workspace/posts" class="btn btn--ghost btn--sm">{{ t('c_outsocial.go_queue') }}</Link>
            <Link href="/workspace/post-figures" class="btn btn--ghost btn--sm">{{ t('c_outsocial.fig_title') }}</Link>
        </template>
        <template v-if="owners.length > 1" #tabs><OwnerSelect v-model="owner" :owners="owners" /></template>

        <FlowLaunchCards surface="me.post-archive" :level="2" />
        <ArchivePosts :owner="owner" :fresh="fresh" />
        <template v-if="mayBring()">
            <ArchiveUpload :key="`u-${owner}`" :owner="owner" :exports="exports" @changed="fresh++" />
            <ExportHelp :exports="exports" />
            <ArchiveAccounts :owner="owner" @changed="fresh++" />
        </template>
    </MePage>
</template>
