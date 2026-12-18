<script setup>
/**
 * FirstStart/UsesStep - the screen "What you want". Check all that apply. POST /first-start/uses
 * stores the answers and switches on the parts they need; the map lives in one place,
 * App\Services\FirstStart\FirstStartUses::MAP. The box owner answers this screen.
 *
 * Props
 *   initial  list of answer ids
 * Emits
 *   done  { uses, kits, switched_on, from_main, steps }  (steps = the later screens to add:
 *         people, reach, organization, community)
 *   done  { uses: [], kits: ['individual'], switched_on: [], from_main: [], steps: [], skipped: true }
 */
import { computed, nextTick, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import ChoiceTiles from './ChoiceTiles.vue';
import { firstStartPost } from './firstStartApi.js';

/* The answer ids of the approved design. The server refuses any other id. */
const USE_IDS = ['assistant', 'household', 'org', 'business', 'trade', 'community', 'host'];
const ICONS = { assistant: 'message-square', household: 'home', org: 'users', business: 'briefcase', trade: 'scale', community: 'landmark', host: 'globe' };

const props = defineProps({
    initial: { type: Array, default: () => [] },
});
const emit = defineEmits(['done']);
const { t } = useI18n();

const uses = ref(props.initial.filter((u) => USE_IDS.includes(u)));
const busy = ref(false);
const error = ref('');
const heading = ref(null);

const options = computed(() => USE_IDS.map((id) => ({
    value: id, title: t('c_firststart.use_' + id), desc: t('c_firststart.use_' + id + '_desc'), icon: ICONS[id],
})));

onMounted(async () => { await nextTick(); heading.value?.focus(); });

async function save() {
    if (!uses.value.length) { error.value = t('c_firststart.uses_need'); return; }
    busy.value = true;
    error.value = '';
    try {
        emit('done', await firstStartPost('uses', { uses: uses.value }, t));
    } catch (e) {
        error.value = e.message === 'failed' ? t('c_firststart.error_generic') : e.message;
    } finally {
        busy.value = false;
    }
}

function skip() {
    emit('done', { uses: [], kits: ['individual'], switched_on: [], from_main: [], steps: [], skipped: true });
}
</script>

<template>
    <form class="max-w-2xl mx-auto w-full grid gap-6" @submit.prevent="save">
        <h1 ref="heading" tabindex="-1" class="text-3xl font-semibold text-gov-fg">{{ t('c_firststart.uses_title') }}</h1>
        <p class="text-lg text-gov-fg-muted">{{ t('c_firststart.uses_intro') }}</p>
        <div v-if="error" role="alert" class="text-status-danger text-lg">{{ error }}</div>
        <ChoiceTiles v-model="uses" many :options="options" :label="t('c_firststart.uses_title')" />
        <div class="flex gap-3">
            <button type="button" class="btn min-h-14 text-lg" :disabled="busy" @click="skip">{{ t('c_firststart.skip') }}</button>
            <button data-fs-next type="submit" class="btn btn--primary min-h-14 text-lg flex-1" :disabled="busy">
                {{ busy ? t('c_firststart.saving') : t('c_firststart.continue') }}
            </button>
        </div>
    </form>
</template>
