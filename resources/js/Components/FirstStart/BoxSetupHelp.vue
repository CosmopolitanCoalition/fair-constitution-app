<script setup>
/* Two buttons for the person at a new box: "No sound?" and "Remote login" (Components/Box). Each opens its
 * controls in place. Nobody has to open them. They show only on a device that may use them: the one that
 * runs the first start at home, or the signed-in owner. `only` keeps one of the two. */
import { computed, nextTick, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import BoxRemoteLogin from '@/Components/Box/BoxRemoteLogin.vue'
import BoxSound from '@/Components/Box/BoxSound.vue'
import FsIcon from '@/Components/FirstStart/FsIcon.vue'
import { useBoxControl } from '@/composables/useBoxControl.js'

const props = defineProps({ flow: { type: Object, required: true }, only: { type: String, default: null } })
const { t } = useI18n()
const box = useBoxControl({ failed: () => t('c_personal.failed') })
const open = ref('')
const id = `bsh-${useId()}`
const buttons = computed(() => [['sound', 'speaker', 'c_personal.bxc_no_sound'], ['login', 'device', 'c_personal.bxc_login_title']].filter(([k]) => !props.only || props.only === k))
// A practice run changes nothing on the box.
const shows = computed(() => props.flow.mode !== 'practice' && box.state.value !== null && !box.refused.value)
// The opened part can be below the edge of the screen. A person with a remote sees it at once.
const panel = ref(null)
const toPanel = () => nextTick(() => panel.value?.scrollIntoView({ block: 'end' }))
watch(open, (is) => { if (is) toPanel() })
</script>

<template>
    <!-- data-fs-own-keys: on the opening screen Enter and Space work these controls (Run.vue). -->
    <div v-if="shows" class="fs-boxhelp" :class="{ 'fs-boxhelp--wide': open === 'login' }" data-fs-own-keys>
        <div class="fs-boxhelp-row">
            <button v-for="[k, icon, words] in buttons" :key="k" type="button" class="fs-btn fs-btn--ghost" :aria-expanded="open === k ? 'true' : 'false'" :aria-controls="open === k ? id : undefined"
                    :data-box-help="k" @click="open = open === k ? '' : k"><FsIcon :name="icon" />{{ t(words) }}</button>
        </div>
        <div v-if="open" :id="id" ref="panel" class="fs-panel">
            <BoxSound v-if="open === 'sound'" :box="box" />
            <BoxRemoteLogin v-else :box="box" />
        </div>
    </div>
</template>

<style scoped>
.fs-boxhelp { margin-block: .5rem; inline-size: min(40rem, 100%); cursor: auto; }
.fs-boxhelp--wide { inline-size: min(66rem, 100%); }
.fs-boxhelp-row { display: flex; flex-wrap: wrap; gap: .75rem; justify-content: center; }
.fs-boxhelp-row .fs-btn { font-size: 1.125rem; padding: 0 1.25em; }
.fs-boxhelp-row svg { inline-size: 1.35rem; block-size: 1.35rem; }
</style>
