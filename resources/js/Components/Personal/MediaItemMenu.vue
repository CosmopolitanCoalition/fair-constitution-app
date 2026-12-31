<script setup>
/**
 * The menu of one file or folder of the media library (operator, 2026-12-31). A right click, the menu key of a remote
 * or the small button of the row opens it. It holds what stood on every row before: the library and the labels.
 */
import { nextTick, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import ItemLabels from '@/Components/Labels/ItemLabels.vue';
import GroupingMove from '@/Components/Personal/GroupingMove.vue';
import { hideItem } from '@/lib/privateMedia';

const props = defineProps({
    item: { type: Object, required: true },
    /** The item is in the private library now. */
    hidden: { type: Boolean, default: false },
    /** The person's other libraries. */
    libraries: { type: Array, default: () => [] },
});
const emit = defineEmits(['close', 'changed']);
const { t } = useI18n();
const box = ref(null), busy = ref(false), error = ref('');
const before = document.activeElement;
function close() {
    if (box.value?.open) box.value.close();
    emit('close');
    nextTick(() => before?.isConnected && before.focus?.());
}
async function hide() {
    busy.value = true; error.value = '';
    try { await hideItem(props.item.path, !props.hidden); emit('changed'); close(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
onMounted(() => { box.value?.showModal(); box.value?.querySelector('button')?.focus(); });
</script>

<template>
    <dialog ref="box" class="mim" aria-labelledby="mim-title" @cancel.prevent="close" @click.self="close">
        <h2 id="mim-title">{{ item.name }}</h2>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <div class="mim-list">
            <button type="button" class="mim-act" data-hide :disabled="busy" @click="hide"><Icon :name="hidden ? 'unlock' : 'lock'" />{{ hidden ? t('c_personal.pvm_show_item') : t('c_personal.pvm_hide_item') }}</button>
            <GroupingMove v-if="!hidden" kind="media_library" :item="item.path" :current="item.library" :groupings="libraries" :label="item.name" @moved="emit('changed'); close()" />
            <ItemLabels v-if="!item.dir" kind="media" :item-key="item.path" @changed="emit('changed')" />
            <button type="button" class="mim-act" @click="close"><Icon name="x" />{{ t('c_personal.pvm_close') }}</button>
        </div>
    </dialog>
</template>

<style scoped>
.mim { margin: auto; inline-size: min(26rem, 92vw); padding: 1.25rem; border: 1px solid var(--gov-border); border-radius: 1.25rem; background: var(--gov-surface); color: var(--gov-fg-strong); box-shadow: var(--shadow-lg); }
.mim::backdrop { background: color-mix(in oklch, var(--cc-black) 60%, transparent); }
.mim h2 { margin: 0 0 .75rem; font-size: 1.1rem; overflow-wrap: anywhere; }
.mim-list { display: grid; gap: .6rem; }
.mim-act { display: flex; align-items: center; gap: .9rem; min-block-size: 3rem; padding: .5rem 1rem; border: 1px solid var(--gov-border); border-radius: .9rem; background: transparent; color: inherit; font: inherit; text-align: start; cursor: pointer; }
.mim-act:hover { background: color-mix(in oklch, currentColor 10%, transparent); }
.mim-act:focus-visible { outline: 3px solid var(--cc-gold-400); outline-offset: 2px; }
</style>
