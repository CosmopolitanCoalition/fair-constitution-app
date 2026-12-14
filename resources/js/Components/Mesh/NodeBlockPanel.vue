<script setup>
/**
 * Lane node-block-receipts (W-0691): the block part of one node on the mesh health page.
 * A blocked node shows who blocked it, when, why and how many of its requests were refused since.
 * The node operator presses Block with a reason, after the password and the second factor again.
 * Unblock asks the operators to approve the end of the block on the links page, the same
 * approval as a new key for a known node. Everyone else reads.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({ node: { type: Object, required: true } });
const emit = defineEmits(['changed']);
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const open = ref(''), reason = ref(''), password = ref(''), code = ref('');
const busy = ref(false), error = ref(''), notice = ref('');
const when = iso => (iso ? localeFmt.dateTime(new Date(iso)) : '');

function start(kind) { open.value = kind; error.value = ''; notice.value = ''; password.value = ''; code.value = ''; }

async function send() {
    busy.value = true; error.value = ''; notice.value = '';
    const kind = open.value;
    const body = { password: password.value, code: code.value || null };
    if (kind === 'block') body.reason = reason.value;
    try {
        const r = await csrfFetch(`/settings/mesh-health/${props.node.id}/${kind}`, {
            method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body),
        });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        open.value = ''; reason.value = ''; password.value = ''; code.value = '';
        notice.value = t(kind === 'block' ? 'c_personal.nbr_blocked_done' : 'c_personal.nbr_unblock_asked_done');
        emit('changed', j);
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
</script>

<template>
    <div class="nbr">
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <template v-if="node.block">
            <p class="cluster"><StatusBadge tone="danger">{{ t('c_personal.nbr_blocked') }}</StatusBadge></p>
            <p>{{ t('c_personal.nbr_blocked_by', { name: node.block.by, at: when(node.block.at) }) }}</p>
            <p>{{ t('c_personal.nbr_blocked_reason', { reason: node.block.reason }) }}</p>
            <p>{{ t('c_personal.nbr_refused_since', { n: node.block.refused }) }}</p>
            <p class="muted">{{ t('c_personal.nbr_blocked_rule') }}</p>
            <p v-if="node.block.unblock_waiting" class="muted">
                {{ t('c_personal.nbr_unblock_waiting', { name: node.block.unblock_asked_by || '', at: when(node.block.unblock_asked_at) }) }}
                <a href="/node/links">{{ t('c_personal.nbr_links_page') }}</a>
            </p>
            <Btn v-if="node.can_unblock && open !== 'unblock'" variant="secondary" :disabled="busy" @click="start('unblock')">{{ t('c_personal.nbr_unblock') }}</Btn>
        </template>
        <Btn v-else-if="node.can_block && open !== 'block'" variant="secondary" :disabled="busy" @click="start('block')">{{ t('c_personal.nbr_block') }}</Btn>

        <form v-if="open" class="stack" @submit.prevent="send">
            <p class="muted">{{ t(open === 'block' ? 'c_personal.nbr_block_note' : 'c_personal.nbr_unblock_note') }}</p>
            <Field v-if="open === 'block'" :label="t('c_personal.nbr_reason')" :hint="t('c_personal.nbr_reason_hint')" required>
                <template #control="{ id }"><textarea :id="id" v-model="reason" class="field-input" rows="2" maxlength="300" required /></template>
            </Field>
            <Field :label="t('c_personal.nbr_password')" required>
                <template #control="{ id }"><input :id="id" v-model="password" type="password" autocomplete="current-password" class="field-input" required></template>
            </Field>
            <Field :label="t('c_personal.nbr_code')" :hint="t('c_personal.nbr_code_hint')">
                <template #control="{ id }"><input :id="id" v-model="code" inputmode="numeric" autocomplete="one-time-code" class="field-input" maxlength="20"></template>
            </Field>
            <p class="cluster">
                <Btn type="submit" variant="primary" :disabled="busy">{{ t(open === 'block' ? 'c_personal.nbr_block_confirm' : 'c_personal.nbr_unblock_confirm') }}</Btn>
                <Btn variant="secondary" :disabled="busy" @click="open = ''">{{ t('c_personal.nbr_cancel') }}</Btn>
            </p>
        </form>
    </div>
</template>

<style scoped>
.nbr { margin-top: 0.75rem; }
</style>
