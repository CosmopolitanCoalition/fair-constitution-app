<script setup>
/**
 * Lane start-point (S3): the start point of the first start (design screen "Start point").
 *
 * The person picks one: start new, join a box of the household, or bring back a backup.
 * Props:   modelValue  the choice to show as chosen ('new' | 'join' | 'restore'), optional
 * Emits:   done        { choice: 'new' | 'join' | 'restore' } when the person goes on
 *          update:modelValue  the choice, each time it changes
 * Keys:    arrow keys, Home and End move the choice; Enter or the button goes on.
 * Network: none. The engine mounts FindBoxStep for 'join' and RestoreStep for 'restore'.
 */
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { choiceTabIndex, onChoiceKey } from './choiceKeys.js'

const { t } = useI18n()

const props = defineProps({
    modelValue: { type: String, default: null },
})
const emit = defineEmits(['done', 'update:modelValue'])

const CHOICES = ['new', 'join', 'restore']
const chosen = ref(CHOICES.includes(props.modelValue) ? props.modelValue : null)
watch(() => props.modelValue, (v) => { if (CHOICES.includes(v)) chosen.value = v })

const items = computed(() => CHOICES.map((id) => ({
    id,
    title: t(`c_firststart.start_${id}_title`),
    desc: t(`c_firststart.start_${id}_desc`),
})))

function pick(id) {
    chosen.value = id
    emit('update:modelValue', id)
}

function go() {
    if (chosen.value) emit('done', { choice: chosen.value })
}

function onKey(e) {
    // Enter on the chosen one goes on. Enter on another one (a remote moved there) chooses it.
    if (e.key === 'Enter' && chosen.value && (e.target?.closest?.('[data-choice]')?.dataset.choice ?? chosen.value) === chosen.value) {
        e.preventDefault()
        go()
        return
    }
    onChoiceKey(e, CHOICES, chosen.value, pick)
}
</script>

<template>
    <section class="fs-step" aria-labelledby="fs-start-title">
        <p class="fs-kicker">{{ t('c_firststart.kicker') }}</p>
        <h1 id="fs-start-title" class="fs-title">{{ t('c_firststart.start_title') }}</h1>
        <div class="fs-choices" role="radiogroup" aria-labelledby="fs-start-title" @keydown="onKey">
            <button
                v-for="c in items"
                :key="c.id"
                type="button"
                role="radio"
                class="fs-choice"
                :data-choice="c.id"
                :aria-checked="chosen === c.id ? 'true' : 'false'"
                :tabindex="choiceTabIndex(c.id, CHOICES, chosen)"
                @click="pick(c.id)"
            >
                <span class="fs-choice-mark" aria-hidden="true"></span>
                <span class="fs-choice-text">
                    <span class="fs-choice-title">{{ c.title }}</span>
                    <span class="fs-choice-desc">{{ c.desc }}</span>
                </span>
            </button>
        </div>
        <div class="fs-row">
            <button data-fs-next type="button" class="fs-btn fs-btn-primary" :aria-disabled="chosen ? 'false' : 'true'" :disabled="!chosen" @click="go">
                {{ t('c_firststart.continue') }}
            </button>
        </div>
    </section>
</template>

<style scoped src="./firstStart.css"></style>
