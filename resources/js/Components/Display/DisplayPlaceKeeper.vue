<script setup>
/* W-0538 - keeps the place of the person on a shared display: the page in view and the open tab group.
   When the person takes the display again, the node opens their page, and this part opens their group.
   It shows nothing. It runs on a shared display only, and never in guest mode (the bar is hidden then). */
import { onBeforeUnmount, onMounted, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ path: { type: String, default: '' }, groupId: { type: String, default: null } });
const emit = defineEmits(['restore']);
const page = usePage();
let ready = false;
let timer = null;

function save() {
    if (!ready || !page.props.kiosk || !props.path) return;
    clearTimeout(timer);
    // A short wait, so a run of quick page changes is one save.
    timer = setTimeout(() => {
        csrfFetch('/display/place', {
            method: 'PUT', headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify({ path: props.path, group_id: props.groupId || null }),
        }).catch(() => {});
    }, 800);
}

onMounted(async () => {
    if (!page.props.kiosk) return;
    try {
        const r = await fetch('/display/place', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        const place = r.ok ? (await r.json()).place : null;
        // The group comes back only on the page the person left. Elsewhere the bar picks the group of the page.
        if (place && place.group_id && place.path === props.path) emit('restore', place.group_id);
    } catch { /* The place is an extra. The page works without it. */ }
    ready = true;
    // The page the person is on now is their place, until they move.
    save();
});
onBeforeUnmount(() => clearTimeout(timer));
watch(() => [props.path, props.groupId], save);
</script>

<template>
    <span hidden />
</template>
