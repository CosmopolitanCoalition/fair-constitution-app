<script setup>
/* Lane S5, step "find": find a box of the household and ask to join it (FindBoxStep, lane S3,
 * through StartJoin and the node link). The answer keeps what the other box reported about itself. */
import { useI18n } from 'vue-i18n'
import FindBoxStep from '@/Components/FirstStart/FindBoxStep.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const { t } = useI18n()

async function done(v) {
    try {
        await props.flow.answer({ joined: Boolean(v.joined), name: v.name || '', address: v.address || '', kind: v.kind || '', peer_id: v.peer_id || null })
        props.flow.next()
    } catch { /* the error line shows */ }
}
</script>

<template>
    <div v-if="flow.mine?.joined" class="fs-recap">
        <h1 id="fs-h" class="fs-h" tabindex="-1">{{ t('c_firststart.find_title') }}</h1>
        <p class="fs-lede">{{ t('c_firststart.find_joined', { name: flow.mine.name || flow.mine.address }) }}</p>
        <div class="fs-row"><button data-fs-next type="button" class="fs-btn fs-btn--primary" @click="flow.next()">{{ t('c_firststart.btn_next') }}</button></div>
    </div>
    <FindBoxStep v-else @done="done" @back="flow.back()" />
</template>
