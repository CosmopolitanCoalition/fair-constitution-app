<script setup>
/* Lane S5, step "orgstart": start an organization. Optional. Steps\OrgStartStep registers it through
 * the setup card path (OrganizationController::startFromCard, F-IND-012) with the shape picked here.
 * The person types the name; nothing is filled in for them. */
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import FsOption from '@/Components/FirstStart/FsOption.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const { t } = useI18n()
const SHAPES = [
    { id: 'trad', icon: 'contrast' }, { id: 'coop', icon: 'globe' }, { id: 'esop', icon: 'plus' }, { id: 'civic', icon: 'wave' },
]
const business = () => (props.flow.answers.uses?.uses || []).includes('business') && !(props.flow.answers.uses?.uses || []).includes('org')
const name = ref(props.flow.mine?.name || '')
const shape = ref(props.flow.mine?.shape || null)
const busy = ref(false)
const problem = ref('')

async function start() {
    problem.value = ''
    if (!name.value.trim() || !shape.value) {
        problem.value = t('c_firststart.org_need')
        return
    }
    busy.value = true
    try {
        const a = await props.flow.answer({ name: name.value.trim(), shape: shape.value })
        props.flow.say(a?.parked ? (a.message || t('c_firststart.org_parked')) : t('c_firststart.org_started', { name: a?.name || name.value.trim() }))
    } catch (e) {
        problem.value = e.message
    } finally {
        busy.value = false
    }
}
</script>

<template>
    <FsHead :eyebrow="t('c_firststart.ch_extras')" :title="business() ? t('c_firststart.org_title_business') : t('c_firststart.org_title')" :lede="t('c_firststart.org_lede')" />
    <template v-if="flow.mine?.shape">
        <p class="fs-lede" role="status">{{ flow.mine.parked ? (flow.mine.message || t('c_firststart.org_parked')) : t('c_firststart.org_started', { name: flow.mine.name }) }}</p>
        <p v-if="flow.mine.organization_id" class="fs-note"><a :href="'/organizations/' + flow.mine.organization_id + '?from=first-start'">{{ t('c_firststart.org_open') }}</a></p>
    </template>
    <template v-else>
        <label class="fs-field"><span>{{ t('c_firststart.org_name') }}</span>
            <input v-model="name" class="fs-inp" type="text" autocomplete="off" maxlength="120"></label>
        <div class="fs-opts fs-opts--one" role="radiogroup" :aria-label="t('c_firststart.org_shape')">
            <FsOption v-for="s in SHAPES" :key="s.id" :icon="s.icon" :checked="shape === s.id"
                      :title="t('c_firststart.org_shape_' + s.id)" :desc="t('c_firststart.org_shape_' + s.id + '_d')" @pick="shape = s.id; flow.blip()" />
        </div>
        <div class="fs-row">
            <button type="button" class="fs-btn fs-btn--primary" :aria-disabled="busy ? 'true' : 'false'" @click="start">{{ t('c_firststart.org_start') }}</button>
        </div>
        <p v-if="problem" class="fs-error" role="alert">{{ problem }}</p>
    </template>
</template>
