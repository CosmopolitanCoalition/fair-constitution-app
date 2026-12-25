<script setup>
/**
 * household-rules lane (W-0720): who may use the organization's credentials.
 * The agent and members who hold the credentials task grant a member the use of a credential, with
 * named uses and an end time, and withdraw it. The secret is never sent to this page. Revealing,
 * moving and removing a credential stay with the agent on the Connections page.
 * The agent also sees ended grants and who made each one. Anybody else sees nothing here.
 */
import { onMounted, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import { csrfFetch } from '@/lib/csrf';
import { parseTs } from '@/lib/workspaceApi';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { listText } from '@/lib/listText.js';

const props = defineProps({ organizationId: { type: String, required: true } });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const base = `/organizations/${props.organizationId}/credential-grants`;
const view = ref(null), busy = ref(false), error = ref(''), notice = ref('');
const form = reactive({ credential_id: '', member_id: '', days: 30, uses: ['connect'] });
const when = v => (v ? localeFmt.dateTime(parseTs(v), { dateStyle: 'medium' }) : '');
const useLabel = key => t(`c_personal.hrl_use_${key}`);
const whenExact = v => (v ? localeFmt.dateTime(parseTs(v), { dateStyle: 'medium', timeStyle: 'short' }) : '');
// One sentence for one entry of the organization's audit record.
const recordLine = e => ({
    task_granted: t('c_personal.hrl_ocg_rec_task_granted', { actor: e.actor, subject: e.subject, task: e.task }),
    task_revoked: t('c_personal.hrl_ocg_rec_task_revoked', { actor: e.actor, subject: e.subject, task: e.task }),
    credential_use_granted: t('c_personal.hrl_ocg_rec_use_granted', { actor: e.actor, subject: e.subject, credential: e.credential }),
    credential_use_withdrawn: t('c_personal.hrl_ocg_rec_use_withdrawn', { actor: e.actor, subject: e.subject, credential: e.credential }),
}[e.event] || e.event);

async function call(method, path, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(base + path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (j.state) view.value = j.state;
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        view.value = j;
        if (done) notice.value = done;
        return true;
    } catch (e) { error.value = e.message; return false; } finally { busy.value = false; }
}
const grant = () => call('POST', '', { ...form, days: Number(form.days) }, t('c_personal.hrl_ocg_granted')).then(ok => { if (ok) form.member_id = ''; });
const withdraw = g => call('DELETE', `/${g.id}`, null, t('c_personal.hrl_ocg_withdrawn'));
onMounted(() => call('GET', ''));
</script>

<template>
    <FrameCard v-if="view && view.may_grant" :title="t('c_personal.hrl_ocg_title')">
        <p class="muted">{{ view.is_agent ? t('c_personal.hrl_ocg_note_agent') : t('c_personal.hrl_ocg_note_staff') }}</p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <p v-if="!view.credentials.length" class="muted">{{ t('c_personal.hrl_ocg_none') }}</p>
        <form v-else class="stack" @submit.prevent="grant">
            <label class="stack">{{ t('c_personal.hrl_ocg_credential') }}
                <select v-model="form.credential_id" class="select" required>
                    <option value="" disabled>{{ t('c_personal.hrl_ocg_choose') }}</option>
                    <option v-for="c in view.credentials" :key="c.id" :value="c.id">{{ c.name }}<template v-if="c.provider"> · {{ c.provider }}</template></option>
                </select>
            </label>
            <label class="stack">{{ t('c_personal.hrl_ocg_member') }}
                <select v-model="form.member_id" class="select" required>
                    <option value="" disabled>{{ t('c_personal.hrl_ocg_choose') }}</option>
                    <option v-for="m in view.members" :key="m.id" :value="m.id">{{ m.name }}</option>
                </select>
            </label>
            <fieldset class="stack">
                <legend>{{ t('c_personal.hrl_ocg_uses') }}</legend>
                <label v-for="u in view.uses" :key="u" class="cluster"><input v-model="form.uses" type="checkbox" :value="u" :disabled="u === 'connect'"> {{ useLabel(u) }}</label>
            </fieldset>
            <label class="stack">{{ t('c_personal.hrl_ocg_days') }}
                <input v-model="form.days" type="number" min="1" :max="view.max_days" required class="field-input">
            </label>
            <div><button type="submit" class="btn btn--primary" :disabled="busy">{{ t('c_personal.hrl_ocg_grant') }}</button></div>
        </form>

        <h4>{{ t('c_personal.hrl_ocg_grants') }}</h4>
        <p v-if="!view.grants.length" class="muted">{{ t('c_personal.hrl_ocg_no_grants') }}</p>
        <ul v-else class="settings-list">
            <li v-for="g in view.grants" :key="g.id">
                <p><strong>{{ g.grantee }}</strong> <span class="muted">· {{ g.credential }} · {{ listText(g.uses.map(useLabel)) }}</span></p>
                <p class="muted">
                    {{ g.by_agent ? t('c_personal.hrl_ocg_by_agent', { name: g.granted_by }) : t('c_personal.hrl_ocg_by_staff', { name: g.granted_by }) }}
                    <template v-if="g.revoked_at"> · {{ t('c_personal.hrl_ocg_ended_on', { date: when(g.revoked_at) }) }}</template>
                    <template v-else-if="g.expires_at"> · {{ t('c_personal.hrl_ocg_until', { date: when(g.expires_at) }) }}</template>
                </p>
                <button v-if="g.active" type="button" class="btn btn--ghost" :disabled="busy" @click="withdraw(g)">{{ t('c_personal.hrl_ocg_withdraw') }}</button>
            </li>
        </ul>

        <!-- Wave V, W-0720: the organization's audit record. Each task grant, task revoke, credential grant and withdrawal. -->
        <h4>{{ t('c_personal.hrl_ocg_record') }}</h4>
        <p class="muted">{{ t('c_personal.hrl_ocg_record_note') }}</p>
        <p v-if="!(view.record || []).length" class="muted">{{ t('c_personal.hrl_ocg_record_none') }}</p>
        <ol v-else class="settings-list">
            <li v-for="e in view.record" :key="e.id">
                <p>{{ recordLine(e) }}</p>
                <p class="muted">{{ whenExact(e.at) }}<template v-if="e.audit_seq"> · {{ t('c_personal.hrl_ocg_record_entry', { n: e.audit_seq }) }}</template></p>
            </li>
        </ol>
    </FrameCard>
</template>

<style scoped>
/* Lane R3: rows put the name first and the action at the row end; long words wrap; a wide table scrolls inside itself. */
.org-split { justify-content: space-between; flex-wrap: wrap; }
.org-split > :first-child { min-inline-size: 0; overflow-wrap: anywhere; }
.org-pre { white-space: pre-wrap; overflow-wrap: anywhere; }
.org-scroll { overflow-x: auto; max-inline-size: 100%; }
:deep(.btn), :deep(input:not([type=checkbox]):not([type=radio])), :deep(select) { min-block-size: var(--frame-target, 2.75rem); }
</style>
