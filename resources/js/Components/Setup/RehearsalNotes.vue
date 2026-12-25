<script setup>
/*
 * Setup flow wave V1 (W-0769, design R7): the Notes drawer of the setup rehearsal.
 *
 * Per step a verdict (good, change, broken, question) and a text box. 'Copy feedback' builds one
 * text block, one line per note (step id, title, variant, layout, state shown, verdict, note),
 * copies it and also shows it for a hand copy. The notes live in the browser only
 * (lib/setupRehearsal.js). scripts/setup/apply_setup_feedback.py files a pasted block by step.
 */
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { VERDICTS, clearNotes, feedbackBlock, getNotes, noteKey, setNote } from '@/lib/setupRehearsal'

const { t } = useI18n()

const props = defineProps({
    step: { type: String, required: true },
    title: { type: String, default: '' },
    variant: { type: String, default: 'owner_full' },
    device: { type: String, default: null },
    state: { type: String, default: null },
})

const emit = defineEmits(['close', 'changed'])

const notes = ref(getNotes())
const verdict = ref('')
const text = ref('')
const block = ref('')
const message = ref('')

const key = computed(() => noteKey(props.step, props.variant, props.device))

function load() {
    const note = notes.value[key.value]
    verdict.value = note?.verdict ?? ''
    text.value = note?.text ?? ''
    message.value = ''
}
watch(key, load, { immediate: true })

function save() {
    notes.value = setNote({
        step: props.step,
        title: props.title,
        variant: props.variant,
        device: props.device,
        state: props.state,
        verdict: verdict.value || null,
        text: text.value,
    })
    message.value = t('c_rehearsal.nt_saved')
    emit('changed', Object.keys(notes.value).length)
}

async function copy() {
    block.value = feedbackBlock(notes.value)
    try {
        await navigator.clipboard.writeText(block.value)
        message.value = t('c_rehearsal.nt_copied')
    } catch {
        message.value = t('c_rehearsal.nt_copy_failed')
    }
}

function clear() {
    if (clearNotes(undefined, () => window.confirm(t('c_rehearsal.nt_clear_ask')))) {
        notes.value = {}
        block.value = ''
        load()
        emit('changed', 0)
    }
}
</script>

<template>
    <aside class="w-full rounded border border-gov-border-strong bg-gov-surface p-3 text-sm text-gov-fg" :aria-label="t('c_rehearsal.nt_title')">
        <div class="mb-2 flex items-center justify-between">
            <h2 class="font-semibold">{{ t('c_rehearsal.nt_title') }} <span class="text-gov-fg-muted">{{ step }}</span></h2>
            <button type="button" class="rounded border border-gov-border-strong px-2 py-1" @click="emit('close')">{{ t('c_rehearsal.nt_close') }}</button>
        </div>

        <fieldset class="mb-2">
            <legend class="mb-1">{{ t('c_rehearsal.nt_verdict') }}</legend>
            <label v-for="v in VERDICTS" :key="v" class="me-3 inline-flex items-center gap-1">
                <input v-model="verdict" type="radio" name="srh-verdict" :value="v" />
                <span>{{ t('c_rehearsal.vd_' + v) }}</span>
            </label>
        </fieldset>

        <label class="mb-2 block">
            <span class="mb-1 block">{{ t('c_rehearsal.nt_text') }}</span>
            <textarea v-model="text" rows="3" class="w-full rounded border border-gov-border-strong bg-gov-surface-2 p-2 text-gov-fg"></textarea>
        </label>

        <div class="flex flex-wrap gap-2">
            <button type="button" class="rounded border border-emerald-500 px-2 py-1 text-[var(--status-success-fg)]" @click="save">{{ t('c_rehearsal.nt_save') }}</button>
            <button type="button" class="rounded border border-gov-border-strong px-2 py-1" @click="copy">{{ t('c_rehearsal.nt_copy') }}</button>
            <button type="button" class="rounded border border-red-500 px-2 py-1 text-[var(--status-danger-fg)]" @click="clear">{{ t('c_rehearsal.nt_clear') }}</button>
        </div>

        <p v-if="message" class="mt-2 text-[var(--status-warning-fg)]" role="status">{{ message }}</p>
        <p v-if="!Object.keys(notes).length" class="mt-2 text-gov-fg-muted">{{ t('c_rehearsal.nt_none') }}</p>

        <label v-if="block" class="mt-2 block">
            <span class="mb-1 block">{{ t('c_rehearsal.nt_block') }}</span>
            <textarea :value="block" readonly rows="6" class="w-full rounded border border-gov-border-strong bg-gov-surface-2 p-2 text-gov-fg font-mono text-xs"></textarea>
        </label>
    </aside>
</template>
