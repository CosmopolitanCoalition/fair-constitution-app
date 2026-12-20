<script setup>
/**
 * Frame/ShortcutsCard — the keyboard shortcuts of the frame and their help card (work row W-0929).
 *
 * It hears the keys of the whole page and runs the shortcuts of lib/shortcuts.js: open the
 * assistant, go to one of the five spaces, put the focus in the search field, show this card.
 * The card lists every shortcut and holds the switch that turns them all off.
 */
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import { useAssistant } from '@/composables/useAssistant';
import { SEARCH_EVENT, SEARCH_PAGE } from '@/lib/frameSearch.js';
import { SHORTCUTS, SHORTCUTS_EVENT, runShortcut, setShortcuts, shortcutFor, shortcutsOn } from '@/lib/shortcuts.js';
import { SPACES } from '@/lib/spaces.js';

const props = defineProps({
    /** The setup is still running: the box space leads to the checklist, as in the navigation. */
    setupIncomplete: { type: Boolean, default: false },
});
const { t } = useI18n({ useScope: 'global' });
const { open: openAssistant } = useAssistant();
const card = ref(null);
const on = ref(true);

const how = {
    assistant: () => openAssistant(),
    /* The search field of the frame takes the message. A frame with no field opens the search page. */
    search: () => { if (window.dispatchEvent(new CustomEvent(SEARCH_EVENT, { cancelable: true }))) router.visit(SEARCH_PAGE); },
    space: (id) => {
        const space = SPACES.find(s => s.id === id);
        if (space) router.visit(id === 'box' && props.setupIncomplete ? '/spaces/box/setup' : space.pages[0][1]);
    },
    help: () => show(),
};
function onKey(e) {
    const shortcut = shortcutFor(e, { doc: document, on: on.value });
    if (shortcut && runShortcut(shortcut, how)) e.preventDefault();
}
async function show() {
    if (!card.value || card.value.open) return;
    card.value.showModal();
    await nextTick();
    card.value.querySelector('button')?.focus();
}
function close() { card.value?.close(); }
function onSwitch(value) { on.value = setShortcuts(value); }

onMounted(() => {
    on.value = shortcutsOn();
    document.addEventListener('keydown', onKey);
    window.addEventListener(SHORTCUTS_EVENT, show);
});
onBeforeUnmount(() => {
    document.removeEventListener('keydown', onKey);
    window.removeEventListener(SHORTCUTS_EVENT, show);
});
</script>

<template>
    <dialog ref="card" class="frame-shortcuts" aria-labelledby="frame-shortcuts-title" @click.self="close">
        <div class="frame-shortcuts-body">
            <h2 id="frame-shortcuts-title">{{ t('c_frame.sc_title') }}</h2>
            <p>{{ t('c_frame.sc_lead') }}</p>
            <dl class="frame-shortcuts-list">
                <div v-for="s in SHORTCUTS" :key="s.id" class="frame-shortcuts-row" :data-shortcut="s.id">
                    <dt><kbd>{{ s.key }}</kbd></dt>
                    <dd>{{ t(s.labelKey) }}</dd>
                </div>
            </dl>
            <CheckboxField :model-value="on" @update:model-value="onSwitch">{{ t('c_frame.sc_on') }}</CheckboxField>
            <p class="frame-shortcuts-note">{{ t('c_frame.sc_note') }}</p>
            <Btn variant="primary" @click="close">{{ t('c_frame.sc_close') }}</Btn>
        </div>
    </dialog>
</template>
