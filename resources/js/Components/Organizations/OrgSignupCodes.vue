<script setup>
/**
 * W-1120: the sign-up codes of an organization, on its accounts section, for an officer. Members of the
 * organization can choose it as the receiver of their sign-up credit. The owner of the box decides if
 * everybody can. Nobody else sees this section.
 */
import { ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import SignupCodes from '@/Components/Settings/SignupCodes.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ organizationId: { type: String, required: true } });
const { t } = useI18n();
const codes = ref(null), busy = ref(false), error = ref(''), notice = ref('');

async function call(method, data) {
    const id = props.organizationId;
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/organizations/${id}/sign-up-credits`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined }, t);
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        if (id === props.organizationId) codes.value = j.codes;
        if (data) notice.value = data.code ? t('c_personal.suc_saved') : t('c_personal.suc_removed');
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
watch(() => props.organizationId, () => { codes.value = null; call('GET'); }, { immediate: true });
const shownTo = () => (codes.value.some((c) => c.shown_to === 'everybody') ? t('c_personal.suc_org_everybody') : t('c_personal.suc_org_members'));
</script>

<template>
    <FrameCard v-if="codes?.length" :title="t('c_personal.suc_title')">
        <p>{{ t('c_personal.suc_org_body') }}</p>
        <p v-if="codes.some((c) => c.code)">{{ shownTo() }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <SignupCodes :codes="codes" :busy="busy" @save="(line) => call('PUT', line)" />
    </FrameCard>
</template>
