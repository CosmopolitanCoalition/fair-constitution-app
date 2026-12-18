<script setup>
/* Lane assistant-modes (W-0733): the mode of this display. It shows the mode's name, opens a list
   to pick another mode by touch, and takes Alt and a digit from a keyboard or a remote. A change made
   by voice arrives through the overlay poll and is applied here once. Dictated words are typed into
   the field that has the focus. */
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { router, usePage } from '@inertiajs/vue3';
import { csrfFetch } from '@/lib/csrf';
import { modeForKey, pageFor, takeChange, typeIntoFocus } from '@/lib/assistantModes';

const props = defineProps({ mode: { type: Object, default: null } });
const { t } = useI18n();
const page = usePage();
const open = ref(false), busy = ref(false), error = ref(''), kept = ref('');
let lastTouch = 0;

function apply(m) {
    if (!m) return;
    for (const item of m.typed || []) {
        if (!typeIntoFocus(item.text)) kept.value = (kept.value ? kept.value + ' ' : '') + item.text;
    }
    if (takeChange(m)) {
        const to = pageFor(m, page.url);
        if (to) router.visit(to);
    }
}
watch(() => props.mode, apply, { immediate: true });

async function choose(key, by = 'touch') {
    if (busy.value || !key) return;
    busy.value = true; error.value = '';
    try {
        const r = await csrfFetch('/display/mode', { method: 'PUT', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ mode: key, by }) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.amd_failed'));
        open.value = false;
        apply(j.mode);
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
/* A touch or a key on the display starts the idle time again. Once a minute at most. */
function used() {
    if (!props.mode || Date.now() - lastTouch < 60000) return;
    lastTouch = Date.now();
    csrfFetch('/display/mode/touch', { method: 'POST' }).catch(() => {});
}
function onKey(e) {
    used();
    const key = modeForKey(e, props.mode);
    if (key) { e.preventDefault(); choose(key, 'key'); }
}
onMounted(() => { window.addEventListener('keydown', onKey); window.addEventListener('pointerdown', used); });
onBeforeUnmount(() => { window.removeEventListener('keydown', onKey); window.removeEventListener('pointerdown', used); });
</script>

<template>
    <Teleport defer to="#frame-mode-slot">
    <div v-if="mode" class="amd" :class="{ dict: mode.dictation }">
        <button type="button" class="amd-chip" :aria-expanded="open" :aria-label="t('c_personal.amd_chip_label', { name: mode.name })" @click="open = !open">
            {{ mode.dictation ? t('c_personal.amd_dictating') : mode.name }}
        </button>
        <ul v-if="open" class="amd-list" :aria-label="t('c_personal.amd_pick')">
            <li v-for="(m, i) in mode.modes" :key="m.key">
                <button type="button" :disabled="busy" :aria-current="m.key === mode.key ? 'true' : null" @click="choose(m.key)">
                    <span v-if="i < 9" class="amd-n">{{ i + 1 }}</span> {{ m.name }}
                </button>
            </li>
        </ul>
        <p v-if="error" class="amd-err" role="alert">{{ error }}</p>
        <p v-if="kept" class="amd-kept" role="status">
            {{ t('c_personal.amd_no_field') }} <span>{{ kept }}</span>
            <button type="button" @click="kept = ''">{{ t('c_personal.amd_clear') }}</button>
        </p>
    </div>
    </Teleport>
</template>

<style scoped>
.amd { display: flex; flex-direction: column; align-items: stretch; gap: 0.4rem; margin-block: 0.25rem; }
.amd-chip { inline-size: 100%; text-align: start; }
.amd button { min-height: 2.6rem; padding: 0.3rem 0.9rem; border-radius: 0.75rem; border: 1px solid var(--gov-border, currentColor); background: var(--gov-surface, Canvas); color: var(--gov-fg, CanvasText); font: inherit; cursor: pointer; }
.amd button:focus-visible { outline: 3px solid var(--gov-focus, Highlight); outline-offset: 2px; }
.amd.dict .amd-chip { outline: 2px dashed var(--gov-focus, Highlight); outline-offset: 2px; }
.amd-list { list-style: none; margin: 0; padding: 0.4rem; display: flex; flex-direction: column; gap: 0.3rem; background: var(--gov-surface, Canvas); border: 1px solid var(--gov-border-strong, currentColor); border-radius: 0.75rem; }
.amd-list button { width: 100%; text-align: start; }
.amd-list button[aria-current='true'] { font-weight: 700; }
.amd-n { display: inline-block; min-width: 1.2rem; opacity: 0.7; }
.amd-err, .amd-kept { margin: 0; padding: 0.4rem 0.7rem; border-radius: 0.6rem; background: var(--gov-surface, Canvas); border: 1px solid var(--gov-border, currentColor); white-space: pre-wrap; overflow-wrap: anywhere; }
.amd-err { color: var(--gov-danger); }
</style>
