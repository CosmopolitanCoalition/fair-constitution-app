<script setup>
/**
 * Ui/CarSayIt — "Say it" in a car (lane F29-W3).
 *
 * In a car a person does not type. Where a page has a long text entry (a new task, a new event, a
 * reply), the car screen hides that entry (.car-hide) and shows this one large button instead. The
 * button starts the voice entry the frame already has: the voice button of the car bar
 * (Layouts/AppShellV2.vue, Layouts/carVoice.js). It builds no voice path of its own. When the frame
 * shows no voice button, it opens the car page, the same place the voice button opens on a browser
 * with no speech service.
 *
 * Drawn only when the device mode is "car" (and hidden by .car-only everywhere else).
 */
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useDeviceMode } from '@/lib/deviceMode.js';
import Icon from '@/Components/Ui/Icon.vue';
import { apart } from '@/lib/bidi.js';

defineProps({
    /** An example of what to say on this page ("add a task: buy milk"). */
    example: { type: String, default: '' },
});

const { t } = useI18n();
const { mode } = useDeviceMode();

/** The frame's voice button, or null. Exported through the component for a test. */
function frameVoice(doc = typeof document !== 'undefined' ? document : null) {
    return doc?.querySelector?.('.shell-menu-voice') ?? null;
}

function sayIt() {
    const button = frameVoice();
    if (button) button.click();
    else router.visit('/car');
}
</script>

<template>
    <div v-if="mode === 'car'" class="car-say car-only" data-car-say>
        <button type="button" class="btn btn--primary" @click="sayIt"><Icon name="mic" size="sm" />{{ t('c_frame.car_say') }}</button>
        <p v-if="example">{{ t('c_frame.car_say_hint', { example: apart(example) }) }}</p>
    </div>
</template>
