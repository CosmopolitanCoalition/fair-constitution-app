<script setup>
/**
 * W-1114: on an own public post of the feed: does the post go out to the people who follow the open
 * profile. The box is asked when the person opens this part, so the feed itself asks nothing more.
 */
import { ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import { ask } from '@/lib/socialPages.js';

const props = defineProps({ post: { type: String, required: true } });
const { t } = useI18n();
const state = ref(null), none = ref(false), busy = ref(false), error = ref('');

async function call(method = 'GET', body = null) {
    busy.value = true; error.value = '';
    try { state.value = await ask(`/settings/open-social/posts/${props.post}`, method, body); none.value = false; } catch (e) {
        if (e.status === 404) none.value = true; else error.value = e.message || t('c_outsocial.failed');
    } finally { busy.value = false; }
}
</script>

<template>
    <details class="so-open" @toggle="$event.target.open && !state && call()">
        <summary>{{ t('c_outsocial.ps_title') }}</summary>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <p v-if="none">{{ t('c_outsocial.ps_none') }} <Link href="/settings/open-profile">{{ t('c_outsocial.op_title') }}</Link></p>
        <template v-else-if="state">
            <p role="status">{{ t(`c_outsocial.ps_${state.state}`) }}</p>
            <div class="frame-card-foot">
                <Btn v-if="['held', 'withdrawn'].includes(state.state)" variant="secondary" size="sm" :disabled="busy" @click="call('PUT', { out: true })">{{ t('c_outsocial.ps_send') }}</Btn>
                <Btn v-if="['out', 'waiting', 'listed'].includes(state.state)" variant="ghost" size="sm" :disabled="busy" @click="call('PUT', { out: false })">{{ t('c_outsocial.ps_back') }}</Btn>
                <a v-if="/^https:/.test(state.link || '')" class="btn btn--ghost btn--sm" :href="state.link" target="_blank" rel="noopener">{{ t('c_outsocial.see_post') }}</a>
            </div>
        </template>
    </details>
</template>

<style scoped>
.so-open p { margin: 0; }
summary { min-block-size: 2.75rem; display: flex; align-items: center; cursor: pointer; }
</style>
