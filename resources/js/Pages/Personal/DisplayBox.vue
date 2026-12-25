<script setup>
/**
 * Personal/DisplayBox — the display box (W-0740, W-0741, lane display-box): the touch settings of
 * displays, the USB drives of the box and the Bluetooth pairing screen.
 *
 * Every control is a plain button, so touch, a keyboard and a TV remote all reach it.
 * The node decides what each person may do (BoxAccess). The page shows what the node allows:
 * a manager (the display's owner or a household officer) opens drives and pairs devices; a guest
 * ejects a drive and connects a paired speaker, and pairs only when the household allowed it.
 * Lane R2: the page sits in the one frame (Household space): cards, rows with the action at the end,
 * and a state chip with a mark and a word for each drive and device.
 */
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import HhStatus from '@/Components/Household/HhStatus.vue';
import '../../../css/cga/household.css';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
// Lane box-files (W-0741): the folders and files of an open drive, and a pairing that asks for a PIN.
import BoxDriveBrowser from '@/Components/Display/BoxDriveBrowser.vue';
import BoxPinPairing from '@/Components/Display/BoxPinPairing.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue'; // lane display: the guide for a speaker or a headset
import { listText } from '@/lib/listText.js';
import { fixedText } from '@/lib/numberText.js';

const props = defineProps({
    level: { type: String, default: null }, why: { type: String, default: null }, available: Boolean, guest_pair: Boolean,
    household: { type: String, default: null }, display_key: { type: String, default: null },
    touch: { type: Object, default: () => ({ edge_pct: 4, long_press_ms: 600 }) },
    touch_limits: { type: Object, default: () => ({ edge_pct: [1, 15], long_press_ms: [300, 2000] }) },
    can_set_touch: Boolean,
    look_for: { type: Object, default: null }, // lane display: { name, kind } of a pairing asked for in words
});
const { t } = useI18n();
const page = usePage();
const manager = computed(() => props.level === 'manager');
const canPair = computed(() => manager.value || guestPair.value);
const ready = computed(() => props.available && !!props.level);

async function call(path, method = 'GET', body = null) {
    const r = method === 'GET'
        ? await fetch(path, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        : await csrfFetch(path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body ?? {}) });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}

/* ------------------------------------------------------------ touch settings */
const touchForm = reactive({ ...props.touch });
const touchMsg = ref(''), touchErr = ref('');
async function saveTouch() {
    touchMsg.value = ''; touchErr.value = '';
    try { Object.assign(touchForm, await call('/display/box/touch', 'PUT', { edge_pct: Number(touchForm.edge_pct), long_press_ms: Number(touchForm.long_press_ms) })); touchMsg.value = t('c_personal.dbx_saved'); } catch (e) { touchErr.value = e.message; }
}

/* ---------------------------------------------------------------- USB drives */
const drives = ref([]), driveErr = ref(''), driveMsg = ref(''), driveBusy = ref(false);
const write = ref(false);
const open = ref(null); // { id, label, read_only }. Lane box-files: BoxDriveBrowser reads the folders itself.
const sizeText = n => (n >= 1e9 ? t('c_personal.dbx_size_gb', { n: fixedText(n / 1e9, 1) }) : t('c_personal.dbx_size_mb', { n: Math.max(1, Math.round(n / 1e6)) }));
const driveName = d => d.label || t('c_personal.dbx_drive_unnamed');

async function loadDrives() {
    driveErr.value = '';
    try { drives.value = (await call('/display/box/drives')).drives || []; } catch (e) { driveErr.value = e.message; }
}
async function openDrive(d) {
    driveErr.value = ''; driveMsg.value = ''; driveBusy.value = true;
    try {
        // Also for a drive that is open already: the box opens it again when another program opened it with weaker rules.
        const mounted = await call('/display/box/drives/mount', 'POST', { id: d.id, write: write.value });
        driveMsg.value = mounted.read_only ? t('c_personal.dbx_drive_open_ro', { name: driveName(d) }) : t('c_personal.dbx_drive_open_rw', { name: driveName(d) });
        open.value = { id: d.id, label: driveName(d), read_only: !!mounted.read_only };
        await loadDrives();
    } catch (e) { driveErr.value = e.message; } finally { driveBusy.value = false; }
}
async function eject(d) {
    driveErr.value = ''; driveMsg.value = ''; driveBusy.value = true;
    try {
        await call('/display/box/drives/eject', 'POST', { id: d.id });
        driveMsg.value = t('c_personal.dbx_drive_ejected', { name: driveName(d) });
        if (open.value?.id === d.id) open.value = null;
        await loadDrives();
    } catch (e) { driveErr.value = e.message; } finally { driveBusy.value = false; }
}

/* ----------------------------------------------------------------- Bluetooth */
const devices = ref([]), btErr = ref(''), btMsg = ref(''), btBusy = ref(''), scanning = ref(false);
const guestPair = ref(props.guest_pair);
const kindLabel = k => t(`c_personal.dbx_kind_${['speaker', 'headset', 'gamepad', 'keyboard', 'mouse', 'tablet', 'phone', 'computer', 'display'].includes(k) ? k : 'other'}`);
async function loadDevices() {
    btErr.value = '';
    try { heard(await call('/display/box/bluetooth')); } catch (e) { btErr.value = e.message; }
}
/* Lane display: the state of the Bluetooth of the box: no adapter, or turned off. */
const adapter = ref(null);
function heard(j) { devices.value = j.devices || []; adapter.value = j.adapter || null; }
const noAdapter = computed(() => adapter.value?.present === false);
async function scan() {
    btErr.value = ''; btMsg.value = ''; scanning.value = true;
    try { heard(await call('/display/box/bluetooth/scan', 'POST')); btMsg.value = t('c_personal.dbx_bt_scan_done'); } catch (e) { btErr.value = e.message; } finally { scanning.value = false; }
}
/* Lane display: "pair a Bluetooth speaker" was said. The page looks for devices, says what fits, and moves the focus
   to its Pair button. A person presses it: words alone pair nothing. */
const btList = ref(null);
const plain = s => String(s || '').toLowerCase();
async function lookFor(want) {
    if (!want || !ready.value || !canPair.value || scanning.value) return;
    btList.value?.scrollIntoView?.({ block: 'start' });
    await scan();
    if (btErr.value) return;
    const fit = devices.value.filter(d => !d.paired && (!want.kind || d.kind === want.kind) && plain(want.name).split(' ').every(w => plain(d.name).includes(w)));
    if (!fit.length) { btMsg.value = t('c_personal.dbx_bt_found_none'); return; }
    btMsg.value = t('c_personal.dbx_bt_found', { names: listText(fit.map(d => d.name)) });
    await nextTick();
    document.getElementById(`dbx-pair-${fit[0].address}`)?.focus();
}
watch(() => props.look_for, lookFor);
/* Lane box-files (W-0741): Pair goes through the pairing agent, which shows a PIN or a question when the device asks. */
const pairing = ref(null);
async function pairDone(state) {
    const d = pairing.value;
    pairing.value = null;
    if (!d) return;
    if (state === 'done') {
        // The agent trusted the device. A guest may not connect every kind of device; the pairing still stands.
        const j = await call('/display/box/bluetooth/act', 'POST', { action: 'connect', address: d.address }).catch(() => null);
        btMsg.value = t(j?.sound === true ? 'c_personal.dbx_bt_done_connect_sound' : 'c_personal.dbx_bt_done_pair', { name: d.name });
    } else btMsg.value = t(`c_personal.bxf_pin_end_${['failed', 'refused', 'timeout', 'stopped'].includes(state) ? state : 'failed'}`, { name: d.name });
    await loadDevices();
}
async function act(d, action) {
    if (action === 'pair') { btErr.value = ''; btMsg.value = ''; pairing.value = d; return; }
    btErr.value = ''; btMsg.value = ''; btBusy.value = d.address;
    try {
        const j = await call('/display/box/bluetooth/act', 'POST', { action, address: d.address });
        btMsg.value = action === 'connect' && j.sound === true ? t('c_personal.dbx_bt_done_connect_sound', { name: d.name }) : t(`c_personal.dbx_bt_done_${action}`, { name: d.name });
        await loadDevices();
    } catch (e) { btErr.value = e.message; } finally { btBusy.value = ''; }
}
const BT_ICON = { speaker: 'speaker', headset: 'audio', phone: 'phone', computer: 'monitor', display: 'monitor', tablet: 'phone' };
const btState = d => (d.connected ? ['check', 'ok', t('c_personal.dbx_bt_connected')] : d.paired ? ['bluetooth', 'muted', t('c_personal.dbx_bt_paired')] : ['plus', 'info', t('c_personal.dbx_bt_new')]);
const driveState = d => (d.locked ? ['lock', 'warn', t('c_personal.dbx_drive_locked')] : d.mounted ? (d.read_only ? ['lock', 'info', t('c_personal.dbx_drive_is_ro')] : ['check', 'ok', t('c_personal.dbx_drive_is_open')]) : ['x', 'muted', t('c_personal.dbx_drive_is_closed')]);
const canConnect = d => manager.value || (d.paired && ['speaker', 'headset'].includes(d.kind));
async function saveGuestPair(v) {
    btErr.value = '';
    try { guestPair.value = (await call('/display/box/guest-pairing', 'PUT', { allowed: v })).guest_pair; } catch (e) { btErr.value = e.message; }
}

/* The drive notice and the spoken command open this page with ?open=<drive>. A manager sees its files at once, read only. */
async function openWanted() {
    const want = new URLSearchParams(String(page.url || '').split('?')[1] || '').get('open');
    if (!want) return;
    await loadDrives();
    const d = drives.value.find(x => x.id === want);
    if (d && manager.value) openDrive(d);
}
watch(() => page.url, () => { if (ready.value) openWanted(); });
onMounted(async () => {
    if (!ready.value) return;
    await Promise.all([loadDrives(), loadDevices()]);
    await openWanted();
    lookFor(props.look_for);
});
</script>

<template>
    <div class="frame-page hh-page">
        <SpaceHead space="household" :title="t('c_personal.dbx_title')" :intro="t('c_personal.dbx_intro')" />

        <EmptyState v-if="!available" icon="info" :title="t('c_personal.dbx_no_service')" />
        <EmptyState v-else-if="!level" icon="lock" :title="why || t('c_personal.dbx_not_here')" />

        <div class="frame-grid">
            <FrameCard :title="t('c_personal.dbx_touch_title')">
                <p class="hh-note">{{ t('c_personal.dbx_touch_how') }}</p>
                <p class="hh-note">{{ t('c_personal.dbx_touch_keys') }}</p>
                <form v-if="can_set_touch" class="hh-form" @submit.prevent="saveTouch">
                    <Field :label="t('c_personal.dbx_touch_edge')"><template #control="{ id }">
                        <input :id="id" v-model="touchForm.edge_pct" type="number" :min="touch_limits.edge_pct[0]" :max="touch_limits.edge_pct[1]" step="1" class="field-input">
                    </template></Field>
                    <Field :label="t('c_personal.dbx_touch_press')"><template #control="{ id }">
                        <input :id="id" v-model="touchForm.long_press_ms" type="number" :min="touch_limits.long_press_ms[0]" :max="touch_limits.long_press_ms[1]" step="50" class="field-input">
                    </template></Field>
                    <Btn variant="primary" type="submit">{{ t('c_personal.dbx_save') }}</Btn>
                </form>
                <p v-else>{{ t('c_personal.dbx_touch_now', { edge: touch.edge_pct, ms: touch.long_press_ms, count: touch.long_press_ms }) }}</p>
                <HhStatus :notice="touchMsg" :error="touchErr" />
            </FrameCard>

            <FrameCard v-if="ready && manager" :title="t('c_personal.dbx_manage_title')">
                <CheckboxField v-if="household" :model-value="guestPair" @update:model-value="saveGuestPair">{{ t('c_personal.dbx_guest_pair') }}</CheckboxField>
                <details class="hh-more">
                    <summary>{{ t('c_hhpages.dbx_key_summary') }}</summary>
                    <p class="hh-note">{{ t('c_personal.dbx_display_key') }} <code>{{ display_key }}</code></p>
                </details>
            </FrameCard>
        </div>

        <template v-if="ready">
            <FrameCard :title="t('c_personal.dbx_drives_title')">
                <p class="hh-note">{{ t('c_personal.dbx_drives_note') }} {{ t('c_personal.dbx_drives_safe') }}</p>
                <p class="hh-note">{{ t('c_personal.dbx_drives_voice') }}</p>
                <div class="hh-actions">
                    <Btn variant="secondary" :disabled="driveBusy" @click="loadDrives"><Icon name="refresh-cw" />{{ t('c_personal.dbx_refresh') }}</Btn>
                    <CheckboxField v-if="manager" v-model="write">{{ t('c_personal.dbx_drive_write') }}</CheckboxField>
                </div>
                <HhStatus :notice="driveMsg" :error="driveErr" />
                <EmptyState v-if="!drives.length" icon="box" :title="t('c_personal.dbx_drives_none')" />
                <ul v-else class="frame-list">
                    <li v-for="d in drives" :key="d.id" class="frame-row">
                        <span class="hh-lead" aria-hidden="true"><Icon name="usb" /></span>
                        <span class="frame-row-main"><span class="frame-row-t">{{ driveName(d) }}</span><span class="frame-row-s">{{ sizeText(d.size) }}</span></span>
                        <span class="frame-chip" :class="`frame-chip--${driveState(d)[1]}`"><Icon :name="driveState(d)[0]" />{{ driveState(d)[2] }}</span>
                        <span class="frame-row-end">
                            <Btn v-if="manager && !d.locked" variant="primary" :disabled="driveBusy" @click="openDrive(d)">{{ t('c_personal.dbx_drive_open') }}</Btn>
                            <Btn variant="secondary" :disabled="driveBusy" @click="eject(d)">{{ t('c_personal.dbx_drive_eject') }}</Btn>
                        </span>
                    </li>
                </ul>
                <BoxDriveBrowser v-if="open" :key="open.id" :drive="open" />
            </FrameCard>

            <div ref="btList"><FrameCard :title="t('c_personal.dbx_bt_title')">
                <p class="hh-note">{{ canPair ? t('c_personal.dbx_bt_how') : t('c_personal.dbx_bt_guest') }}</p>
                <p class="hh-note">{{ t('c_personal.dbx_bt_buttons') }}</p>
                <p v-if="noAdapter" class="hh-note" role="status">{{ t('c_personal.dbx_bt_no_adapter') }}</p>
                <p v-else-if="adapter && adapter.powered === false" class="hh-note" role="status">{{ t('c_personal.dbx_bt_off') }}</p>
                <FlowLaunchCards surface="display.box.bluetooth" />
                <div class="hh-actions">
                    <Btn v-if="canPair" variant="primary" :disabled="scanning || noAdapter" @click="scan"><Icon name="bluetooth" />{{ scanning ? t('c_personal.dbx_bt_scanning') : t('c_personal.dbx_bt_scan') }}</Btn>
                    <Btn variant="secondary" :disabled="scanning" @click="loadDevices"><Icon name="refresh-cw" />{{ t('c_personal.dbx_refresh') }}</Btn>
                </div>
                <BoxPinPairing v-if="pairing" :key="pairing.address" :device="pairing" @done="pairDone" />
                <HhStatus :notice="btMsg" :error="btErr" />
                <EmptyState v-if="!devices.length && !noAdapter" icon="box" :title="t('c_personal.dbx_bt_none')" />
                <ul v-else-if="devices.length" class="frame-list">
                    <li v-for="d in devices" :key="d.address" class="frame-row">
                        <span class="hh-lead" aria-hidden="true"><Icon :name="BT_ICON[d.kind] || 'bluetooth'" /></span>
                        <span class="frame-row-main"><span class="frame-row-t">{{ d.name }}</span><span class="frame-row-s">{{ kindLabel(d.kind) }}</span></span>
                        <span class="frame-chip" :class="`frame-chip--${btState(d)[1]}`"><Icon :name="btState(d)[0]" />{{ btState(d)[2] }}</span>
                        <span class="frame-row-end">
                            <Btn v-if="!d.paired && canPair" :id="`dbx-pair-${d.address}`" variant="primary" :disabled="!!btBusy || !!pairing" @click="act(d, 'pair')">{{ t('c_personal.dbx_bt_pair') }}</Btn>
                            <Btn v-if="d.paired && !d.connected && canConnect(d)" variant="secondary" :disabled="!!btBusy" @click="act(d, 'connect')">{{ t('c_personal.dbx_bt_connect') }}</Btn>
                            <Btn v-if="d.connected && canConnect(d)" variant="secondary" :disabled="!!btBusy" @click="act(d, 'disconnect')">{{ t('c_personal.dbx_bt_disconnect') }}</Btn>
                            <Btn v-if="d.paired && manager" variant="danger" :disabled="!!btBusy" @click="act(d, 'forget')">{{ t('c_personal.dbx_bt_forget') }}</Btn>
                        </span>
                    </li>
                </ul>
            </FrameCard></div>
        </template>
    </div>
</template>
