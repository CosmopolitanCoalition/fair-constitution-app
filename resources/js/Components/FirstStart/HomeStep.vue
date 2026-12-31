<script setup>
/**
 * FirstStart/HomeStep - the screen "Your home". The person says whether they live where the box is.
 * Their household of one is made once (Individual is the default; Community is optional), and a
 * person who lives here may name it. POST /first-start/home.
 *
 * Props
 *   initial  'live' | 'guest' | 'nohome' | null
 * Emits
 *   done  { member, household: { id, name }, just_you }
 */
import { computed, nextTick, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import ChoiceTiles from './ChoiceTiles.vue';
import { firstStartPost } from './firstStartApi.js';

const props = defineProps({
    initial: { type: String, default: null },
});
const emit = defineEmits(['done']);
const { t } = useI18n();

const member = ref(props.initial);
const householdName = ref('');
const busy = ref(false);
const error = ref('');
const heading = ref(null);
const home = ref(null); // the household on the other box of this person: { name, box }

const options = computed(() => [
    { value: 'live', title: t('c_firststart.home_live'), desc: t('c_firststart.home_live_desc'), icon: 'home' },
    { value: 'guest', title: t('c_firststart.home_guest'), desc: t('c_firststart.home_guest_desc'), icon: 'user' },
    { value: 'nohome', title: t('c_firststart.home_nohome'), desc: t('c_firststart.home_nohome_desc'), icon: 'building' },
]);

onMounted(async () => {
    try {
        home.value = (await firstStartPost('who/state', {}, t)).home ?? null;
        if (home.value && member.value === null) member.value = 'live';
    } catch { /* The page asks for the name then. */ }
    await nextTick();
    heading.value?.focus();
});

async function save() {
    if (member.value === null) return;
    busy.value = true;
    error.value = '';
    try {
        const body = { member: member.value };
        if (member.value === 'live' && householdName.value.trim()) body.household_name = householdName.value.trim();
        emit('done', await firstStartPost('home', body, t));
    } catch (e) {
        error.value = e.message === 'failed' ? t('c_firststart.error_generic') : e.message;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <form class="max-w-2xl mx-auto w-full grid gap-6" @submit.prevent="save">
        <h1 ref="heading" tabindex="-1" class="text-3xl font-semibold text-gov-fg">{{ t('c_firststart.home_title') }}</h1>
        <div v-if="error" role="alert" class="text-status-danger text-lg">{{ error }}</div>
        <ChoiceTiles v-model="member" :options="options" :label="t('c_firststart.home_title')" />
        <label v-if="member === 'live' && !home" class="grid gap-2">
            <span class="text-lg text-gov-fg">{{ t('c_firststart.home_name_label') }}</span>
            <input v-model="householdName" type="text" autocomplete="off" maxlength="120"
                class="min-h-14 text-xl rounded-xl border-2 border-gov-border bg-gov-surface text-gov-fg px-4 focus:outline-none focus-visible:ring-4 focus-visible:ring-gov-primary">
            <small class="text-gov-fg-muted">{{ t('c_firststart.home_name_hint') }}</small>
        </label>
        <p v-if="member !== 'nohome'" class="text-gov-fg-muted">{{ home && member === 'live' ? t('c_firststart.home_known', { name: home.name, box: home.box }) : t('c_firststart.home_just_you') }}</p>
        <button data-fs-next type="submit" class="btn btn--primary min-h-14 text-lg" :disabled="busy || member === null">
            {{ busy ? t('c_firststart.saving') : t('c_firststart.continue') }}
        </button>
    </form>
</template>
