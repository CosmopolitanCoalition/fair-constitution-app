<script setup>
/**
 * Lane home-shares (W-0729): the home folders page. A person makes a share password for the home
 * file share (shown once), reads the address to type on a Windows PC, a Mac and a phone, and sees
 * the files of their own folder. The head of a household sets whether a child may write and
 * whether a guest may read. The password field is plain text, never a password field.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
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
    <SettingsShell current="folders" :title="t('c_personal.hsh_title')">
        <p class="muted">{{ t('c_personal.hsh_intro') }}</p>
        <p v-if="!state.ready" class="warn">{{ t('c_personal.hsh_not_ready') }}</p>
        <p v-else-if="state.problem" class="warn">{{ state.problem }}</p>
        <p v-if="state.ready && !state.installed" class="muted">{{ t('c_personal.hsh_bundle_note') }}</p>
        <p v-if="error" class="warn" role="alert">{{ error }}</p>

        <section class="card">
            <h2>{{ t('c_personal.hsh_password_head') }}</h2>
            <p class="muted">{{ t('c_personal.hsh_password_note') }}</p>
            <p v-if="state.username">{{ t('c_personal.hsh_name_is') }} <strong>{{ state.username }}</strong></p>
            <div v-if="made" class="shown" aria-live="polite">
                <p>{{ t('c_personal.hsh_shown_once') }}</p>
                <Field :label="t('c_personal.hsh_password_label')"><template #control="{ id }">
                    <input :id="id" type="text" readonly :value="made.password" autocomplete="off" spellcheck="false" class="field-input shown-key" @focus="$event.target.select()">
                </template></Field>
            </div>
            <p v-else-if="state.live" class="muted">{{ t('c_personal.hsh_live') }}</p>
            <div class="row">
                <Btn variant="primary" :disabled="busy || !state.ready" @click="makePassword">{{ state.live ? t('c_personal.hsh_make_new') : t('c_personal.hsh_make') }}</Btn>
                <Btn v-if="state.live" variant="secondary" :disabled="busy" @click="revoke">{{ t('c_personal.hsh_revoke') }}</Btn>
            </div>
        </section>

        <section class="card">
            <h2>{{ t('c_personal.hsh_open_head') }}</h2>
            <p v-if="!state.shares || !state.shares.length" class="muted">{{ t('c_personal.hsh_no_shares') }}</p>
            <div v-for="s in state.shares || []" :key="s.name" class="share">
                <h3>{{ s.comment }}</h3>
                <p class="muted">{{ s.writes ? t('c_personal.hsh_can_write') : t('c_personal.hsh_read_only') }}</p>
                <dl>
                    <dt>{{ t('c_personal.hsh_windows') }}</dt><dd><code>{{ s.windows }}</code></dd>
                    <dt>{{ t('c_personal.hsh_mac') }}</dt><dd><code>{{ s.mac }}</code></dd>
                    <dt>{{ t('c_personal.hsh_phone') }}</dt><dd><code>{{ s.phone }}</code></dd>
                </dl>
            </div>
            <p class="muted">{{ t('c_personal.hsh_sign_in_note') }}</p>
        </section>

        <section v-if="(state.households || []).length" class="card">
            <h2>{{ t('c_personal.hsh_household_head') }}</h2>
            <div v-for="h in state.households" :key="h.id" class="share">
                <h3>{{ h.name }}</h3>
                <CheckboxField v-model="h.child_write" :disabled="!h.can_change || busy">{{ t('c_personal.hsh_child_write') }}</CheckboxField>
                <Field :label="t('c_personal.hsh_guest_access')"><template #control="{ id }">
                    <select :id="id" v-model="h.guest_access" class="select" :disabled="!h.can_change || busy">
                        <option value="read">{{ t('c_personal.hsh_guest_read') }}</option>
                        <option value="none">{{ t('c_personal.hsh_guest_none') }}</option>
                    </select>
                </template></Field>
                <Btn v-if="h.can_change" variant="secondary" :disabled="busy" @click="saveRules(h)">{{ t('c_personal.hsh_save') }}</Btn>
                <p v-else class="muted">{{ t('c_personal.hsh_head_only') }}</p>
            </div>
        </section>

        <section class="card">
            <h2>{{ t('c_personal.hsh_files_head') }}</h2>
            <p v-if="!(state.files || []).length" class="muted">{{ t('c_personal.hsh_no_files') }}</p>
            <ul>
                <li v-for="f in state.files || []" :key="f.name">
                    <a :href="`/settings/folders/file?path=${encodeURIComponent(f.name)}`">{{ f.name }}</a>
                    <span class="muted"> {{ size(f.bytes) }}</span>
                </li>
            </ul>
            <p class="muted">{{ t('c_personal.hsh_files_note') }}</p>
        </section>
    </SettingsShell>
</template>

<style scoped>
.card { border: 1px solid var(--border, #ccc); border-radius: 8px; padding: 1rem; margin: 1rem 0; }
.row { display: flex; gap: .5rem; flex-wrap: wrap; margin-top: .5rem; }
.share { margin: .75rem 0; }
.shown-key { font-family: monospace; font-size: 1.1rem; max-width: 28rem; }
.warn { color: var(--danger, #a00); }
.muted { opacity: .8; }
dl { display: grid; grid-template-columns: max-content 1fr; gap: .25rem 1rem; }
code { user-select: all; word-break: break-all; }
</style>
