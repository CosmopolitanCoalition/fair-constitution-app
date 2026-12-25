<script setup>
/** W-1114: how a person gets the export file of their own account from each service, step by step. */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { EXPORT_PAGES, platformName } from '@/lib/socialPages.js';

const props = defineProps({ exports: { type: Array, default: () => [] } });
const { t } = useI18n();
const chosen = ref('');
const which = computed(() => (EXPORT_PAGES[chosen.value] ? chosen.value : ''));
const steps = computed(() => (which.value ? [1, 2, 3].map((n) => t(`c_outsocial.get_${which.value}_${n}`)) : []));
const list = computed(() => props.exports.filter((p) => EXPORT_PAGES[p]));
</script>

<template>
    <section class="frame-card" aria-labelledby="so-get">
        <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="info" size="sm" /></span><h2 id="so-get">{{ t('c_outsocial.get_title') }}</h2></div>
        <p class="muted">{{ t('c_outsocial.get_intro') }}</p>
        <Field :label="t('c_outsocial.get_which')">
            <template #control="{ id }"><select :id="id" v-model="chosen" class="select">
                <option value="">{{ t('c_outsocial.get_choose') }}</option>
                <option v-for="p in list" :key="p" :value="p">{{ platformName(t, p) }}</option>
            </select></template>
        </Field>
        <div v-if="which" aria-live="polite">
            <ol><li v-for="s in steps" :key="s">{{ s }}</li><li>{{ t('c_outsocial.get_last') }}</li></ol>
            <p class="muted">{{ t('c_outsocial.get_names') }}</p>
            <p><a class="btn btn--secondary" :href="EXPORT_PAGES[which]" target="_blank" rel="noopener"><Icon name="external-link" size="sm" />{{ t('c_outsocial.at_service', { name: platformName(t, which) }) }}</a></p>
        </div>
    </section>
</template>

<style scoped>
ol { display: grid; gap: var(--space-2); padding-inline-start: var(--space-5); }
</style>
