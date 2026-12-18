<script setup>
/**
 * Lane home-shares (W-0729): the home folders page. A person makes a share password for the home
 * file share (shown once), reads the address to type on a Windows PC, a Mac and a phone, and sees
 * the files of their own folder. The head of a household sets whether a child may write and
 * whether a guest may read. The password field is plain text, never a password field.
 * Lane R2: the page sits in the one frame (Household space), with token styles only.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import HomeIcon from '@/Components/Household/HomeIcon.vue';
import HhStatus from '@/Components/Household/HhStatus.vue';
import '../../../css/cga/household.css';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ state: Object });
const { t } = useI18n();
const state = ref(props.state || {});
const made = ref(null);
const busy = ref(false), error = ref('');

async function call(path, method, body) {
    busy.value = true; error.value = '';
    try {
        const r = await csrfFetch(`/settings/folders${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) { error.value = j.message || t('c_personal.hsh_failed'); return null; }
        if (j.state) state.value = j.state;
        return j;
    } finally { busy.value = false; }
}

async function makePassword() {
    const j = await call('/password', 'POST');
    if (j && j.made) made.value = j.made;
}
async function revoke() {
    if (!window.confirm(t('c_personal.hsh_revoke_confirm'))) return;
    made.value = null;
    await call('/password', 'DELETE');
}
function saveRules(h) {
    call(`/households/${h.id}`, 'POST', { child_write: !!h.child_write, guest_access: h.guest_access });
}
const size = (n) => (n >= 1048576 ? `${(n / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(n / 1024))} KB`);
</script>

<template>
    <div class="frame-page hh-page">
        <SpaceHead space="household" :title="t('c_personal.hsh_title')" :intro="t('c_personal.hsh_intro')" />
        <HhStatus :error="error || (!state.ready ? t('c_personal.hsh_not_ready') : state.problem || '')" :info="state.ready && !state.installed ? t('c_personal.hsh_bundle_note') : ''" />

        <div class="frame-grid">
            <FrameCard :title="t('c_personal.hsh_password_head')">
                <p class="hh-note">{{ t('c_personal.hsh_password_note') }}</p>
                <p v-if="state.username">{{ t('c_personal.hsh_name_is') }} <strong>{{ state.username }}</strong></p>
                <div v-if="made" class="hh-stack" aria-live="polite">
                    <p class="hh-msg hh-msg--ok"><Icon name="key" size="sm" />{{ t('c_personal.hsh_shown_once') }}</p>
                    <Field :label="t('c_personal.hsh_password_label')"><template #control="{ id }">
                        <input :id="id" type="text" readonly :value="made.password" autocomplete="off" spellcheck="false" class="field-input fsh-key" @focus="$event.target.select()">
                    </template></Field>
                </div>
                <p v-else-if="state.live"><span class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.hsh_live') }}</span></p>
                <div class="hh-actions">
                    <Btn variant="primary" :disabled="busy || !state.ready" @click="makePassword">{{ state.live ? t('c_personal.hsh_make_new') : t('c_personal.hsh_make') }}</Btn>
                    <Btn v-if="state.live" variant="danger" :disabled="busy" @click="revoke">{{ t('c_personal.hsh_revoke') }}</Btn>
                </div>
            </FrameCard>

            <FrameCard :title="t('c_personal.hsh_open_head')">
                <EmptyState v-if="!state.shares || !state.shares.length" icon="box" :title="t('c_personal.hsh_no_shares')" />
                <div v-for="s in state.shares || []" :key="s.name" class="hh-stack fsh-share">
                    <p class="hh-actions"><HomeIcon name="folder" /><strong>{{ s.comment }}</strong>
                        <span class="frame-chip" :class="s.writes ? 'frame-chip--ok' : 'frame-chip--muted'"><Icon :name="s.writes ? 'check' : 'lock'" size="sm" />{{ s.writes ? t('c_personal.hsh_can_write') : t('c_personal.hsh_read_only') }}</span>
                    </p>
                    <dl class="fsh-dl">
                        <dt>{{ t('c_personal.hsh_windows') }}</dt><dd><code>{{ s.windows }}</code></dd>
                        <dt>{{ t('c_personal.hsh_mac') }}</dt><dd><code>{{ s.mac }}</code></dd>
                        <dt>{{ t('c_personal.hsh_phone') }}</dt><dd><code>{{ s.phone }}</code></dd>
                    </dl>
                </div>
                <p class="hh-note">{{ t('c_personal.hsh_sign_in_note') }}</p>
            </FrameCard>
        </div>

        <FrameCard v-if="(state.households || []).length" :title="t('c_personal.hsh_household_head')">
            <ul class="frame-list">
                <li v-for="h in state.households" :key="h.id" class="frame-row">
                    <span class="hh-lead" aria-hidden="true"><HomeIcon name="house" /></span>
                    <span class="frame-row-main"><span class="frame-row-t">{{ h.name }}</span></span>
                    <span v-if="!h.can_change" class="frame-chip frame-chip--muted"><Icon name="lock" size="sm" />{{ t('c_personal.hsh_head_only') }}</span>
                    <div class="hh-full hh-form">
                        <CheckboxField v-model="h.child_write" :disabled="!h.can_change || busy">{{ t('c_personal.hsh_child_write') }}</CheckboxField>
                        <Field :label="t('c_personal.hsh_guest_access')"><template #control="{ id }">
                            <select :id="id" v-model="h.guest_access" class="select" :disabled="!h.can_change || busy">
                                <option value="read">{{ t('c_personal.hsh_guest_read') }}</option>
                                <option value="none">{{ t('c_personal.hsh_guest_none') }}</option>
                            </select>
                        </template></Field>
                        <Btn v-if="h.can_change" variant="secondary" :disabled="busy" @click="saveRules(h)">{{ t('c_personal.hsh_save') }}</Btn>
                    </div>
                </li>
            </ul>
        </FrameCard>

        <FrameCard :title="t('c_personal.hsh_files_head')">
            <EmptyState v-if="!(state.files || []).length" icon="file-text" :title="t('c_personal.hsh_no_files')" />
            <ul v-else class="frame-list">
                <li v-for="f in state.files || []" :key="f.name" class="frame-row">
                    <span class="hh-lead" aria-hidden="true"><Icon name="file-text" /></span>
                    <span class="frame-row-main"><a class="frame-row-t" :href="`/settings/folders/file?path=${encodeURIComponent(f.name)}`">{{ f.name }}</a></span>
                    <span class="frame-row-s">{{ size(f.bytes) }}</span>
                </li>
            </ul>
            <p class="hh-note">{{ t('c_personal.hsh_files_note') }}</p>
        </FrameCard>
    </div>
</template>

<style scoped>
.fsh-key { font-family: var(--font-mono); font-size: var(--text-lg); max-inline-size: 28rem; }
.fsh-share + .fsh-share { border-block-start: 1px solid var(--border); padding-block-start: var(--space-3); }
.fsh-dl { display: grid; grid-template-columns: max-content 1fr; gap: var(--space-1) var(--space-4); margin: 0; }
.fsh-dl dd { margin: 0; min-inline-size: 0; }
.fsh-dl code { user-select: all; overflow-wrap: anywhere; }
@media (max-width: 30rem) { .fsh-dl { grid-template-columns: 1fr; } }
</style>
