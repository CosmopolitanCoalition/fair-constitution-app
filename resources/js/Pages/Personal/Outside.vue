<script setup>
/**
 * People outside the mesh. A person's email and telephone threads with people who have no node.
 * A reply is held first. It is sent only when the person presses Send. The lower half sets up the
 * channels: the mail account that is already connected, and a telephone service named by a stored
 * credential. A credential is chosen by its name. Its secret is never on this page.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({ threads: Array, channels: Array, credentials: Array, accounts: Array, choices: Object });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const state = ref({ threads: props.threads || [], channels: props.channels || [], credentials: props.credentials || [], accounts: props.accounts || [] });
const open = ref(null); // { thread, messages }
const busy = ref(false), error = ref(''), notice = ref('');
const reply = ref('');
const mail = ref({ account: '' });
const blankPhone = () => ({ id: null, label: '', secret_id: '', signing_secret_id: '', config: { ...(props.choices?.defaults || {}) } });
const phone = ref(blankPhone());
const more = ref(false);

async function call(path, method, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/outside${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        if (j.threads) state.value.threads = j.threads;
        if (j.channels) state.value.channels = j.channels;
        if (j.credentials) state.value.credentials = j.credentials;
        if (j.accounts) state.value.accounts = j.accounts;
        if (j.messages) open.value = { thread: j.thread, messages: j.messages };
        if (done) notice.value = done;
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}
const show = th => call(`/threads/${th.id}`, 'GET');
const hold = () => call(`/threads/${open.value.thread.id}/reply`, 'POST', { body: reply.value }, t('c_personal.olc_held')).then(j => { if (j) reply.value = ''; });
const send = m => call(`/messages/${m.id}/send`, 'POST', null, t('c_personal.olc_sent_note'));
const discard = m => call(`/messages/${m.id}/discard`, 'POST', null, t('c_personal.olc_discarded'));
const ring = () => call(`/threads/${open.value.thread.id}/call`, 'POST', null).then(j => { if (j) notice.value = t('c_personal.olc_call_needs'); });
const addMail = () => call('/channels', 'POST', { kind: 'email', account: mail.value.account }, t('c_personal.olc_channel_saved'));
const savePhone = () => call('/channels', 'POST', { kind: 'telephone', ...phone.value, signing_secret_id: phone.value.signing_secret_id || null }, t('c_personal.olc_channel_saved')).then(j => { if (j) phone.value = blankPhone(); });
const editPhone = c => { phone.value = { id: c.id, label: c.label, secret_id: c.secret_id || '', signing_secret_id: c.signing_secret_id || '', config: { ...c.settings } }; };
const remove = c => call(`/channels/${c.id}`, 'DELETE', null, t('c_personal.olc_channel_removed'));
const when = iso => { const d = new Date(iso); return iso && !Number.isNaN(d.getTime()) ? localeFmt.dateTime(d) : ''; };
const who = th => th.name || th.address;
const hasKind = kind => state.value.channels.some(c => c.kind === kind && c.enabled);
const openIsPhone = computed(() => open.value?.thread?.kind === 'telephone');
</script>

<template>
    <SettingsShell current="outside" :title="t('c_personal.olc_title')">
        <template #intro>{{ t('c_personal.olc_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="olc-threads">
            <h3 id="olc-threads">{{ t('c_personal.olc_threads') }}</h3>
            <p v-if="!state.threads.length" class="muted">{{ t('c_personal.olc_none') }}</p>
            <ul class="settings-list">
                <li v-for="th in state.threads" :key="th.id" class="cluster" style="justify-content: space-between">
                    <span>
                        <button type="button" class="btn btn--secondary" :disabled="busy" :aria-current="open?.thread?.id === th.id ? 'true' : undefined" @click="show(th)">{{ who(th) }}</button>
                        <span class="settings-pill">{{ t(`c_personal.olc_kind_${th.kind}`) }}</span>
                        <span v-if="th.contact_id" class="muted"> · {{ t('c_personal.olc_in_contacts') }}</span>
                        <span v-if="th.unread" class="settings-pill">{{ t('c_personal.olc_unread', { n: th.unread }) }}</span>
                        <span v-if="th.waiting" class="settings-pill">{{ t('c_personal.olc_waiting', { n: th.waiting }) }}</span>
                    </span>
                    <span class="muted">{{ th.last_preview }} <span v-if="th.last_at">· {{ when(th.last_at) }}</span></span>
                </li>
            </ul>
        </section>

        <section v-if="open" class="app-setting-card" aria-labelledby="olc-open">
            <h3 id="olc-open">{{ who(open.thread) }} <span class="muted">{{ open.thread.address }}</span></h3>
            <p v-if="open.thread.contact_id"><a href="/workspace/contacts">{{ t('c_personal.olc_open_contact') }}</a></p>
            <p v-else class="muted">{{ t('c_personal.olc_no_contact') }}</p>
            <ul class="settings-list">
                <li v-for="m in open.messages" :key="m.id" :class="m.direction === 'out' ? 'olc-out' : ''">
                    <span class="muted">{{ m.direction === 'out' ? t('c_personal.olc_you') : who(open.thread) }} · {{ when(m.created_at) }}</span>
                    <template v-if="m.kind === 'call'">
                        <p>{{ t('c_personal.olc_call_needs') }}</p>
                    </template>
                    <template v-else>
                        <p v-if="m.subject"><strong>{{ m.subject }}</strong></p>
                        <p class="olc-body">{{ m.body }}</p>
                        <p v-if="m.direction === 'out'" class="cluster">
                            <span class="settings-pill">{{ t(`c_personal.olc_status_${m.status}`) }}</span>
                            <span v-if="m.error" class="muted">{{ m.error }}</span>
                            <template v-if="m.status === 'pending' || m.status === 'failed'">
                                <button type="button" class="btn btn--primary" :disabled="busy" @click="send(m)">{{ m.status === 'failed' ? t('c_personal.olc_send_again') : t('c_personal.olc_send') }}</button>
                                <button type="button" class="btn btn--ghost" :disabled="busy" @click="discard(m)">{{ t('c_personal.olc_discard') }}</button>
                            </template>
                        </p>
                    </template>
                </li>
            </ul>
            <form @submit.prevent="hold">
                <label>{{ t('c_personal.olc_reply') }} <textarea v-model="reply" required maxlength="5000" rows="3"></textarea></label>
                <p class="muted">{{ t('c_personal.olc_reply_note') }}</p>
                <div class="cluster">
                    <button class="btn btn--primary" :disabled="busy || !hasKind(open.thread.kind)">{{ t('c_personal.olc_hold') }}</button>
                    <button v-if="openIsPhone" type="button" class="btn btn--secondary" :disabled="busy" @click="ring">{{ t('c_personal.olc_call') }}</button>
                </div>
                <p v-if="!hasKind(open.thread.kind)" class="muted">{{ t('c_personal.olc_need_channel') }}</p>
            </form>
        </section>

        <section class="app-setting-card" aria-labelledby="olc-channels">
            <h3 id="olc-channels">{{ t('c_personal.olc_channels') }}</h3>
            <p class="muted">{{ t('c_personal.olc_channels_note') }}</p>
            <ul class="settings-list">
                <li v-for="c in state.channels" :key="c.id">
                    <div class="cluster" style="justify-content: space-between">
                        <span><strong>{{ c.label }}</strong> <span class="settings-pill">{{ t(`c_personal.olc_kind_${c.kind}`) }}</span> <span class="muted">{{ t(`c_personal.olc_state_${c.state}`) }}</span></span>
                        <span class="cluster">
                            <button v-if="c.kind === 'telephone'" type="button" class="btn btn--secondary" :disabled="busy" @click="editPhone(c)">{{ t('c_personal.olc_change') }}</button>
                            <button type="button" class="btn btn--ghost" :disabled="busy" @click="remove(c)">{{ t('c_personal.olc_remove') }}</button>
                        </span>
                    </div>
                    <p v-if="c.credential" class="muted">{{ t('c_personal.olc_uses_credential', { name: c.credential }) }}</p>
                    <label v-if="c.hook_url">{{ t('c_personal.olc_hook') }} <input type="text" readonly :value="c.hook_url" @focus="$event.target.select()"></label>
                    <p v-if="c.hook_url" class="muted">{{ t('c_personal.olc_hook_note') }}</p>
                </li>
            </ul>

            <form @submit.prevent="addMail">
                <h4>{{ t('c_personal.olc_add_mail') }}</h4>
                <p v-if="!state.accounts.length" class="muted">{{ t('c_personal.olc_no_account') }} <a href="/connections/services">{{ t('c_personal.svc_goto') }}</a></p>
                <template v-else>
                    <p class="muted">{{ t('c_personal.olc_mail_note') }}</p>
                    <label>{{ t('c_personal.olc_account') }}
                        <select v-model="mail.account" required><option value="" disabled>{{ t('c_personal.olc_choose') }}</option><option v-for="a in state.accounts" :key="a" :value="a">{{ a }}</option></select>
                    </label>
                    <button class="btn btn--primary" :disabled="busy">{{ t('c_personal.olc_add') }}</button>
                </template>
            </form>

            <form @submit.prevent="savePhone">
                <h4>{{ phone.id ? t('c_personal.olc_change_phone') : t('c_personal.olc_add_phone') }}</h4>
                <p class="muted">{{ t('c_personal.olc_phone_note') }} <a href="/connections">{{ t('c_personal.olc_goto_credentials') }}</a></p>
                <label>{{ t('c_personal.olc_f_provider') }} <input v-model="phone.config.provider" type="text" maxlength="60" autocomplete="off"></label>
                <label>{{ t('c_personal.olc_f_send_url') }} <input v-model="phone.config.send_url" type="url" required maxlength="300" autocomplete="off"></label>
                <label>{{ t('c_personal.olc_f_from') }} <input v-model="phone.config.from_number" type="tel" required maxlength="20" placeholder="+15555550100" autocomplete="off"></label>
                <label>{{ t('c_personal.olc_f_credential') }}
                    <select v-model="phone.secret_id" required><option value="" disabled>{{ t('c_personal.olc_choose') }}</option><option v-for="c in state.credentials" :key="c.id" :value="c.id">{{ c.name }} · {{ c.owner }}</option></select>
                </label>
                <label>{{ t('c_personal.olc_f_auth') }}
                    <select v-model="phone.config.auth"><option v-for="a in choices?.auth || []" :key="a" :value="a">{{ t(`c_personal.olc_auth_${a}`) }}</option></select>
                </label>
                <label v-if="phone.config.auth === 'basic'">{{ t('c_personal.olc_f_auth_user') }} <input v-model="phone.config.auth_user" type="text" maxlength="120" autocomplete="off"></label>
                <label v-if="phone.config.auth === 'header'">{{ t('c_personal.olc_f_auth_header') }} <input v-model="phone.config.auth_header" type="text" maxlength="60" autocomplete="off"></label>
                <label>{{ t('c_personal.olc_f_scheme') }}
                    <select v-model="phone.config.sig_scheme"><option v-for="s in choices?.schemes || []" :key="s" :value="s">{{ t(`c_personal.olc_scheme_${s}`) }}</option></select>
                </label>
                <label>{{ t('c_personal.olc_f_sig_header') }} <input v-model="phone.config.sig_header" type="text" maxlength="60" autocomplete="off"></label>
                <p><button type="button" class="btn btn--ghost" :aria-expanded="more" @click="more = !more">{{ t('c_personal.olc_more') }}</button></p>
                <template v-if="more">
                    <p class="muted">{{ t('c_personal.olc_more_note') }}</p>
                    <label>{{ t('c_personal.olc_f_label') }} <input v-model="phone.label" type="text" maxlength="80" autocomplete="off"></label>
                    <label>{{ t('c_personal.olc_f_signing') }}
                        <select v-model="phone.signing_secret_id"><option value="">{{ t('c_personal.olc_same_credential') }}</option><option v-for="c in state.credentials" :key="c.id" :value="c.id">{{ c.name }} · {{ c.owner }}</option></select>
                    </label>
                    <label>{{ t('c_personal.olc_f_sig_prefix') }} <input v-model="phone.config.sig_prefix" type="text" maxlength="20" autocomplete="off"></label>
                    <label>{{ t('c_personal.olc_f_format') }}
                        <select v-model="phone.config.format"><option v-for="f in choices?.formats || []" :key="f" :value="f">{{ t(`c_personal.olc_format_${f}`) }}</option></select>
                    </label>
                    <label>{{ t('c_personal.olc_f_to_field') }} <input v-model="phone.config.to_field" type="text" maxlength="60" autocomplete="off"></label>
                    <label>{{ t('c_personal.olc_f_from_field') }} <input v-model="phone.config.from_field" type="text" maxlength="60" autocomplete="off"></label>
                    <label>{{ t('c_personal.olc_f_text_field') }} <input v-model="phone.config.text_field" type="text" maxlength="60" autocomplete="off"></label>
                    <label>{{ t('c_personal.olc_f_in_from') }} <input v-model="phone.config.in_from" type="text" maxlength="60" autocomplete="off"></label>
                    <label>{{ t('c_personal.olc_f_in_text') }} <input v-model="phone.config.in_text" type="text" maxlength="60" autocomplete="off"></label>
                    <label>{{ t('c_personal.olc_f_in_id') }} <input v-model="phone.config.in_id" type="text" maxlength="60" autocomplete="off"></label>
                    <label>{{ t('c_personal.olc_f_in_name') }} <input v-model="phone.config.in_name" type="text" maxlength="60" autocomplete="off"></label>
                </template>
                <div class="cluster">
                    <button class="btn btn--primary" :disabled="busy">{{ phone.id ? t('c_personal.olc_save') : t('c_personal.olc_add') }}</button>
                    <button v-if="phone.id" type="button" class="btn btn--ghost" @click="phone = blankPhone()">{{ t('c_personal.olc_cancel') }}</button>
                </div>
            </form>
        </section>
    </SettingsShell>
</template>

<style scoped>
.olc-out { text-align: end; }
.olc-body { white-space: pre-wrap; overflow-wrap: anywhere; }
</style>
