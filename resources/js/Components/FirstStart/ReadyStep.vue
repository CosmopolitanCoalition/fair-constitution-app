<script setup>
/**
 * FirstStart/ReadyStep - the screen "Your box is ready". A summary of what is on inside the box,
 * with no outside connection. Reads POST /first-start/summary.
 *
 * Props
 *   summary  a summary to show instead of reading one (for the engine's own preview)
 * Emits
 *   done  the summary: { box_name, person, sign_in, uses, steps, kits_on, household, places, box_place }
 *         steps = the later screens the answers of "What you want" add, in flow order
 */
import { computed, nextTick, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PlaceCrumbs from './PlaceCrumbs.vue';
import { firstStartPost } from './firstStartApi.js';

const props = defineProps({
    summary: { type: Object, default: null },
});
const emit = defineEmits(['done']);
const { t } = useI18n();

const data = ref(props.summary);
const error = ref('');
const heading = ref(null);

const firstPlace = computed(() => data.value?.places?.[0] || null);

onMounted(async () => {
    if (!data.value) {
        try {
            data.value = await firstStartPost('summary', {}, t);
        } catch (e) {
            error.value = e.message === 'failed' ? t('c_firststart.error_generic') : e.message;
        }
    }
    await nextTick();
    heading.value?.focus();
});
</script>

<template>
    <section class="max-w-2xl mx-auto w-full grid gap-6">
        <h1 ref="heading" tabindex="-1" class="text-3xl font-semibold text-gov-fg">{{ t('c_firststart.ready_title') }}</h1>
        <p class="text-lg text-gov-fg-muted">{{ t('c_firststart.ready_intro') }}</p>
        <div v-if="error" role="alert" class="text-status-danger text-lg">{{ error }}</div>

        <dl v-if="data" class="grid gap-4 rounded-xl border-2 border-gov-border bg-gov-surface p-5 text-lg">
            <div v-if="data.box_name">
                <dt class="text-gov-fg-subtle">{{ t('c_firststart.ready_box') }}</dt>
                <dd class="font-semibold text-gov-fg">{{ data.box_name }}</dd>
            </div>
            <div>
                <dt class="text-gov-fg-subtle">{{ t('c_firststart.ready_person') }}</dt>
                <dd class="font-semibold text-gov-fg">{{ data.person }}</dd>
            </div>
            <div v-if="data.sign_in">
                <dt class="text-gov-fg-subtle">{{ t('c_firststart.ready_signin') }}</dt>
                <dd class="text-gov-fg">{{ t('c_firststart.ready_signin_' + data.sign_in) }}</dd>
            </div>
            <div v-if="data.household">
                <dt class="text-gov-fg-subtle">{{ t('c_firststart.ready_household') }}</dt>
                <dd class="text-gov-fg">{{ data.household.name }}</dd>
            </div>
            <div>
                <dt class="text-gov-fg-subtle">{{ t('c_firststart.ready_places') }}</dt>
                <dd class="text-gov-fg grid gap-2">
                    <span v-if="!firstPlace">{{ t('c_firststart.ready_places_none') }}</span>
                    <template v-for="p in data.places" :key="p.id">
                        <span class="font-semibold">{{ p.label }}</span>
                        <PlaceCrumbs v-if="p.chain && p.chain.length" :chain="p.chain" :label="p.label" />
                        <span v-else>{{ t('c_firststart.ready_places_move') }}</span>
                    </template>
                </dd>
            </div>
            <div>
                <dt class="text-gov-fg-subtle">{{ t('c_firststart.ready_parts') }}</dt>
                <dd>
                    <ul class="flex flex-wrap gap-2">
                        <li v-for="k in data.kits_on" :key="k" class="rounded-full border border-gov-border px-3 py-1 text-gov-fg">{{ t('c_firststart.kit_' + k) }}</li>
                    </ul>
                </dd>
            </div>
            <div v-if="data.steps && data.steps.length">
                <dt class="text-gov-fg-subtle">{{ t('c_firststart.ready_next') }}</dt>
                <dd>
                    <ul class="list-disc ps-6 text-gov-fg">
                        <li v-for="s in data.steps" :key="s">{{ t('c_firststart.step_' + s) }}</li>
                    </ul>
                </dd>
            </div>
        </dl>

        <button data-fs-next type="button" class="btn btn--primary min-h-14 text-lg" :disabled="!data" @click="emit('done', data)">
            {{ t('c_firststart.continue') }}
        </button>
    </section>
</template>
