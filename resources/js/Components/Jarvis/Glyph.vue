<script setup>
/* Line icons for the room controls. Drawn here so they look the same on any display, with no emoji font. */
const PATHS = {
    speaker: 'M4 9v6h4l5 4V5L8 9H4zm12-1a5 5 0 0 1 0 8',
    speakerOff: 'M4 9v6h4l5 4V5L8 9H4zm12 0l5 6m0-6l-5 6',
    mic: 'M12 3a3 3 0 0 0-3 3v5a3 3 0 0 0 6 0V6a3 3 0 0 0-3-3zM6 11a6 6 0 0 0 12 0M12 17v4',
    micOff: 'M12 3a3 3 0 0 0-3 3v5a3 3 0 0 0 6 0V6a3 3 0 0 0-3-3zM6 11a6 6 0 0 0 12 0M12 17v4M4 4l16 16',
    camera: 'M3 7h11v10H3zM14 11l7-4v10l-7-4',
    cameraOff: 'M3 7h11v10H3zM14 11l7-4v10l-7-4M3 3l18 18',
};
defineProps({ name: { type: String, required: true } });
</script>

<template>
    <svg viewBox="0 0 24 24" width="1.3em" height="1.3em" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path :d="PATHS[name]" /></svg>
</template>
