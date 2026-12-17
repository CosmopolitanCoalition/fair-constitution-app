<script setup>
/*
 * W-0773 - the one account form: name, email, password twice and time zone.
 * Person step P2 of the setup flow. The first-run account page and /register use it.
 *
 *   <AccountFields v-model="account" :errors="errors" />
 *
 * The model is one object: { name, email, password, password_confirmation, timezone }.
 * An empty time zone starts from the guess of the browser. That guess is an input default, not a fact.
 *
 * Lane people (W-0778): emailKnown shows a plain notice under the email with a sign-in link. The
 * page sets it only after the form came back saying the email is taken, so it tells nothing more.
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import Field from '@/Components/Ui/Field.vue'

const props = defineProps({
    modelValue: { type: Object, required: true },
    errors: { type: Object, default: () => ({}) },
    // The label and the hint of the name field, when a page words them its own way.
    nameLabel: { type: String, default: null },
    nameHint: { type: String, default: null },
    // Lane people (W-0778): true when the email already has an account on this box.
    emailKnown: { type: Boolean, default: false },
    signInHref: { type: String, default: '/login' },
})
const emit = defineEmits(['update:modelValue'])
const { t } = useI18n()

const guessedZone = (() => {
    try {
        return Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC'
    } catch {
        return 'UTC'
    }
})()
const zones = (() => {
    try {
        return Intl.supportedValuesOf('timeZone')
    } catch {
        return []
    }
})()

if (!props.modelValue.timezone) {
    emit('update:modelValue', { ...props.modelValue, timezone: guessedZone })
}

const zoneList = computed(() => {
    const current = props.modelValue.timezone || guessedZone
    return zones.includes(current) ? zones : [current, ...zones]
})

function set(key, value) {
    emit('update:modelValue', { ...props.modelValue, [key]: value })
}

// A server answer gives a list of messages for each field. The first one is shown.
const err = (key) => {
    const value = props.errors?.[key]
    return Array.isArray(value) ? (value[0] ?? null) : (value || null)
}
</script>

<template>
    <div class="space-y-4">
        <Field :label="nameLabel || t('c_personal.fno_owner_name')" :hint="nameHint" :error="err('name')" required>
            <template #control="{ id, invalid, describedBy }">
                <input :id="id" :value="modelValue.name" type="text" name="name" required maxlength="255" autocomplete="name"
                    class="field-input text-lg py-3" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"
                    @input="set('name', $event.target.value)" />
            </template>
        </Field>
        <Field :label="t('c_personal.fno_owner_email')" :error="err('email')" required>
            <template #control="{ id, invalid, describedBy }">
                <input :id="id" :value="modelValue.email" type="email" name="email" required maxlength="255" autocomplete="email"
                    class="field-input text-lg py-3" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"
                    @input="set('email', $event.target.value)" />
            </template>
        </Field>
        <p v-if="emailKnown" role="status" class="settings-notice">
            {{ t('c_setuppeople.reg_taken') }}
            <a :href="signInHref" class="prose-link">{{ t('c_setuppeople.reg_taken_sign_in') }}</a>
        </p>
        <Field :label="t('c_personal.fno_owner_password')" :hint="t('c_personal.fno_owner_note')" :error="err('password')" required>
            <template #control="{ id, invalid, describedBy }">
                <input :id="id" :value="modelValue.password" type="password" name="password" required minlength="8" autocomplete="new-password"
                    class="field-input text-lg py-3" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"
                    @input="set('password', $event.target.value)" />
            </template>
        </Field>
        <Field :label="t('c_personal.fno_owner_password_again')" :error="err('password_confirmation')" required>
            <template #control="{ id, invalid, describedBy }">
                <input :id="id" :value="modelValue.password_confirmation" type="password" name="password_confirmation" required minlength="8"
                    autocomplete="new-password" class="field-input text-lg py-3" :aria-invalid="invalid ? 'true' : undefined"
                    :aria-describedby="describedBy" @input="set('password_confirmation', $event.target.value)" />
            </template>
        </Field>
        <Field :label="t('c_personal.fno_profile_zone')" :error="err('timezone')" required>
            <template #control="{ id, invalid, describedBy }">
                <select v-if="zoneList.length > 1" :id="id" :value="modelValue.timezone || guessedZone" name="timezone"
                    class="select text-lg py-3" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"
                    @change="set('timezone', $event.target.value)">
                    <option v-for="z in zoneList" :key="z" :value="z">{{ z }}</option>
                </select>
                <input v-else :id="id" :value="modelValue.timezone || guessedZone" type="text" name="timezone" required
                    class="field-input text-lg py-3" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"
                    @input="set('timezone', $event.target.value)" />
            </template>
        </Field>
    </div>
</template>
