<script setup>
/**
 * The Interfaces page of Settings. Four parts: install the web app on this phone or computer,
 * pair a device by the short code it shows, the list of paired devices, and the person's keys.
 * A new key is shown once as plain text. No field on this page hides what is typed.
 *
 * Lane R2: the page sits in the one frame (Household space). Pairing comes first. Every device is a
 * row with its room, or "No room set" and the step that sets one. No room name is ever suggested.
 */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue'; // lane GF5-C: the pair-screen guide while no device is paired
import Icon from '@/Components/Ui/Icon.vue';
import HhStatus from '@/Components/Household/HhStatus.vue';
import '../../../css/cga/household.css';
import { appInstalled, installAvailable, installApp } from '@/lib/installedApp';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Btn from '@/Components/Ui/Btn.vue';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import Hint from '@/Components/Ui/Hint.vue'; // lane F29-W3: the one hint, shown on hover, focus and tap
import { listText } from '@/lib/listText.js';

const props = defineProps({ keys: Array, devices: Array, scopes: Array, allow: Array, layouts: Array, code_minutes: Number, notify_devices: Array, owners: Array, levels: Array, channels: Array, pair_address: String, pair_note: { type: String, default: null } });
const { t, te } = useI18n();
const localeFmt = useLocaleFormat();
const state = ref({ keys: props.keys || [], devices: props.devices || [], notify: props.notify_devices || [] });
const busy = ref(false), error = ref(''), notice = ref('');

// The steps shown first are the ones for the device in the person's hand.
const agent = typeof navigator === 'undefined' ? '' : navigator.userAgent;
const platform = /iPhone|iPad|iPod/.test(agent) ? 'ios' : /Android/.test(agent) ? 'android' : /Macintosh/.test(agent) && !/Chrome|Edg|Firefox/.test(agent) ? 'mac' : 'computer';
const platforms = computed(() => [platform, ...['ios', 'android', 'computer', 'mac'].filter(p => p !== platform)]);

function when(value) {
    if (!value) return '';
    const d = new Date(String(value).replace(' ', 'T'));
    return Number.isNaN(d.getTime()) ? String(value) : localeFmt.dateTime(d);
}

async function call(path, method, data) {
    const r = await csrfFetch(path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
    const j = r.status === 204 ? {} : await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}
async function act(fn, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try { await fn(); if (done) notice.value = done; } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const take = j => { state.value = { keys: j.keys || [], devices: j.devices || [], notify: j.notify_devices || [] }; if (j.channels) prs.value.channels = j.channels; };
const refresh = async () => take(await call('/settings/interfaces/list', 'GET'));

// Pair a device: type the code, see which device it is, pick what it may do, approve.
const pair = ref({ code: '', allowed: 'both', name: '', layout: 'standard', owner: 'person', room: '', level: '' });
const found = ref(null);
// Lane qr-short-links (W-0702): a QR code scanned from a device's screen opens this page with ?code= in the address.
onMounted(() => {
    const given = typeof window === 'undefined' ? '' : new URLSearchParams(window.location.search).get('code');
    if (given && /^[A-Za-z0-9-]{6,12}$/.test(given)) pair.value.code = given.toUpperCase();
});
const checkCode = () => act(async () => {
    found.value = null;
    found.value = await call('/settings/interfaces/pair/check', 'POST', { code: pair.value.code });
    pair.value.name = found.value.name;
    // The layout the device asked for is the first choice. The person can change it.
    pair.value.layout = found.value.layout || 'standard';
    pair.value.allowed = found.value.kind === 'voice' ? 'voice' : found.value.kind === 'tv' ? 'display' : 'both';
});
const approve = () => act(async () => {
    take(await call('/settings/interfaces/pair', 'POST', prsPairBody(pair.value)));
    pair.value = { code: '', allowed: 'both', name: '', layout: 'standard', owner: 'person', room: '', level: '' };
    found.value = null;
}, t('c_personal.ifc_pair_done'));
const cancelPair = () => { found.value = null; pair.value = { code: '', allowed: 'both', name: '', layout: 'standard', owner: 'person', room: '', level: '' }; };
const removeDevice = d => act(async () => take(await call(`/settings/interfaces/devices/${d.id}`, 'DELETE')), t('c_personal.ifc_device_removed'));
// A phone or browser that gets notifications (W-0548). Removing it stops its notifications.
const removeNotify = d => act(async () => { await call(`/settings/notifications/devices/${d.id}`, 'DELETE'); await refresh(); }, t('c_personal.phn_device_removed'));

// Keys. The key routes of the Connections page issue and revoke. This page shows them in plain words.
const keyForm = ref({ name: '', days: '', scopes: [] });
const newKey = ref('');
const copied = ref(false);
const createKey = () => act(async () => {
    const f = keyForm.value;
    const out = await call('/connections/keys', 'POST', { name: f.name, scopes: f.scopes, days: f.days ? Number(f.days) : null });
    newKey.value = out.key;
    copied.value = false;
    keyForm.value = { name: '', days: '', scopes: [] };
    await refresh();
});
async function copyKey() {
    try { await navigator.clipboard.writeText(newKey.value); copied.value = true; } catch { copied.value = false; }
}
const revokeKey = k => act(async () => { await call(`/connections/keys/${k.id}`, 'DELETE'); await refresh(); }, t('c_personal.ifc_key_revoked'));
const expiry = ref({}); // key id -> days typed
const setExpiry = k => act(async () => {
    take(await call(`/settings/interfaces/keys/${k.id}/expiry`, 'PUT', { days: expiry.value[k.id] ? Number(expiry.value[k.id]) : null }));
    expiry.value[k.id] = '';
}, t('c_personal.ifc_key_expiry_saved'));
// The address a screen with a browser opens to pair itself. The server builds it from the one base
// address of the box (App\Services\Node\BoxAddress), never from the address of this page.
const pairAddress = props.pair_address || '';
// Lane address (W-0777): the note code the server sends beside a link, as a text key. Empty when no note.
const pairNoteKey = props.pair_note === 'lan' ? 'c_boxaddress.note_lan' : props.pair_note === 'localhost_only' ? 'c_boxaddress.note_localhost_only' : '';
const scopeName = s => t(`c_personal.ifc_scope_${s.replace(':', '_')}`);

// Lane pair-surfaces (W-0510, W-0532): owner, room and level of a device, revoke, send a page to one screen, and the channels.
const prs = ref({ channels: props.channels || [], edit: {}, page: {} });
const prsOwners = computed(() => props.owners || []);
const prsOwnerKey = o => `${o.type}:${o.id}`;
const prsOwnerLabel = o => (o.type === 'person' ? t('c_personal.prs_owner_me') : `${t(`c_personal.prs_owner_${o.type}`)}: ${o.name || ''}`);
function prsPairBody(p) {
    const body = { code: p.code, allowed: p.allowed, name: p.name, layout: p.layout, room: p.room || null };
    const owner = prsOwners.value.find(o => prsOwnerKey(o) === p.owner);
    if (owner && owner.type !== 'person') { body.owner_type = owner.type; body.owner_id = owner.id; }
    if (p.level) body.level = p.level;
    return body;
}
const prsTake = j => { state.value = { ...state.value, devices: j.devices || [] }; prs.value.channels = j.channels || []; };
const prsEditOf = d => (prs.value.edit[d.id] ||= { name: d.name, room: d.room || '', level: d.level || 'S3' });
const prsSave = d => act(async () => {
    const e = prsEditOf(d);
    prsTake(await call(`/settings/interfaces/devices/${d.id}`, 'PATCH', { name: e.name, room: e.room || null, level: e.level }));
    delete prs.value.edit[d.id];
}, t('c_personal.prs_saved'));
const prsRevoke = d => act(async () => prsTake(await call(`/settings/interfaces/devices/${d.id}/revoke`, 'POST')), t('c_personal.ifc_device_removed'));
const prsIsScreen = d => d.collected && (d.allowed === 'display' || d.allowed === 'both');
const prsShow = d => act(async () => {
    const out = await call(`/settings/interfaces/devices/${d.id}/show`, 'POST', { page: prs.value.page[d.id] || '' });
    notice.value = out.text;
});
const prsOwnerOf = d => (d.owner_type === 'person' ? (d.mine ? t('c_personal.prs_owner_me') : t('c_personal.prs_owner_member')) : `${t(`c_personal.prs_owner_${d.owner_type}`)}: ${d.owner_name || ''}`);
// Lane R2: a mark for each kind of device, and the level of a device in words (no level code shown).
const KIND_ICON = { display: 'monitor', tv: 'tv', voice: 'speaker', phone: 'phone', car: 'car', browser: 'monitor' };
const levelWord = l => (te(`c_hhpages.level_${l}`) ? t(`c_hhpages.level_${l}`) : t(`c_personal.prs_level_${l}`));
</script>

<template>
    <div class="frame-page hh-page">
        <SpaceHead space="household" :title="t('c_personal.ifc_title')" :intro="t('c_personal.ifc_intro')" />
        <HhStatus :notice="notice" :error="error" />

        <div class="frame-grid">
            <FrameCard :title="t('c_personal.ifc_pair_title')">
                <p class="hh-note">{{ t('c_personal.ifc_pair_body', { n: code_minutes }) }}</p>
                <form v-if="!found" class="hh-form" @submit.prevent="checkCode">
                    <Field :label="t('c_personal.ifc_pair_code')"><template #control="{ id }">
                        <input :id="id" v-model="pair.code" type="text" required minlength="6" maxlength="12" autocomplete="off" autocapitalize="characters" spellcheck="false" inputmode="text" class="field-input ifc-code">
                    </template></Field>
                    <Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.ifc_pair_next') }}</Btn>
                </form>
                <form v-else class="hh-stack" @submit.prevent="approve">
                    <p class="hh-actions"><strong>{{ t('c_personal.ifc_pair_found', { name: found.name }) }}</strong> <span class="frame-chip frame-chip--info"><Icon :name="KIND_ICON[found.kind] || 'monitor'" />{{ t(`c_personal.ifc_kind_${found.kind}`) }}</span></p>
                    <p class="hh-note">{{ t('c_personal.ifc_pair_found_note') }}</p>
                    <Field :label="t('c_personal.ifc_pair_name')"><template #control="{ id }"><input :id="id" v-model="pair.name" type="text" maxlength="80" autocomplete="off" class="field-input"></template></Field>
                    <fieldset class="hh-fieldset">
                        <legend>{{ t('c_personal.ifc_pair_allow') }}</legend>
                        <RadioGroup v-model="pair.allowed" :label="t('c_personal.ifc_pair_allow')" :options="(allow || []).map(a => ({ value: a, label: t(`c_personal.ifc_allow_${a}`) + ' · ' + t(`c_personal.ifc_allow_${a}_does`) }))" />
                    </fieldset>
                    <fieldset v-if="pair.allowed !== 'voice' && (layouts || []).length > 1" class="hh-fieldset">
                        <legend>{{ t('c_personal.dvs_layout_legend') }}</legend>
                        <RadioGroup v-model="pair.layout" :label="t('c_personal.dvs_layout_legend')" :options="(layouts || []).map(l => ({ value: l, label: t(`c_personal.dvs_layout_${l}`) + ' · ' + t(`c_personal.dvs_layout_${l}_does`) }))" />
                    </fieldset>
                    <!-- Lane pair-surfaces: who owns the device, its room and its level. -->
                    <Field v-if="prsOwners.length > 1" :label="t('c_personal.prs_owner')"><template #control="{ id }">
                        <select :id="id" v-model="pair.owner" class="select">
                            <option v-for="o in prsOwners" :key="prsOwnerKey(o)" :value="o.type === 'person' ? 'person' : prsOwnerKey(o)">{{ prsOwnerLabel(o) }}</option>
                        </select>
                    </template></Field>
                    <!-- Lane R2: no room name is offered. The person types the name the household uses, or leaves it empty. -->
                    <Field :label="t('c_personal.prs_room')" :hint="t('c_hhpages.ifc_room_hint')"><template #control="{ id, describedBy }"><input :id="id" v-model="pair.room" type="text" maxlength="60" autocomplete="off" :aria-describedby="describedBy" class="field-input"></template></Field>
                    <fieldset class="hh-fieldset">
                        <legend>{{ t('c_personal.prs_level') }}</legend>
                        <RadioGroup v-model="pair.level" :label="t('c_personal.prs_level')" :options="[{ value: '', label: t('c_personal.prs_level_auto') }, ...(levels || []).map(l => ({ value: l, label: levelWord(l) }))]" />
                    </fieldset>
                    <div class="hh-actions">
                        <Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.ifc_pair_approve') }}</Btn>
                        <Btn variant="secondary" :disabled="busy" @click="cancelPair">{{ t('c_personal.ifc_pair_cancel') }}</Btn>
                    </div>
                </form>
            </FrameCard>

            <FrameCard :title="t('c_personal.ifc_install_title')">
                <p class="hh-note">{{ t('c_personal.ifc_install_body') }}</p>
                <p v-if="appInstalled" role="status"><span class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.ifc_install_done') }}</span></p>
                <template v-else>
                    <p v-if="installAvailable"><Btn variant="primary" :disabled="busy" @click="installApp">{{ t('c_personal.ifc_install_button') }}</Btn></p>
                    <details v-for="(p, i) in platforms" :key="p" class="hh-more" :open="i === 0 && !installAvailable">
                        <summary>{{ t(`c_personal.ifc_install_${p}`) }}</summary>
                        <ol class="hh-bullets">
                            <li v-for="n in 3" :key="n">{{ t(`c_personal.ifc_install_${p}_${n}`) }}</li>
                        </ol>
                    </details>
                </template>
            </FrameCard>
        </div>

        <FrameCard :title="t('c_personal.ifc_devices_title')">
            <p class="hh-note">{{ t('c_personal.ifc_devices_body') }}</p>
            <EmptyState v-if="!state.devices.length" icon="box" :title="t('c_personal.ifc_devices_none')" :body="t('c_hhpages.ifc_devices_none_body')" />
            <FlowLaunchCards v-if="!state.devices.length" surface="settings.interfaces.devices.empty" />
            <ul v-else class="frame-list">
                <li v-for="d in state.devices" :key="d.id" class="frame-row">
                    <span class="hh-lead" aria-hidden="true"><Icon :name="KIND_ICON[d.kind] || 'monitor'" /></span>
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ d.name }}</span>
                        <span class="frame-row-s">{{ t(`c_personal.ifc_kind_${d.kind}`) }} · {{ t(`c_personal.ifc_allow_${d.allowed}`) }}<template v-if="d.layout === 'car'"> · {{ t('c_personal.dvs_layout_car') }}</template></span>
                        <span class="frame-row-s">{{ prsOwnerOf(d) }} · {{ levelWord(d.level || 'S3') }}</span>
                        <span class="frame-row-s">{{ d.collected ? (d.last_seen_at ? t('c_personal.ifc_device_seen', { when: when(d.last_seen_at) }) : t('c_personal.ifc_device_never')) : '' }}</span>
                    </span>
                    <span class="hh-actions">
                        <span v-if="d.room" class="frame-chip frame-chip--muted"><Icon name="home" size="sm" />{{ d.room }}</span>
                        <span v-else class="frame-chip frame-chip--warn"><Icon name="home" size="sm" />{{ t('c_personal.prs_no_room') }}</span>
                        <span v-if="!d.collected" class="frame-chip frame-chip--info"><Icon name="clock" size="sm" />{{ t('c_personal.ifc_device_waiting') }}</span>
                        <!-- Lane voice-satellite (W-0726): a board that sends its spoken requests to the node as audio. -->
                        <Hint v-if="d.satellite" :text="t('c_personal.vst_badge_hint')" :label="t('c_personal.vst_badge')"><span class="frame-chip frame-chip--muted"><Icon name="mic" />{{ t('c_personal.vst_badge') }}</span></Hint>
                    </span>
                    <span class="frame-row-end">
                        <Btn v-if="d.mine" variant="ghost" :disabled="busy" @click="removeDevice(d)">{{ t('c_personal.ifc_device_remove') }}</Btn>
                        <Btn v-else-if="d.manage" variant="ghost" :disabled="busy" @click="prsRevoke(d)">{{ t('c_personal.ifc_device_remove') }}</Btn>
                    </span>
                    <!-- Lane pair-surfaces: owner, room and level, with the controls to change them. -->
                    <details v-if="d.manage" class="hh-more hh-full">
                        <summary>{{ d.room ? t('c_personal.prs_change') : t('c_hhpages.ifc_set_room') }}</summary>
                        <form class="hh-form" @submit.prevent="prsSave(d)">
                            <Field :label="t('c_personal.ifc_pair_name')"><template #control="{ id }"><input :id="id" v-model="prsEditOf(d).name" type="text" maxlength="80" autocomplete="off" class="field-input"></template></Field>
                            <Field :label="t('c_personal.prs_room')" :hint="t('c_hhpages.ifc_room_hint')"><template #control="{ id, describedBy }"><input :id="id" v-model="prsEditOf(d).room" type="text" maxlength="60" autocomplete="off" :aria-describedby="describedBy" class="field-input"></template></Field>
                            <fieldset class="hh-fieldset hh-wide">
                                <legend>{{ t('c_personal.prs_level') }}</legend>
                                <RadioGroup v-model="prsEditOf(d).level" :label="t('c_personal.prs_level')" :options="(levels || []).map(l => ({ value: l, label: levelWord(l) }))" />
                            </fieldset>
                            <Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.prs_save') }}</Btn>
                        </form>
                    </details>
                    <form v-if="prsIsScreen(d)" class="hh-form hh-full" @submit.prevent="prsShow(d)">
                        <Field :label="t('c_personal.prs_show_page')"><template #control="{ id }"><input :id="id" v-model="prs.page[d.id]" type="text" maxlength="80" autocomplete="off" :placeholder="t('c_personal.prs_show_hint')" class="field-input"></template></Field>
                        <Btn variant="secondary" type="submit" :disabled="busy || !prs.page[d.id]">{{ t('c_personal.prs_show') }}</Btn>
                    </form>
                </li>
            </ul>
        </FrameCard>

        <div class="frame-grid">
            <!-- Lane pair-surfaces (W-0532): the channels that reach the assistant, with their state. -->
            <FrameCard :title="t('c_personal.prs_channels_title')">
                <p class="hh-note">{{ t('c_personal.prs_channels_body') }}</p>
                <ul class="frame-list">
                    <li v-for="c in prs.channels" :key="c.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ t(`c_personal.prs_channel_${c.id}`) }}</span>
                            <span class="frame-row-s">{{ t(`c_personal.prs_reaches_${c.reaches}`) }}<template v-if="c.count"> · {{ t('c_personal.prs_count', { n: c.count }) }}</template><template v-if="c.last_used_at"> · {{ t('c_personal.ifc_device_seen', { when: when(c.last_used_at) }) }}</template></span>
                        </span>
                        <span class="frame-chip" :class="c.state === 'on' ? 'frame-chip--ok' : 'frame-chip--muted'"><Icon :name="c.state === 'on' ? 'check' : 'minus'" size="sm" />{{ t(`c_personal.prs_state_${c.state}`) }}</span>
                    </li>
                </ul>
            </FrameCard>

            <FrameCard :title="t('c_personal.phn_devices_title')" more="/settings/notifications" :more-label="t('c_personal.phn_ifc_link')">
                <p class="hh-note">{{ t('c_personal.phn_devices_body') }}</p>
                <EmptyState v-if="!state.notify.length" icon="bell" :title="t('c_personal.phn_devices_none')" />
                <ul v-else class="frame-list">
                    <li v-for="d in state.notify" :key="d.id" class="frame-row">
                        <span class="hh-lead" aria-hidden="true"><Icon name="phone" /></span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ d.name || t('c_personal.phn_device_unnamed') }}</span>
                            <span class="frame-row-s">{{ t('c_personal.phn_device_added', { when: when(d.added_at) }) }}</span>
                        </span>
                        <span v-if="d.paired" class="frame-chip frame-chip--muted"><Icon name="check" size="sm" />{{ t('c_personal.phn_device_paired') }}</span>
                        <span class="frame-row-end"><Btn variant="ghost" :disabled="busy" @click="removeNotify(d)">{{ t('c_personal.phn_device_remove') }}</Btn></span>
                    </li>
                </ul>
            </FrameCard>
        </div>

        <FrameCard :title="t('c_personal.ifc_keys_title')">
            <p class="hh-note">{{ t('c_personal.ifc_keys_body') }}</p>
            <div v-if="newKey" role="status" class="hh-msg hh-msg--ok ifc-newkey">
                <Icon name="key" />
                <span class="hh-stack">
                    <strong>{{ t('c_personal.ifc_key_new_title') }}</strong>
                    <span>{{ t('c_personal.ifc_key_new_body') }}</span>
                    <code class="ifc-key">{{ newKey }}</code>
                    <span class="hh-actions">
                        <Btn variant="secondary" @click="copyKey"><Icon :name="copied ? 'check' : 'copy'" size="sm" />{{ copied ? t('c_personal.ifc_key_copied') : t('c_personal.ifc_key_copy') }}</Btn>
                        <Btn variant="ghost" @click="newKey = ''">{{ t('c_personal.ifc_key_hide') }}</Btn>
                    </span>
                </span>
            </div>
            <EmptyState v-if="!state.keys.length" icon="key" :title="t('c_personal.ifc_keys_none')" />
            <ul v-else class="frame-list">
                <li v-for="k in state.keys" :key="k.id" class="frame-row">
                    <span class="hh-lead" aria-hidden="true"><Icon name="key" /></span>
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ k.name }}</span>
                        <span class="frame-row-s">{{ t('c_personal.ifc_key_may') }} {{ listText(k.scopes.map(scopeName)) }}</span>
                        <span class="frame-row-s">{{ k.last_used_at ? t('c_personal.ifc_key_used', { when: when(k.last_used_at) }) : t('c_personal.ifc_key_never') }} · {{ k.expires_at ? t('c_personal.ifc_key_ends', { when: when(k.expires_at) }) : t('c_personal.ifc_key_no_end') }}</span>
                    </span>
                    <span class="frame-row-end"><Btn variant="ghost" :disabled="busy" @click="revokeKey(k)">{{ t('c_personal.ifc_key_revoke') }}</Btn></span>
                    <form class="hh-form hh-full" @submit.prevent="setExpiry(k)">
                        <Field :label="t('c_personal.ifc_key_days_change')"><template #control="{ id }"><input :id="id" v-model="expiry[k.id]" type="number" min="1" max="730" inputmode="numeric" class="field-input"></template></Field>
                        <Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.ifc_key_days_save') }}</Btn>
                    </form>
                </li>
            </ul>
            <details class="hh-more">
                <summary><Icon name="plus" size="sm" />{{ t('c_personal.ifc_key_make') }}</summary>
                <form class="hh-form" @submit.prevent="createKey">
                    <Field :label="t('c_personal.ifc_key_name')" :hint="t('c_personal.ifc_key_name_hint')"><template #control="{ id, describedBy }"><input :id="id" v-model="keyForm.name" type="text" required maxlength="80" autocomplete="off" :aria-describedby="describedBy" class="field-input"></template></Field>
                    <Field :label="t('c_personal.ifc_key_days')"><template #control="{ id }"><input :id="id" v-model="keyForm.days" type="number" min="1" max="730" inputmode="numeric" class="field-input"></template></Field>
                    <fieldset class="hh-fieldset hh-wide">
                        <legend>{{ t('c_personal.ifc_key_may') }}</legend>
                        <CheckboxField v-for="s in scopes" :key="s" :model-value="keyForm.scopes.includes(s)" @update:model-value="on => keyForm.scopes = on ? [...keyForm.scopes, s] : keyForm.scopes.filter(x => x !== s)">{{ scopeName(s) }}</CheckboxField>
                    </fieldset>
                    <Btn variant="primary" type="submit" :disabled="busy || !keyForm.scopes.length">{{ t('c_personal.ifc_key_create') }}</Btn>
                </form>
            </details>
        </FrameCard>

        <!-- The help note that was the page "Assistant surfaces". That address now leads here. -->
        <FrameCard :title="t('c_personal.pmg_where_title')">
            <p>{{ t('c_personal.pmg_where_body') }}</p>
            <ul class="hh-bullets">
                <li>{{ t('c_personal.pmg_where_app') }}</li>
                <li>{{ t('c_personal.pmg_where_device') }}</li>
                <li>{{ t('c_personal.pmg_where_outside') }}</li>
            </ul>
            <p class="hh-note">{{ t('c_personal.pmg_where_who') }}</p>
            <details class="hh-more">
                <summary>{{ t('c_personal.ifc_maker_title') }}</summary>
                <p>{{ t('c_personal.ifc_maker_body') }}</p>
                <p><code data-no-i18n>python -m statecraft_voice.pair</code></p>
                <p>{{ t('c_personal.dvs_screen_hint') }} <code class="ifc-key">{{ pairAddress }}</code></p>
                <p v-if="pairNoteKey" class="hh-note">{{ t(pairNoteKey) }}</p>
                <p class="hh-note">{{ t('c_personal.ifc_maker_note') }}</p>
            </details>
        </FrameCard>
    </div>
</template>

<style scoped>
.ifc-code { font-family: var(--font-mono); letter-spacing: 0.15em; text-transform: uppercase; font-size: var(--text-xl); }
.ifc-key { overflow-wrap: anywhere; word-break: break-all; font-family: var(--font-mono); }
</style>
