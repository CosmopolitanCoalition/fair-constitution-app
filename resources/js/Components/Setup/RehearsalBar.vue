<script setup>
/*
 * Setup flow wave V1 (W-0767, design R1, R3, R4, R5): the fixed bar of the setup rehearsal.
 *
 * It holds the step picker by stage, Back and Next, the variant picker, the layout picker, the
 * switches (secure address, model key, internet), the clock speed and state, Notes with a count,
 * Reset and Exit. It sticks to the top from 64rem on; on a smaller screen its rows would cover the
 * step, so there it scrolls away with the page. Every choice is in the address: a change emits 'go' with the new choices and
 * the page visits the new address. The bar saves nothing.
 */
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { rehearsalUrl } from '@/lib/setupRehearsal'

const { t } = useI18n()

const props = defineProps({
    rehearsal: { type: Object, required: true },
    choices: { type: Object, required: true },
    noteCount: { type: Number, default: 0 },
    notesOpen: { type: Boolean, default: false },
})

const emit = defineEmits(['go', 'reset', 'toggle-notes'])

const pickerOpen = ref(false)

const current = computed(() => (props.rehearsal.rows ?? []).find((s) => s.id === props.rehearsal.step) ?? null)

const stages = computed(() => {
    const out = []
    for (const stage of props.rehearsal.stages ?? []) {
        const steps = (props.rehearsal.rows ?? []).filter((s) => s.stage === stage)
        if (steps.length) out.push({ stage, steps })
    }
    return out
})

function stepHref(id) {
    return rehearsalUrl(id, { ...props.choices, view: null })
}

function change(key, value) {
    emit('go', { [key]: value })
}

function toggle(key, event) {
    emit('go', { [key]: event.target.checked ? '1' : '0' })
}
</script>

<template>
    <div
        class="srh-bar w-full border-b border-amber-500/40 bg-gov-surface-2/95 px-3 py-2 text-sm text-gov-fg lg:sticky lg:top-0 lg:z-30"
        role="region"
        :aria-label="t('c_rehearsal.bar_label')"
    >
        <div class="flex flex-wrap items-center gap-2">
            <p class="font-semibold text-status-warning" role="status">{{ t('c_rehearsal.bar_note') }}</p>

            <button type="button" class="rounded border border-gov-border-strong px-2 py-1" :aria-expanded="pickerOpen" @click="pickerOpen = !pickerOpen">
                {{ t('c_rehearsal.bar_steps') }}
                <span v-if="rehearsal.step" class="ms-1 text-gov-fg-muted">{{ t('c_rehearsal.bar_step', { id: rehearsal.step }) }}</span>
            </button>

            <Link v-if="rehearsal.back_url" :href="rehearsal.back_url" class="rounded border border-gov-border-strong px-2 py-1">{{ t('c_rehearsal.bar_back') }}</Link>
            <Link v-if="rehearsal.next_url" :href="rehearsal.next_url" class="rounded border border-emerald-500 px-2 py-1 text-[var(--status-success-fg)]">{{ t('c_rehearsal.bar_next') }}</Link>

            <button
                v-if="rehearsal.view === 'all'"
                type="button"
                class="rounded border border-gov-border-strong px-2 py-1"
                @click="change('view', null)"
            >{{ t('c_rehearsal.bar_one') }}</button>
            <button v-else type="button" class="rounded border border-gov-border-strong px-2 py-1" @click="change('view', 'all')">{{ t('c_rehearsal.bar_all') }}</button>

            <label class="flex items-center gap-1">
                <span>{{ t('c_rehearsal.bar_variant') }}</span>
                <select class="max-w-full rounded border border-gov-border-strong bg-gov-surface-2 px-1 py-1 text-gov-fg" :value="rehearsal.variant" @change="change('variant', $event.target.value)">
                    <option v-for="v in rehearsal.variants" :key="v" :value="v">{{ t('c_rehearsal.var_' + v) }}</option>
                </select>
            </label>

            <label class="flex items-center gap-1">
                <span>{{ t('c_rehearsal.bar_layout') }}</span>
                <select class="max-w-full rounded border border-gov-border-strong bg-gov-surface-2 px-1 py-1 text-gov-fg" :value="rehearsal.device ?? ''" @change="change('device', $event.target.value || null)">
                    <option value="">{{ t('c_rehearsal.dev_any') }}</option>
                    <option v-for="d in rehearsal.devices" :key="d" :value="d">{{ t('c_rehearsal.dev_' + d) }}</option>
                </select>
            </label>

            <label class="flex items-center gap-1">
                <input type="checkbox" :checked="rehearsal.secure" @change="toggle('secure', $event)" />
                <span>{{ t('c_rehearsal.bar_secure') }}</span>
            </label>
            <label class="flex items-center gap-1">
                <input type="checkbox" :checked="rehearsal.model_key" @change="toggle('model', $event)" />
                <span>{{ t('c_rehearsal.bar_model') }}</span>
            </label>
            <label class="flex items-center gap-1">
                <input type="checkbox" :checked="rehearsal.online" @change="toggle('online', $event)" />
                <span>{{ t('c_rehearsal.bar_online') }}</span>
            </label>

            <label class="flex items-center gap-1">
                <span>{{ t('c_rehearsal.bar_speed') }}</span>
                <select class="max-w-full rounded border border-gov-border-strong bg-gov-surface-2 px-1 py-1 text-gov-fg" :value="String(rehearsal.speed)" @change="change('speed', $event.target.value)">
                    <option v-for="s in rehearsal.speeds" :key="s" :value="String(s)">{{ t('c_rehearsal.speed_' + s) }}</option>
                </select>
            </label>

            <label class="flex items-center gap-1">
                <span>{{ t('c_rehearsal.bar_state') }}</span>
                <select class="max-w-full rounded border border-gov-border-strong bg-gov-surface-2 px-1 py-1 text-gov-fg" :value="rehearsal.state ?? ''" @change="change('state', $event.target.value || null)">
                    <option value="">{{ t('c_rehearsal.st_none') }}</option>
                    <option v-for="s in rehearsal.states" :key="s" :value="s">{{ t('c_rehearsal.st_' + s) }}</option>
                </select>
            </label>

            <label class="flex items-center gap-1">
                <input type="checkbox" :checked="rehearsal.freeze" @change="change('freeze', $event.target.checked ? '1' : null)" />
                <span>{{ t('c_rehearsal.bar_freeze') }}</span>
            </label>

            <button type="button" class="rounded border border-gov-border-strong px-2 py-1" :aria-expanded="notesOpen" @click="emit('toggle-notes')">
                {{ t('c_rehearsal.bar_notes', { n: noteCount }) }}
            </button>
            <button type="button" class="rounded border border-gov-border-strong px-2 py-1" @click="emit('reset')">{{ t('c_rehearsal.bar_reset') }}</button>
            <Link :href="rehearsal.exit_url" class="rounded border border-amber-500 px-2 py-1 text-[var(--status-warning-fg)]">{{ t('c_personal.srh_exit') }}</Link>
        </div>

        <p v-if="current && !current.visible" class="mt-1 text-[var(--status-warning-fg)]">
            {{ t('c_rehearsal.step_hidden', { reason: t('c_rehearsal.rsn_' + current.reason) }) }}
        </p>

        <nav v-if="pickerOpen" class="mt-2 max-h-[60vh] overflow-y-auto rounded border border-gov-border-strong bg-gov-surface p-2" :aria-label="t('c_rehearsal.bar_steps')">
            <div v-for="group in stages" :key="group.stage" class="mb-2">
                <h2 class="font-semibold text-gov-fg-strong">{{ t('c_setupflow.stage_' + group.stage) }}</h2>
                <ul class="ms-2">
                    <li v-for="s in group.steps" :key="s.id" :class="s.visible ? '' : 'opacity-50'">
                        <Link :href="stepHref(s.id)" :aria-current="s.id === rehearsal.step ? 'step' : undefined" :class="s.id === rehearsal.step ? 'font-semibold text-status-success' : 'text-gov-fg'">
                            {{ s.id }} {{ t('c_setupflow.' + s.id.replace('.', '_') + '_title') }}
                        </Link>
                        <span v-if="!s.visible" class="ms-2 text-xs text-gov-fg-muted">{{ t('c_rehearsal.rsn_' + s.reason) }}</span>
                    </li>
                </ul>
            </div>
        </nav>
    </div>
</template>
