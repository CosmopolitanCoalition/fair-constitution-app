<script setup>
/**
 * People outside the mesh. A person's email and telephone threads with people who have no node.
 * A reply is held first. It is sent only when the person presses Send. The lower half sets up the
 * channels: the mail account that is already connected, and a telephone service named by a stored
 * credential. A credential is chosen by its name. Its secret is never on this page.
 *
 * Lane R1 (redesign): the threads and the open thread side by side on a wide screen, one column
 * on a phone; every state in a chip with an icon and a word.
 */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { useAccountNames } from '@/composables/useAccountNames.js';
import PhoneNumbers from '@/Components/Outside/PhoneNumbers.vue';

const props = defineProps({ threads: Array, channels: Array, credentials: Array, accounts: Array, senders: Array, choices: Object, phone: Object });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const { accountName } = useAccountNames();
const state = ref({ threads: props.threads || [], channels: props.channels || [], credentials: props.credentials || [], accounts: props.accounts || [], senders: props.senders || [] });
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
        if (j.senders) state.value.senders = j.senders;
        if (j.messages) open.value = { thread: j.thread, messages: j.messages };
        if (done) notice.value = done;
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}
const show = th => call(`/threads/${th.id}`, 'GET');
const hold = () => call(`/threads/${open.value.thread.id}/reply`, 'POST', { body: reply.value }, t('c_personal.olc_held')).then(j => { if (j) reply.value = ''; });
// W-0547: begins a conversation with someone new. The first message is held, as a reply is.
const blankNew = () => ({ kind: hasMail() || !hasKind('telephone') ? 'email' : 'telephone', address: '', body: '', from: state.value.senders[0]?.account || '' });
const hasMail = () => state.value.senders.length > 0;
const hasKind = kind => state.value.channels.some(c => c.kind === kind && c.enabled);
const fresh = ref(blankNew());
const begin = () => call('/threads', 'POST', { ...fresh.value, from: fresh.value.kind === 'email' ? fresh.value.from || null : null }, t('c_personal.olc_held')).then(j => { if (j) fresh.value = blankNew(); });
const send = m => call(`/messages/${m.id}/send`, 'POST', null, t('c_personal.olc_sent_note'));
const discard = m => call(`/messages/${m.id}/discard`, 'POST', null, t('c_personal.olc_discarded'));
// Lane twilio-calls: a Twilio number places the call. The notice follows the state the server gave.
const ring = () => call(`/threads/${open.value.thread.id}/call`, 'POST', null).then(j => { if (j) notice.value = callText({ kind: 'call', direction: 'out', status: j.call }); });
const callText = m => {
    const known = ['calling', 'needs_device', 'needs_service', 'failed', 'completed', 'busy', 'no_answer', 'canceled', 'ringing', 'answered', 'missed', 'recording', 'voicemail'];
    if (m.status === 'needs_service') return t('c_personal.olc_call_needs');
    return known.includes(m.status) ? t(`c_personal.twl_call_${m.status}`) : t('c_personal.twl_call_other');
};
const senderName = account => state.value.senders.find(s => s.account === account)?.address || accountName(account);
const isTwilio = c => c.adapter === 'twilio';
// A Twilio number changed: the channel list above is read again.
const reload = () => call('/list', 'GET', null);
// A link from the one list of conversations names the thread to open.
onMounted(() => {
    const id = new URLSearchParams(window.location.search).get('open');
    const th = id && state.value.threads.find(x => x.id === id);
    if (th) show(th);
});
const addMail = () => call('/channels', 'POST', { kind: 'email', account: mail.value.account }, t('c_personal.olc_channel_saved'));
const savePhone = () => call('/channels', 'POST', { kind: 'telephone', ...phone.value, signing_secret_id: phone.value.signing_secret_id || null }, t('c_personal.olc_channel_saved')).then(j => { if (j) phone.value = blankPhone(); });
const editPhone = c => {
    phone.value = { id: c.id, label: c.label, secret_id: c.secret_id || '', signing_secret_id: c.signing_secret_id || '', config: { ...c.settings } };
    document.getElementById('olc-phone')?.scrollIntoView?.({ block: 'start' });
};
const remove = c => call(`/channels/${c.id}`, 'DELETE', null, t('c_personal.olc_channel_removed'));
const when = iso => { const d = new Date(iso); return iso && !Number.isNaN(d.getTime()) ? localeFmt.dateTime(d) : ''; };
const who = th => th.name || th.address;
const openIsPhone = computed(() => open.value?.thread?.kind === 'telephone');
const kindIcon = kind => (kind === 'telephone' ? 'phone' : 'mail');
// The look of a message state: a chip class and an icon. The word comes from the catalogue.
const STATUS_LOOK = {
    pending: ['warn', 'clock'], failed: ['warn', 'alert-triangle'], needs_service: ['warn', 'alert-triangle'],
    sent: ['ok', 'check'], approved: ['info', 'check'], rejected: ['muted', 'x'], received: ['muted', 'mail'],
};
const statusChip = s => `frame-chip--${(STATUS_LOOK[s] || ['muted'])[0]}`;
const statusIcon = s => (STATUS_LOOK[s] || ['muted', 'info'])[1];
const channelReady = c => c.state === 'ready';
</script>

<template>
    <MePage page="outside" :title="t('c_personal.olc_title')">
        <template #intro>{{ t('c_personal.olc_intro') }}</template>
        <template #actions>
            <a href="#olc-channels" class="btn btn--ghost btn--sm"><Icon name="gear" size="sm" />{{ t('c_personal.olc_channels') }}</a>
        </template>

        <p v-if="notice" role="status" class="frame-chip frame-chip--ok olc-note"><Icon name="check" size="sm" />{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>

        <div class="olc-layout" :class="{ 'olc-layout--open': open }">
            <section class="frame-card" aria-labelledby="olc-threads">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="message-square" size="sm" /></span><h2 id="olc-threads">{{ t('c_personal.olc_threads') }}</h2></div>
                <EmptyState v-if="!state.threads.length" icon="message-square" :title="t('c_me_posts.olc_none_t')" :body="t('c_personal.olc_none')">
                    <a href="#olc-channels" class="btn btn--ghost btn--sm">{{ t('c_personal.olc_channels') }}</a>
                </EmptyState>
                <ul v-else class="frame-list">
                    <li v-for="th in state.threads" :key="th.id" class="frame-row olc-row">
                        <Btn variant="row" class="olc-open" :disabled="busy" :aria-current="open?.thread?.id === th.id ? 'true' : undefined" @click="show(th)">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ who(th) }}</span>
                                <span v-if="th.last_preview || th.last_at" class="frame-row-s">{{ th.last_preview }}<template v-if="th.last_preview && th.last_at"> · </template>{{ th.last_at ? when(th.last_at) : '' }}</span>
                            </span>
                        </Btn>
                        <span class="frame-row-end">
                            <span class="frame-chip frame-chip--muted"><Icon :name="kindIcon(th.kind)" size="sm" />{{ t(`c_personal.olc_kind_${th.kind}`) }}</span>
                            <span v-if="th.contact_id" class="frame-chip frame-chip--muted"><Icon name="user" size="sm" />{{ t('c_personal.olc_in_contacts') }}</span>
                            <span v-if="th.unread" class="frame-chip frame-chip--info"><Icon name="bell" size="sm" />{{ t('c_personal.olc_unread', { n: th.unread }) }}</span>
                            <span v-if="th.waiting" class="frame-chip frame-chip--warn"><Icon name="clock" size="sm" />{{ t('c_personal.olc_waiting', { n: th.waiting }) }}</span>
                        </span>
                    </li>
                </ul>
            </section>

            <section v-if="open" class="frame-card" aria-labelledby="olc-open" aria-live="polite">
                <div class="frame-card-head">
                    <span class="frame-mk sp-me" aria-hidden="true"><Icon :name="kindIcon(open.thread.kind)" size="sm" /></span>
                    <h2 id="olc-open">{{ who(open.thread) }}</h2>
                </div>
                <p class="muted">{{ open.thread.address }}
                    <template v-if="open.thread.contact_id"> · <a href="/workspace/contacts">{{ t('c_personal.olc_open_contact') }}</a></template>
                    <template v-else> · {{ t('c_personal.olc_no_contact') }}</template>
                </p>
                <ul class="frame-list">
                    <li v-for="m in open.messages" :key="m.id" class="frame-row olc-msg" :class="{ 'olc-msg--out': m.direction === 'out' }">
                        <span class="frame-row-main">
                            <span class="frame-row-s">{{ m.direction === 'out' ? t('c_personal.olc_you') : who(open.thread) }} · {{ when(m.created_at) }}</span>
                            <template v-if="m.kind === 'call'">
                                <span>{{ callText(m) }}</span>
                                <audio v-if="m.status === 'voicemail'" controls preload="none" :src="`/outside/phone/voicemail/${m.id}`" :aria-label="t('c_personal.twl_voicemail_play')"></audio>
                            </template>
                            <template v-else>
                                <span v-if="m.subject" class="frame-row-t">{{ m.subject }}</span>
                                <span class="me-prose">{{ m.body }}</span>
                                <span v-if="m.error" class="frame-row-s">{{ m.error }}</span>
                            </template>
                        </span>
                        <span v-if="m.kind !== 'call' && m.direction === 'out'" class="frame-row-end">
                            <span class="frame-chip" :class="statusChip(m.status)"><Icon :name="statusIcon(m.status)" size="sm" />{{ t(`c_personal.olc_status_${m.status}`) }}</span>
                            <template v-if="m.status === 'pending' || m.status === 'failed'">
                                <Btn variant="primary" size="sm" :disabled="busy" @click="send(m)">{{ m.status === 'failed' ? t('c_personal.olc_send_again') : t('c_personal.olc_send') }}</Btn>
                                <Btn variant="ghost" size="sm" :disabled="busy" @click="discard(m)">{{ t('c_personal.olc_discard') }}</Btn>
                            </template>
                        </span>
                    </li>
                </ul>
                <form class="me-form olc-reply" @submit.prevent="hold">
                    <Field :label="t('c_personal.olc_reply')" :hint="t('c_personal.olc_reply_note')">
                        <template #control="{ id, describedBy }"><textarea :id="id" class="field-input" v-model="reply" required maxlength="5000" rows="3" :aria-describedby="describedBy"></textarea></template>
                    </Field>
                    <p v-if="!hasKind(open.thread.kind)" class="muted">{{ t('c_personal.olc_need_channel') }} <a href="#olc-channels">{{ t('c_personal.olc_channels') }}</a></p>
                    <div class="frame-card-foot">
                        <Btn type="submit" variant="primary" :disabled="busy || !hasKind(open.thread.kind)">{{ t('c_personal.olc_hold') }}</Btn>
                        <Btn v-if="openIsPhone" variant="secondary" :disabled="busy" @click="ring"><Icon name="phone" size="sm" />{{ t('c_personal.olc_call') }}</Btn>
                    </div>
                </form>
            </section>
        </div>

        <section v-if="hasMail() || hasKind('email') || hasKind('telephone')" class="frame-card" aria-labelledby="olc-new">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="olc-new">{{ t('c_personal.olc_new') }}</h2></div>
            <form class="me-form" @submit.prevent="begin">
                <Field :label="t('c_personal.olc_new_kind')">
                    <template #control="{ id }"><select :id="id" v-model="fresh.kind" class="select"><option value="email">{{ t('c_personal.olc_kind_email') }}</option><option value="telephone">{{ t('c_personal.olc_kind_telephone') }}</option></select></template>
                </Field>
                <Field v-if="fresh.kind === 'email' && state.senders.length" :label="t('c_personal.mbx_from')">
                    <template #control="{ id }"><select :id="id" v-model="fresh.from" class="select"><option v-for="s in state.senders" :key="s.account" :value="s.account">{{ s.address }}</option></select></template>
                </Field>
                <p v-else-if="fresh.kind === 'email'" class="muted">{{ t('c_personal.olc_no_sender') }} <a href="/workspace/inbox#mbx-h">{{ t('c_personal.mbx_add') }}</a></p>
                <Field :label="t('c_personal.olc_new_address')">
                    <template #control="{ id }"><input :id="id" v-model="fresh.address" class="field-input" :type="fresh.kind === 'telephone' ? 'tel' : 'email'" required maxlength="255" autocomplete="off" :placeholder="fresh.kind === 'telephone' ? '+15555550100' : 'name@example.org'"></template>
                </Field>
                <Field :label="t('c_personal.olc_new_body')" :hint="t('c_personal.olc_new_note')">
                    <template #control="{ id, describedBy }"><textarea :id="id" v-model="fresh.body" class="field-input" required maxlength="5000" rows="3" :aria-describedby="describedBy"></textarea></template>
                </Field>
                <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.olc_new_hold') }}</Btn></div>
            </form>
        </section>

        <section class="frame-card" aria-labelledby="olc-channels">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="gear" size="sm" /></span><h2 id="olc-channels">{{ t('c_personal.olc_channels') }}</h2></div>
            <p class="muted">{{ t('c_personal.olc_channels_note') }}</p>
            <EmptyState v-if="!state.channels.length" icon="mail" :title="t('c_me_posts.olc_channels_none_t')" :body="t('c_me_posts.olc_channels_none_b')" />
            <ul v-else class="frame-list">
                <li v-for="c in state.channels" :key="c.id" class="frame-row olc-chan">
                    <div class="frame-row-main">
                        <span class="frame-row-t">{{ c.label }}</span>
                        <span v-if="c.credential" class="frame-row-s">{{ t('c_personal.olc_uses_credential', { name: c.credential }) }}</span>
                        <span v-if="c.kind === 'email' && !c.sends" class="frame-row-s">{{ t('c_personal.olc_reads_only') }} <a href="/workspace/inbox#mbx-h">{{ t('c_personal.mbx_add') }}</a></span>
                        <span v-else-if="c.kind === 'email' && c.sends_from !== c.account" class="frame-row-s">{{ t('c_personal.olc_replies_from', { account: senderName(c.sends_from) }) }}</span>
                        <Field v-if="c.hook_url" :label="t('c_personal.olc_hook')" :hint="t('c_personal.olc_hook_note')">
                            <template #control="{ id, describedBy }"><input :id="id" class="field-input" type="text" readonly :value="c.hook_url" :aria-describedby="describedBy" @focus="$event.target.select()"></template>
                        </Field>
                    </div>
                    <span class="frame-row-end">
                        <span class="frame-chip frame-chip--muted"><Icon :name="kindIcon(c.kind)" size="sm" />{{ t(`c_personal.olc_kind_${c.kind}`) }}</span>
                        <span class="frame-chip" :class="channelReady(c) ? 'frame-chip--ok' : 'frame-chip--warn'"><Icon :name="channelReady(c) ? 'check' : 'alert-triangle'" size="sm" />{{ t(`c_personal.olc_state_${c.state}`) }}</span>
                        <a v-if="isTwilio(c)" class="btn btn--secondary btn--sm" href="#twl-title">{{ t('c_personal.olc_change') }}</a>
                        <Btn v-else-if="c.kind === 'telephone'" variant="secondary" size="sm" :disabled="busy" @click="editPhone(c)">{{ t('c_personal.olc_change') }}</Btn>
                        <Btn variant="ghost" size="sm" :disabled="busy" @click="remove(c)">{{ t('c_personal.olc_remove') }}</Btn>
                    </span>
                </li>
            </ul>
        </section>

        <div class="frame-grid">
            <section class="frame-card" aria-labelledby="olc-mail">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="mail" size="sm" /></span><h2 id="olc-mail">{{ t('c_personal.olc_add_mail') }}</h2></div>
                <EmptyState v-if="!state.accounts.length" icon="mail" :title="t('c_personal.olc_no_account')" :body="t('c_me_posts.olc_no_account_b')">
                    <a href="/connections/services" class="btn btn--ghost btn--sm">{{ t('c_personal.svc_goto') }}</a>
                </EmptyState>
                <form v-else class="me-form" @submit.prevent="addMail">
                    <p class="muted">{{ t('c_personal.olc_mail_note') }}</p>
                    <Field :label="t('c_personal.olc_account')">
                        <template #control="{ id }"><select :id="id" class="select" v-model="mail.account" required><option value="" disabled>{{ t('c_personal.olc_choose') }}</option><option v-for="a in state.accounts" :key="a" :value="a">{{ accountName(a) }}</option></select></template>
                    </Field>
                    <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.olc_add') }}</Btn></div>
                </form>
            </section>

            <!-- Lane twilio-calls (W-0622): Twilio numbers, call rules, recent calls and voicemail. -->
            <section class="frame-card" aria-labelledby="twl-title">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="phone" size="sm" /></span><h2 id="twl-title">{{ t('c_personal.twl_title') }}</h2></div>
                <PhoneNumbers :phone="props.phone || {}" @changed="reload" />
            </section>
        </div>

        <section id="olc-phone" class="frame-card" aria-labelledby="olc-phone-h">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="phone" size="sm" /></span><h2 id="olc-phone-h">{{ phone.id ? t('c_personal.olc_change_phone') : t('c_personal.olc_add_phone') }}</h2></div>
            <p class="muted">{{ t('c_personal.olc_phone_note') }} <a href="/connections">{{ t('c_personal.olc_goto_credentials') }}</a></p>
            <p class="muted">{{ t('c_personal.twl_use_twilio') }} <a href="#twl-title">{{ t('c_personal.twl_title') }}</a></p>
            <form class="me-form" @submit.prevent="savePhone">
                <Field :label="t('c_personal.olc_f_provider')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="phone.config.provider" type="text" maxlength="60" autocomplete="off"></template>
                </Field>
                <Field :label="t('c_personal.olc_f_send_url')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="phone.config.send_url" type="url" required maxlength="300" autocomplete="off"></template>
                </Field>
                <div class="me-form-pair">
                    <Field :label="t('c_personal.olc_f_from')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="phone.config.from_number" type="tel" required maxlength="20" placeholder="+15555550100" autocomplete="off"></template>
                    </Field>
                    <Field :label="t('c_personal.olc_f_credential')">
                        <template #control="{ id }"><select :id="id" class="select" v-model="phone.secret_id" required><option value="" disabled>{{ t('c_personal.olc_choose') }}</option><option v-for="c in state.credentials" :key="c.id" :value="c.id">{{ c.name }} · {{ c.owner }}</option></select></template>
                    </Field>
                </div>
                <div class="me-form-pair">
                    <Field :label="t('c_personal.olc_f_auth')">
                        <template #control="{ id }"><select :id="id" class="select" v-model="phone.config.auth"><option v-for="a in choices?.auth || []" :key="a" :value="a">{{ t(`c_personal.olc_auth_${a}`) }}</option></select></template>
                    </Field>
                    <Field v-if="phone.config.auth === 'basic'" :label="t('c_personal.olc_f_auth_user')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="phone.config.auth_user" type="text" maxlength="120" autocomplete="off"></template>
                    </Field>
                    <Field v-if="phone.config.auth === 'header'" :label="t('c_personal.olc_f_auth_header')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="phone.config.auth_header" type="text" maxlength="60" autocomplete="off"></template>
                    </Field>
                </div>
                <div class="me-form-pair">
                    <Field :label="t('c_personal.olc_f_scheme')">
                        <template #control="{ id }"><select :id="id" class="select" v-model="phone.config.sig_scheme"><option v-for="s in choices?.schemes || []" :key="s" :value="s">{{ t(`c_personal.olc_scheme_${s}`) }}</option></select></template>
                    </Field>
                    <Field :label="t('c_personal.olc_f_sig_header')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="phone.config.sig_header" type="text" maxlength="60" autocomplete="off"></template>
                    </Field>
                </div>
                <div><Btn variant="ghost" :aria-expanded="more" @click="more = !more"><Icon :name="more ? 'chevron-down' : 'chevron-right'" size="sm" />{{ t('c_personal.olc_more') }}</Btn></div>
                <template v-if="more">
                    <p class="muted">{{ t('c_personal.olc_more_note') }}</p>
                    <!-- Lane F29-W3: eleven fields in three named parts, so a phone and a TV show one short part at a time. -->
                    <fieldset class="me-fieldset">
                    <legend>{{ t('c_me.olc_set_signing') }}</legend>
                    <Field :label="t('c_personal.olc_f_label')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="phone.label" type="text" maxlength="80" autocomplete="off"></template>
                    </Field>
                    <Field :label="t('c_personal.olc_f_signing')">
                        <template #control="{ id }"><select :id="id" class="select" v-model="phone.signing_secret_id"><option value="">{{ t('c_personal.olc_same_credential') }}</option><option v-for="c in state.credentials" :key="c.id" :value="c.id">{{ c.name }} · {{ c.owner }}</option></select></template>
                    </Field>
                    <div class="me-form-pair">
                        <Field :label="t('c_personal.olc_f_sig_prefix')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="phone.config.sig_prefix" type="text" maxlength="20" autocomplete="off"></template>
                        </Field>
                        <Field :label="t('c_personal.olc_f_format')">
                            <template #control="{ id }"><select :id="id" class="select" v-model="phone.config.format"><option v-for="f in choices?.formats || []" :key="f" :value="f">{{ t(`c_personal.olc_format_${f}`) }}</option></select></template>
                        </Field>
                    </div>
                    </fieldset>
                    <fieldset class="me-fieldset">
                    <legend>{{ t('c_me.olc_set_send') }}</legend>
                    <div class="me-form-pair">
                        <Field :label="t('c_personal.olc_f_to_field')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="phone.config.to_field" type="text" maxlength="60" autocomplete="off"></template>
                        </Field>
                        <Field :label="t('c_personal.olc_f_from_field')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="phone.config.from_field" type="text" maxlength="60" autocomplete="off"></template>
                        </Field>
                        <Field :label="t('c_personal.olc_f_text_field')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="phone.config.text_field" type="text" maxlength="60" autocomplete="off"></template>
                        </Field>
                    </div>
                    </fieldset>
                    <fieldset class="me-fieldset">
                    <legend>{{ t('c_me.olc_set_receive') }}</legend>
                    <div class="me-form-pair">
                        <Field :label="t('c_personal.olc_f_in_from')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="phone.config.in_from" type="text" maxlength="60" autocomplete="off"></template>
                        </Field>
                        <Field :label="t('c_personal.olc_f_in_text')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="phone.config.in_text" type="text" maxlength="60" autocomplete="off"></template>
                        </Field>
                        <Field :label="t('c_personal.olc_f_in_id')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="phone.config.in_id" type="text" maxlength="60" autocomplete="off"></template>
                        </Field>
                        <Field :label="t('c_personal.olc_f_in_name')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="phone.config.in_name" type="text" maxlength="60" autocomplete="off"></template>
                        </Field>
                    </div>
                    </fieldset>
                </template>
                <div class="frame-card-foot">
                    <Btn type="submit" variant="primary" :disabled="busy">{{ phone.id ? t('c_personal.olc_save') : t('c_personal.olc_add') }}</Btn>
                    <Btn v-if="phone.id" variant="ghost" @click="phone = blankPhone()">{{ t('c_personal.olc_cancel') }}</Btn>
                </div>
            </form>
        </section>
    </MePage>
</template>

<style scoped>
:deep(.muted) { color: var(--gov-fg-muted); }
.olc-note { justify-self: start; }
.olc-layout { display: grid; gap: var(--space-4); grid-template-columns: minmax(0, 1fr); align-items: start; }
@media (min-width: 64rem) { .olc-layout--open { grid-template-columns: minmax(0, 2fr) minmax(0, 3fr); } }
.olc-row, .olc-msg, .olc-chan { flex-wrap: wrap; align-items: flex-start; }
.olc-open { flex: 1 1 16rem; min-inline-size: 0; display: flex; text-align: start; min-block-size: var(--frame-target, 2.75rem); }
.olc-open[aria-current] .frame-row-t { text-decoration: underline; }
.olc-chan .frame-row-main { flex: 1 1 16rem; gap: var(--space-2); }
.olc-msg .frame-row-main { flex: 1 1 16rem; gap: var(--space-1); }
.olc-msg--out { padding-inline-start: var(--space-4); border-inline-start: 3px solid var(--gov-border); }
.olc-reply { margin-block-start: var(--space-4); }
</style>
