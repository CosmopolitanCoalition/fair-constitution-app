<script setup>
/* Lane S5, step "community": your community. Optional. Steps\CommunityStep shows the person's places
 * with the chain up to the planet (from the map data), what is open on this box (markets, work,
 * lessons), and the community part on or off (the box owner; NodeKits, as on the node page). */
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import FsSwitch from '@/Components/FirstStart/FsSwitch.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const { t } = useI18n()
const data = ref(null)
const failed = ref(false)

onMounted(async () => {
    try { data.value = await props.flow.data() } catch { failed.value = true }
})

async function flip() {
    const on = !data.value.community_on
    try {
        const a = await props.flow.answer({ community_on: on })
        data.value.community_on = a.community_on
        props.flow.blip()
    } catch { /* the error line shows */ }
}
</script>

<template>
    <FsHead :eyebrow="t('c_firststart.ch_extras')" :title="t('c_firststart.community_title')" :lede="t('c_firststart.community_lede')" />
    <p v-if="failed" class="fs-error" role="alert">{{ t('c_firststart.err_load') }}</p>
    <p v-else-if="!data" class="fs-note" role="status">{{ t('c_firststart.loading') }}</p>
    <template v-else>
        <FsSwitch v-if="data.may_switch" icon="globe" :on="data.community_on" :title="t('c_firststart.community_part')" :desc="t('c_firststart.community_part_d')" @flip="flip" />
        <h2 class="fs-h2">{{ t('c_firststart.community_places') }}</h2>
        <p v-if="!data.places.length" class="fs-note">{{ t('c_firststart.community_no_places') }}</p>
        <div v-for="p in data.places" :key="p.id" class="fs-panel">
            <p class="fs-opt-t">{{ p.label }}</p>
            <ol v-if="p.chain && p.chain.length" class="fs-crumbs">
                <li v-for="c in p.chain" :key="c.id">
                    <a v-if="c.href" :href="c.href">{{ c.name }}</a><span v-else>{{ c.name }}</span>
                </li>
            </ol>
            <p v-else class="fs-opt-d">{{ t('c_firststart.ready_places_move') }}</p>
        </div>
        <template v-if="data.open.length">
            <h2 class="fs-h2">{{ t('c_firststart.community_open') }}</h2>
            <div class="fs-row">
                <a v-for="o in data.open" :key="o.id" class="fs-btn fs-btn--ghost" :href="o.href">{{ t('c_firststart.community_open_' + o.id) }}</a>
            </div>
        </template>
    </template>
</template>
