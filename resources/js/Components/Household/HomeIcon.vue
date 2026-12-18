<script setup>
/**
 * Household/HomeIcon — the marks of the home pages (lane R2): sound, speakers, microphones, screens
 * and home devices. Ui/Icon holds the shared vocabulary and has none of these yet, so the Household
 * pages read them here. A name this file does not know goes on to Ui/Icon.
 * The icon is decorative unless a label is given.
 */
import { computed } from 'vue';
import {
    AudioLines, Bluetooth, Blinds, Captions, Car, Cast, DoorOpen, Fan, Folder, House, LayoutGrid, Lightbulb, Lock,
    Mic, MicOff, Monitor, Pause, Pencil, Play, Plug, Power, QrCode, Radio, SkipBack, SkipForward, Smartphone, Speaker,
    Square, Thermometer, Trash2, Tv, Undo2, Usb, UserPlus, Volume1, Volume2, VolumeX, Wand2,
} from 'lucide-vue-next';
import Icon from '@/Components/Ui/Icon.vue';

const HOME_ICONS = {
    'audio': AudioLines, 'bluetooth': Bluetooth, 'blinds': Blinds, 'captions': Captions, 'car': Car, 'cast': Cast,
    'door': DoorOpen, 'fan': Fan, 'folder': Folder, 'house': House, 'layout': LayoutGrid, 'light': Lightbulb, 'lock-home': Lock,
    'mic': Mic, 'mic-off': MicOff, 'monitor': Monitor, 'pause': Pause, 'pencil': Pencil, 'play': Play, 'plug': Plug,
    'power': Power, 'qr': QrCode, 'radio': Radio, 'previous': SkipBack, 'next': SkipForward, 'phone': Smartphone,
    'speaker': Speaker, 'stop': Square, 'thermometer': Thermometer, 'trash': Trash2, 'tv': Tv, 'undo': Undo2, 'usb': Usb,
    'user-plus': UserPlus, 'volume-down': Volume1, 'volume-up': Volume2, 'mute': VolumeX, 'scene': Wand2,
};

const props = defineProps({
    name: { type: String, required: true },
    label: { type: String, default: null },
});
const glyph = computed(() => HOME_ICONS[props.name] ?? null);
</script>

<template>
    <component :is="glyph" v-if="glyph" class="icon" :role="label ? 'img' : undefined" :aria-label="label || undefined" :aria-hidden="label ? undefined : 'true'" />
    <Icon v-else :name="name" :label="label" />
</template>
