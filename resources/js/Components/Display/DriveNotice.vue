<script setup>
/* The notice for a USB drive (W-0741, lane display-box). Mounted in the screen bar of a kiosk display.
   It asks the node for the box's drives at the interval the node gives. When a drive appears that was
   not there before, a notice shows with Show and Eject. On a display that is not a box with a device
   service the first answer is a refusal, and it stops asking. */
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';

const { t } = useI18n();
const notice = ref(null); // { id, label }
const error = ref('');
const KEY = 'cga.dbx.drives';
let timer = null;
let known = null;

function remember(ids) {
    known = ids;
    try { sessionStorage.setItem(KEY, JSON.stringify(ids)); } catch { /* Private mode keeps no copy. */ }
}

async function look() {
    let r;
    try { r = await fetch('/display/box/drives', { credentials: 'same-origin', headers: { Accept: 'application/json' } }); } catch { return true; }
    if (!r.ok) return r.status !== 403 && r.status !== 503; // no box here: stop asking
    const drives = (await r.json().catch(() => ({}))).drives || [];
    const ids = drives.map(d => d.id);
    if (known !== null) {
        const fresh = drives.find(d => !known.includes(d.id));
        if (fresh) notice.value = { id: fresh.id, label: fresh.label || t('c_personal.dbx_drive_unnamed') };
        if (notice.value && !ids.includes(notice.value.id)) notice.value = null;
    }
    remember(ids);
    return true;
}

async function eject() {
    error.value = '';
    const r = await csrfFetch('/display/box/drives/eject', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ id: notice.value.id }) }).catch(() => null);
    if (r?.ok) notice.value = null;
    else error.value = (await r?.json().catch(() => ({})))?.message || t('c_personal.failed');
}

onMounted(async () => {
    try { const saved = JSON.parse(sessionStorage.getItem(KEY) || 'null'); if (Array.isArray(saved)) known = saved; } catch { /* Start fresh. */ }
    let seconds = 5;
    try {
        const s = await (await fetch('/display/box/touch', { credentials: 'same-origin', headers: { Accept: 'application/json' } })).json();
        if (Number(s.drive_poll_seconds) >= 3) seconds = Number(s.drive_poll_seconds);
    } catch { /* The default stays. */ }
    if (!(await look())) return;
    // One question at a time: a box that answers slowly does not get a second one beside the first.
    let asking = false;
    timer = setInterval(async () => {
        if (asking) return;
        asking = true;
        try { if (!(await look())) clearInterval(timer); } finally { asking = false; }
    }, seconds * 1000);
});
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <!-- Drawn over the page, so it shows also while a swipe has hidden the screen bar. -->
    <Teleport to="body">
    <div v-if="notice" class="dbx-drive" role="status">
        <span>{{ t('c_personal.dbx_drive_plugged', { name: notice.label }) }}</span>
        <a class="dbx-drive-btn" :href="`/display/box?open=${encodeURIComponent(notice.id)}`">{{ t('c_personal.dbx_drive_show') }}</a>
        <button type="button" class="dbx-drive-btn" @click="eject">{{ t('c_personal.dbx_drive_eject') }}</button>
        <button type="button" class="dbx-drive-btn" @click="notice = null">{{ t('c_personal.dbx_hide') }}</button>
        <span v-if="error" role="alert">{{ error }}</span>
    </div>
    </Teleport>
</template>

<style scoped>
.dbx-drive { position: fixed; z-index: 5500; inset-inline: 1rem; inset-block-start: 1rem; display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem;
    padding: 0.6rem 0.9rem; border-radius: 0.75rem; border: 2px solid var(--gov-focus, Highlight); background: var(--gov-surface, Canvas); color: inherit; font-weight: 600;
    box-shadow: 0 0.5rem 1.5rem rgb(0 0 0 / 0.35); }
.dbx-drive-btn { display: inline-flex; align-items: center; min-height: 2.75rem; padding: 0.4rem 0.9rem; border-radius: 0.75rem; border: 1px solid var(--gov-border, currentColor);
    background: transparent; color: inherit; font: inherit; text-decoration: none; cursor: pointer; }
</style>
