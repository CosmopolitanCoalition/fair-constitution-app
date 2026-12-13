<script setup>
/**
 * The page another app shares into (W-0548). The phone's share sheet opens it with a title, a text
 * and a link. The person edits the text, then keeps it as a note or sends it as a message.
 * Nothing is saved until the person presses a button. The shared words leave the address bar at once.
 */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';

const props = defineProps({ shared: Object });
const { t } = useI18n();
const DRAFT = 'cga.share.draft';
const title = ref(props.shared?.title || '');
const text = ref([props.shared?.text, props.shared?.url].filter(Boolean).join('\n\n'));
const busy = ref(false), error = ref(''), notice = ref(''), noteHref = ref(''), sentHref = ref('');
const conversations = ref(null); // null until the person asks for the list
const chosen = ref('');

onMounted(() => {
    // The shared words came in the address. They are taken out of it and out of the back button's memory.
    if (window.location.search) window.history.replaceState(window.history.state, '', window.location.pathname);
    // A draft that was not kept or sent yet comes back after a reload.
    try {
        const kept = JSON.parse(sessionStorage.getItem(DRAFT) || 'null');
        if (!text.value && kept) { title.value = kept.title || ''; text.value = kept.text || ''; }
    } catch { /* no draft */ }
    remember();
});
function remember() {
    try { sessionStorage.setItem(DRAFT, JSON.stringify({ title: title.value, text: text.value })); } catch { /* storage can be blocked */ }
}
function forget() {
    try { sessionStorage.removeItem(DRAFT); } catch { /* storage can be blocked */ }
}
async function request(path, method, data) {
    const r = await csrfFetch(path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}
async function act(fn) {
    busy.value = true; error.value = ''; notice.value = '';
    try { await fn(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const saveNote = () => act(async () => {
    await request('/workspace/api/notes', 'POST', { section: 'note', title: title.value || null, body: text.value });
    forget();
    notice.value = t('c_personal.phn_share_note_done');
    noteHref.value = '/workspace/notes';
});
const loadConversations = () => act(async () => {
    const j = await request('/messenger/conversations', 'GET');
    conversations.value = j.rows || [];
    chosen.value = conversations.value[0]?.key || '';
});
const send = () => act(async () => {
    const to = conversations.value.find(c => c.key === chosen.value);
    await request(`/messenger/conversations/${chosen.value}/messages`, 'POST', { body: [title.value, text.value].filter(Boolean).join('\n\n') });
    forget();
    notice.value = t('c_personal.phn_share_sent', { name: to?.title || '' });
    sentHref.value = to?.href || '';
});
</script>

<template>
    <SettingsShell :title="t('c_personal.phn_share_title')">
        <template #intro>{{ t('c_personal.phn_share_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">
            {{ notice }}
            <a v-if="noteHref" :href="noteHref">{{ t('c_personal.phn_share_open_notes') }}</a>
            <a v-if="sentHref" :href="sentHref">{{ t('c_personal.phn_share_open_chat') }}</a>
        </p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="phn-share-what">
            <h2 id="phn-share-what">{{ t('c_personal.phn_share_what') }}</h2>
            <Field :label="t('c_personal.phn_share_field_title')">
                <template #control="{ id }"><input :id="id" class="field-input" v-model="title" type="text" maxlength="200" autocomplete="off" @input="remember"></template>
            </Field>
            <Field :label="t('c_personal.phn_share_field_text')">
                <template #control="{ id }"><textarea :id="id" class="field-input" v-model="text" rows="6" maxlength="8000" required @input="remember" /></template>
            </Field>
        </section>

        <section class="app-setting-card" aria-labelledby="phn-share-note">
            <h2 id="phn-share-note">{{ t('c_personal.phn_share_note_title') }}</h2>
            <p>{{ t('c_personal.phn_share_note_body') }}</p>
            <div class="cluster"><Btn variant="primary" :disabled="busy || !text.trim()" @click="saveNote">{{ t('c_personal.phn_share_note_button') }}</Btn></div>
        </section>

        <section class="app-setting-card" aria-labelledby="phn-share-message">
            <h2 id="phn-share-message">{{ t('c_personal.phn_share_message_title') }}</h2>
            <p>{{ t('c_personal.phn_share_message_body') }}</p>
            <div v-if="conversations === null" class="cluster"><Btn variant="secondary" :disabled="busy || !text.trim()" @click="loadConversations">{{ t('c_personal.phn_share_message_pick') }}</Btn></div>
            <p v-else-if="!conversations.length" class="muted">{{ t('c_personal.phn_share_message_none') }} <a href="/civic/rooms">{{ t('c_personal.phn_share_message_rooms') }}</a></p>
            <form v-else @submit.prevent="send">
                <Field :label="t('c_personal.phn_share_message_to')">
                    <template #control="{ id }"><select :id="id" class="select" v-model="chosen" required>
                            <option v-for="c in conversations" :key="c.key" :value="c.key">{{ c.title }}</option>
                        </select></template>
                </Field>
                <div class="cluster"><Btn type="submit" variant="primary" :disabled="busy || !text.trim() || !chosen">{{ t('c_personal.phn_share_message_send') }}</Btn></div>
            </form>
        </section>
    </SettingsShell>
</template>
