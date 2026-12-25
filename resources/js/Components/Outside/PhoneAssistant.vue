<script setup>
/**
 * The phone assistant of one telephone number (W-0622), a part of Phone numbers on the page People
 * outside the mesh. The owner writes how it speaks, what each kind of caller may ask for, the open
 * hours, the languages and the limits of one call. It answers as the assistant of the person, or as
 * the receptionist of the organization that owns the number. No secret is here. The parent sends
 * what this part gives it.
 */
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import { listText } from '@/lib/listText.js';

const props = defineProps({
    number: { type: Object, required: true },
    busy: { type: Boolean, default: false },
});
const emit = defineEmits(['save', 'rule', 'close']);
const { t, locale } = useI18n();

const KINDS = ['unknown', 'known', 'vip'];
const ACTS = ['message', 'transfer', 'book'];
const DAYS = [0, 1, 2, 3, 4, 5, 6];
const MAX_LANGUAGES = 4;

const fill = a => ({
    enabled: !!a.enabled, greeting: a.greeting || '', instructions: a.instructions || '',
    acts: Object.fromEntries(KINDS.map(k => [k, [...(a.acts?.[k] || [])]])),
    transfer_target: a.transfer_target || '', days: [...(a.days || [])], starts: a.starts || '', ends: a.ends || '',
    languages: [...(a.languages || [])], speech: a.speech || 'turns', brain: a.brain || 'main',
    keep_words: a.keep_words !== false, max_minutes: a.max_minutes || 5,
    minute_price: a.minute_price || '', cost_limit: a.cost_limit || '',
});
const form = ref(fill(props.number.assistant || {}));
// The form takes the saved settings again when they changed or another number is open. Adding the rule changes no
// setting, so what the owner typed and did not save yet stays.
watch(() => JSON.stringify([props.number.id, { ...props.number.assistant, route: null }]), () => { form.value = fill(props.number.assistant || {}); });

const about = computed(() => props.number.assistant || {});
const transfers = computed(() => KINDS.some(k => form.value.acts[k].includes('transfer')));
const has = (kind, act) => form.value.acts[kind].includes(act);
const toggle = (kind, act) => {
    const now = form.value.acts[kind];
    form.value.acts[kind] = now.includes(act) ? now.filter(x => x !== act) : ACTS.filter(x => x === act || now.includes(x));
};
const toggleDay = d => { form.value.days = form.value.days.includes(d) ? form.value.days.filter(x => x !== d) : [...form.value.days, d].sort(); };
const toggleLanguage = code => {
    const now = form.value.languages;
    if (now.includes(code)) form.value.languages = now.filter(x => x !== code);
    else if (now.length < MAX_LANGUAGES) form.value.languages = [...now, code];
};
// The name of a language in the language of the reader. A browser with no list of names shows the code.
const languageName = code => {
    try { return new Intl.DisplayNames([locale.value], { type: 'language' }).of(code) || code; } catch { return code; }
};
const save = () => emit('save', { ...form.value, max_minutes: Number(form.value.max_minutes) || 5 });
</script>

<template>
    <section class="pha" aria-labelledby="pha-title">
        <h4 id="pha-title">{{ t('c_personal.pha_title', { number: number.number }) }}</h4>
        <p class="muted">{{ about.owner_type === 'organization' ? t('c_personal.pha_for_organization', { name: about.owner_name }) : t('c_personal.pha_for_person') }}</p>
        <p class="muted">{{ t('c_personal.pha_stranger_note') }}</p>

        <form @submit.prevent="save">
            <CheckboxField v-model="form.enabled">{{ t('c_personal.pha_enabled') }}</CheckboxField>
            <p v-if="!about.route" class="settings-notice" role="status">
                {{ t('c_personal.pha_no_rule') }}
                <Btn variant="secondary" :disabled="busy" @click="emit('rule')">{{ t('c_personal.pha_add_rule') }}</Btn>
            </p>

            <fieldset class="pha-part">
                <legend>{{ t('c_personal.pha_speaks') }}</legend>
                <Field :label="t('c_personal.pha_f_greeting')" :hint="t('c_personal.pha_greeting_hint')">
                    <template #control="{ id, describedBy }"><textarea :id="id" class="field-input" v-model="form.greeting" rows="2" maxlength="300" :aria-describedby="describedBy"></textarea></template>
                </Field>
                <Field :label="t('c_personal.pha_f_instructions')" :hint="t('c_personal.pha_instructions_hint')">
                    <template #control="{ id, describedBy }"><textarea :id="id" class="field-input" v-model="form.instructions" rows="6" maxlength="4000" :aria-describedby="describedBy"></textarea></template>
                </Field>
                <Field :label="t('c_personal.pha_f_brain')" :hint="t('c_personal.pha_brain_hint')">
                    <template #control="{ id, describedBy }">
                        <select :id="id" class="select" v-model="form.brain" :aria-describedby="describedBy">
                            <option value="main">{{ t('c_personal.pha_brain_main') }}</option>
                            <option value="local">{{ t('c_personal.pha_brain_local') }}</option>
                        </select>
                    </template>
                </Field>
                <p class="muted"><a href="/assistant-keys">{{ t('c_personal.pha_goto_model') }}</a></p>
            </fieldset>

            <fieldset class="pha-part">
                <legend>{{ t('c_personal.pha_callers') }}</legend>
                <p class="muted">{{ t('c_personal.pha_callers_note') }}</p>
                <fieldset v-for="k in KINDS" :key="k" class="cluster">
                    <legend>{{ t(`c_personal.pha_kind_${k}`) }}</legend>
                    <CheckboxField v-for="a in ACTS" :key="a" :model-value="has(k, a)" @update:model-value="toggle(k, a)">{{ t(`c_personal.pha_act_${a}`) }}</CheckboxField>
                </fieldset>
                <Field v-if="transfers" :label="t('c_personal.pha_f_transfer')" :hint="t('c_personal.pha_transfer_hint')">
                    <template #control="{ id, describedBy }"><input :id="id" class="field-input" v-model="form.transfer_target" type="text" required maxlength="255" autocomplete="off" autocapitalize="none" spellcheck="false" placeholder="+15555550100" :aria-describedby="describedBy"></template>
                </Field>
                <p class="muted">{{ t('c_personal.pha_book_note') }} <a href="/workspace/receptionist">{{ t('c_personal.pha_goto_booking') }}</a></p>
            </fieldset>

            <fieldset class="pha-part">
                <legend>{{ t('c_personal.pha_hours') }}</legend>
                <p class="muted">{{ t('c_personal.pha_hours_note') }}</p>
                <fieldset class="cluster">
                    <legend>{{ t('c_personal.twl_f_days') }}</legend>
                    <CheckboxField v-for="d in DAYS" :key="d" :model-value="form.days.includes(d)" @update:model-value="toggleDay(d)">{{ t(`c_personal.twl_day_${d}`) }}</CheckboxField>
                </fieldset>
                <div class="cluster">
                    <Field :label="t('c_personal.twl_f_starts')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.starts" type="time"></template>
                    </Field>
                    <Field :label="t('c_personal.twl_f_ends')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.ends" type="time"></template>
                    </Field>
                </div>
            </fieldset>

            <fieldset class="pha-part">
                <legend>{{ t('c_personal.pha_languages') }}</legend>
                <p class="muted">{{ t('c_personal.pha_languages_note') }}</p>
                <div class="cluster">
                    <CheckboxField v-for="code in about.language_choices || []" :key="code" :model-value="form.languages.includes(code)"
                        :disabled="!form.languages.includes(code) && form.languages.length >= MAX_LANGUAGES" @update:model-value="toggleLanguage(code)">
                        <span :lang="code">{{ languageName(code) }}</span>
                    </CheckboxField>
                </div>
                <p v-if="form.languages.length" class="muted">{{ t('c_personal.pha_languages_order', { list: listText(form.languages.map(languageName)) }) }}</p>
            </fieldset>

            <fieldset class="pha-part">
                <legend>{{ t('c_personal.pha_speech') }}</legend>
                <label class="checkbox"><input type="radio" name="pha-speech" value="turns" v-model="form.speech"><span>{{ t('c_personal.pha_speech_turns') }}</span></label>
                <label class="checkbox"><input type="radio" name="pha-speech" value="stream" v-model="form.speech" :disabled="!about.stream_ready"><span>{{ t('c_personal.pha_speech_stream') }}</span></label>
                <p v-if="!about.stream_ready" class="muted">{{ t('c_personal.pha_speech_no_stream') }}</p>
                <CheckboxField v-model="form.keep_words">{{ t('c_personal.pha_keep_words') }}</CheckboxField>
                <p class="muted">{{ t('c_personal.pha_keep_words_note') }}</p>
            </fieldset>

            <fieldset class="pha-part">
                <legend>{{ t('c_personal.pha_limits') }}</legend>
                <p class="muted">{{ t('c_personal.pha_limits_note') }}</p>
                <div class="cluster">
                    <Field :label="t('c_personal.pha_f_minutes')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model.number="form.max_minutes" type="number" min="1" max="30" required></template>
                    </Field>
                    <Field :label="t('c_personal.pha_f_minute_price')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.minute_price" type="text" inputmode="decimal" maxlength="12" autocomplete="off" placeholder="0.02"></template>
                    </Field>
                    <Field :label="t('c_personal.pha_f_cost_limit')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.cost_limit" type="text" inputmode="decimal" maxlength="12" autocomplete="off" placeholder="0.50"></template>
                    </Field>
                </div>
            </fieldset>

            <div class="cluster">
                <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.pha_save') }}</Btn>
                <Btn variant="ghost" @click="emit('close')">{{ t('c_personal.twl_cancel') }}</Btn>
            </div>
        </form>
    </section>
</template>

<style scoped>
.pha { margin-block-start: 1rem; }
.pha-part { margin-block-start: 1rem; padding-inline: 0; border: 0; min-inline-size: 0; }
.pha-part > legend { font-weight: 600; padding-inline: 0; }
</style>
