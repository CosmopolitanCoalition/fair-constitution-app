<script setup>
/**
 * Personal/DisplayBox — the display box (W-0740, W-0741, lane display-box): the touch settings of
 * displays, the USB drives of the box and the Bluetooth pairing screen.
 *
 * Every control is a plain button, so touch, a keyboard and a TV remote all reach it.
 * The node decides what each person may do (BoxAccess). The page shows what the node allows:
 * a manager (the display's owner or a household officer) opens drives and pairs devices; a guest
 * ejects a drive and connects a paired speaker, and pairs only when the household allowed it.
 */
import { computed, onMounted, reactive, ref } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';

const props = defineProps({
    level: { type: String, default: null }, why: { type: String, default: null }, available: Boolean, guest_pair: Boolean,
    household: { type: String, default: null }, display_key: { type: String, default: null },
    touch: { type: Object, default: () => ({ edge_pct: 4, long_press_ms: 600 }) },
    touch_limits: { type: Object, default: () => ({ edge_pct: [1, 15], long_press_ms: [300, 2000] }) },
    can_set_touch: Boolean,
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
const open = ref(null); // { id, label, path, entries, more, read_only }
const sizeText = n => (n >= 1e9 ? t('c_personal.dbx_size_gb', { n: (n / 1e9).toFixed(1) }) : t('c_personal.dbx_size_mb', { n: Math.max(1, Math.round(n / 1e6)) }));
const driveName = d => d.label || t('c_personal.dbx_drive_unnamed');

async function loadDrives() {
    driveErr.value = '';
    try { drives.value = (await call('/display/box/drives')).drives || []; } catch (e) { driveErr.value = e.message; }
}
async function openDrive(d, path = '') {
    driveErr.value = ''; driveMsg.value = ''; driveBusy.value = true;
    try {
        let mounted = d;
        if (!d.mounted) {
            mounted = await call('/display/box/drives/mount', 'POST', { id: d.id, write: write.value });
            driveMsg.value = mounted.read_only ? t('c_personal.dbx_drive_open_ro', { name: driveName(d) }) : t('c_personal.dbx_drive_open_rw', { name: driveName(d) });
        }
        const list = await call(`/display/box/drives/files?id=${encodeURIComponent(d.id)}&path=${encodeURIComponent(path)}`);
        open.value = { id: d.id, label: driveName(d), read_only: mounted.read_only, ...list };
        await loadDrives();
    } catch (e) { driveErr.value = e.message; } finally { driveBusy.value = false; }
}
const into = name => openDrive({ id: open.value.id, mounted: true, read_only: open.value.read_only }, open.value.path ? `${open.value.path}/${name}` : name);
const up = () => openDrive({ id: open.value.id, mounted: true, read_only: open.value.read_only }, open.value.path.split('/').slice(0, -1).join('/'));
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
    try { devices.value = (await call('/display/box/bluetooth')).devices || []; } catch (e) { btErr.value = e.message; }
}
async function scan() {
    btErr.value = ''; btMsg.value = ''; scanning.value = true;
    try { devices.value = (await call('/display/box/bluetooth/scan', 'POST')).devices || []; btMsg.value = t('c_personal.dbx_bt_scan_done'); } catch (e) { btErr.value = e.message; } finally { scanning.value = false; }
}
async function act(d, action) {
    btErr.value = ''; btMsg.value = ''; btBusy.value = d.address;
    try {
        await call('/display/box/bluetooth/act', 'POST', { action, address: d.address });
        // A new device is trusted right after pairing, so it connects again by itself.
        // A guest may not connect every kind of device; the pairing still stands when the connect is refused.
        if (action === 'pair') {
            await call('/display/box/bluetooth/act', 'POST', { action: 'trust', address: d.address }).catch(() => null);
            await call('/display/box/bluetooth/act', 'POST', { action: 'connect', address: d.address }).catch(() => null);
        }
        btMsg.value = t(`c_personal.dbx_bt_done_${action}`, { name: d.name });
        await loadDevices();
    } catch (e) { btErr.value = e.message; } finally { btBusy.value = ''; }
}
const canConnect = d => manager.value || (d.paired && ['speaker', 'headset'].includes(d.kind));
async function saveGuestPair(v) {
    btErr.value = '';
    try { guestPair.value = (await call('/display/box/guest-pairing', 'PUT', { allowed: v })).guest_pair; } catch (e) { btErr.value = e.message; }
}

onMounted(async () => {
    if (!ready.value) return;
    await Promise.all([loadDrives(), loadDevices()]);
    /* The drive notice opens this page with ?open=<drive>. A manager sees its files at once, read only. */
    const want = new URLSearchParams(String(page.url || '').split('?')[1] || '').get('open');
    const d = drives.value.find(x => x.id === want);
    if (d && manager.value) openDrive(d);
});
</script>

<template>
    <SettingsShell :title="t('c_personal.dbx_title')">
        <template #intro>{{ t('c_personal.dbx_intro') }}</template>

        <section class="app-setting-card" aria-labelledby="dbx-touch">
            <h2 id="dbx-touch">{{ t('c_personal.dbx_touch_title') }}</h2>
            <p class="muted">{{ t('c_personal.dbx_touch_how') }}</p>
            <p class="muted">{{ t('c_personal.dbx_touch_keys') }}</p>
            <form v-if="can_set_touch" class="dbx-form" @submit.prevent="saveTouch">
                <Field :label="t('c_personal.dbx_touch_edge')"><template #control="{ id }">
                    <input :id="id" v-model="touchForm.edge_pct" type="number" :min="touch_limits.edge_pct[0]" :max="touch_limits.edge_pct[1]" step="1" class="field-input">
                </template></Field>
                <Field :label="t('c_personal.dbx_touch_press')"><template #control="{ id }">
                    <input :id="id" v-model="touchForm.long_press_ms" type="number" :min="touch_limits.long_press_ms[0]" :max="touch_limits.long_press_ms[1]" step="50" class="field-input">
                </template></Field>
                <Btn variant="primary" type="submit">{{ t('c_personal.dbx_save') }}</Btn>
                <p v-if="touchMsg" role="status">{{ touchMsg }}</p>
                <p v-if="touchErr" role="alert" class="field-error">{{ touchErr }}</p>
            </form>
            <p v-else class="muted">{{ t('c_personal.dbx_touch_now', { edge: touch.edge_pct, ms: touch.long_press_ms }) }}</p>
        </section>

        <p v-if="!available" class="muted">{{ t('c_personal.dbx_no_service') }}</p>
        <p v-else-if="!level" class="muted">{{ why || t('c_personal.dbx_not_here') }}</p>

        <template v-if="ready">
            <section class="app-setting-card" aria-labelledby="dbx-drives">
                <h2 id="dbx-drives">{{ t('c_personal.dbx_drives_title') }}</h2>
                <p class="muted">{{ t('c_personal.dbx_drives_note') }}</p>
                <div class="dbx-line">
                    <Btn variant="secondary" :disabled="driveBusy" @click="loadDrives">{{ t('c_personal.dbx_refresh') }}</Btn>
                    <CheckboxField v-if="manager" v-model="write">{{ t('c_personal.dbx_drive_write') }}</CheckboxField>
                </div>
                <p v-if="driveMsg" role="status" class="dbx-notice">{{ driveMsg }}</p>
                <p v-if="driveErr" role="alert" class="field-error">{{ driveErr }}</p>
                <p v-if="!drives.length" class="muted">{{ t('c_personal.dbx_drives_none') }}</p>
                <ul class="dbx-list">
                    <li v-for="d in drives" :key="d.id" class="dbx-row">
                        <span><strong>{{ driveName(d) }}</strong> <span class="muted">{{ sizeText(d.size) }} · {{ d.mounted ? (d.read_only ? t('c_personal.dbx_drive_is_ro') : t('c_personal.dbx_drive_is_open')) : t('c_personal.dbx_drive_is_closed') }}</span></span>
                        <span class="dbx-acts">
                            <Btn v-if="manager" variant="primary" :disabled="driveBusy" @click="openDrive(d)">{{ t('c_personal.dbx_drive_open') }}</Btn>
                            <Btn variant="secondary" :disabled="driveBusy" @click="eject(d)">{{ t('c_personal.dbx_drive_eject') }}</Btn>
                        </span>
                    </li>
                </ul>
                <div v-if="open" class="dbx-files" aria-live="polite">
                    <h3>{{ t('c_personal.dbx_files_title', { name: open.label }) }}</h3>
                    <p class="muted">{{ open.path ? '/' + open.path : '/' }} <span v-if="open.read_only">· {{ t('c_personal.dbx_drive_is_ro') }}</span></p>
                    <Btn v-if="open.path" variant="secondary" :disabled="driveBusy" @click="up">{{ t('c_personal.dbx_files_up') }}</Btn>
                    <p v-if="!open.entries.length" class="muted">{{ t('c_personal.dbx_files_empty') }}</p>
                    <ul class="dbx-list">
                        <li v-for="e in open.entries" :key="e.name" class="dbx-row">
                            <Btn v-if="e.folder" variant="ghost" :disabled="driveBusy" :aria-label="t('c_personal.dbx_files_open_folder', { name: e.name })" @click="into(e.name)">📁 {{ e.name }}</Btn>
                            <span v-else>{{ e.name }} <span class="muted">{{ sizeText(e.size) }}</span></span>
                        </li>
                    </ul>
                    <p v-if="open.more" class="muted">{{ t('c_personal.dbx_files_more') }}</p>
                </div>
            </section>

            <section class="app-setting-card" aria-labelledby="dbx-bt">
                <h2 id="dbx-bt">{{ t('c_personal.dbx_bt_title') }}</h2>
                <p class="muted">{{ canPair ? t('c_personal.dbx_bt_how') : t('c_personal.dbx_bt_guest') }}</p>
                <div class="dbx-line">
                    <Btn v-if="canPair" variant="primary" :disabled="scanning" @click="scan">{{ scanning ? t('c_personal.dbx_bt_scanning') : t('c_personal.dbx_bt_scan') }}</Btn>
                    <Btn variant="secondary" :disabled="scanning" @click="loadDevices">{{ t('c_personal.dbx_refresh') }}</Btn>
                </div>
                <p v-if="btMsg" role="status">{{ btMsg }}</p>
                <p v-if="btErr" role="alert" class="field-error">{{ btErr }}</p>
                <p v-if="!devices.length" class="muted">{{ t('c_personal.dbx_bt_none') }}</p>
                <ul class="dbx-list">
                    <li v-for="d in devices" :key="d.address" class="dbx-row">
                        <span><strong>{{ d.name }}</strong> <span class="muted">{{ kindLabel(d.kind) }} · {{ d.connected ? t('c_personal.dbx_bt_connected') : d.paired ? t('c_personal.dbx_bt_paired') : t('c_personal.dbx_bt_new') }}</span></span>
                        <span class="dbx-acts">
                            <Btn v-if="!d.paired && canPair" variant="primary" :disabled="!!btBusy" @click="act(d, 'pair')">{{ t('c_personal.dbx_bt_pair') }}</Btn>
                            <Btn v-if="d.paired && !d.connected && canConnect(d)" variant="secondary" :disabled="!!btBusy" @click="act(d, 'connect')">{{ t('c_personal.dbx_bt_connect') }}</Btn>
                            <Btn v-if="d.connected && canConnect(d)" variant="secondary" :disabled="!!btBusy" @click="act(d, 'disconnect')">{{ t('c_personal.dbx_bt_disconnect') }}</Btn>
                            <Btn v-if="d.paired && manager" variant="danger" :disabled="!!btBusy" @click="act(d, 'forget')">{{ t('c_personal.dbx_bt_forget') }}</Btn>
                        </span>
                    </li>
                </ul>
            </section>

            <section v-if="manager" class="app-setting-card" aria-labelledby="dbx-manage">
                <h2 id="dbx-manage">{{ t('c_personal.dbx_manage_title') }}</h2>
                <CheckboxField v-if="household" :model-value="guestPair" @update:model-value="saveGuestPair">{{ t('c_personal.dbx_guest_pair') }}</CheckboxField>
                <p class="muted">{{ t('c_personal.dbx_display_key') }} <code>{{ display_key }}</code></p>
            </section>
        </template>
    </SettingsShell>
</template>

<style scoped>
.dbx-form { display: grid; gap: 0.6rem; max-width: 28rem; }
.dbx-line { display: flex; flex-wrap: wrap; align-items: center; gap: 0.6rem; margin-block: 0.5rem; }
.dbx-list { list-style: none; padding: 0; margin: 0.5rem 0; }
.dbx-row { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.5rem; padding-block: 0.6rem; border-top: 1px solid var(--gov-border, currentColor); overflow-wrap: anywhere; }
.dbx-acts { display: flex; flex-wrap: wrap; gap: 0.5rem; }
.dbx-acts :deep(.btn) { min-block-size: 3rem; }
.dbx-notice { font-weight: 600; }
.dbx-files { margin-top: 1rem; }
</style>
