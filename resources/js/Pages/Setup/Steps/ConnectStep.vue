<script setup>
/* Setup flow wave V2, lane connect (W-0781): the parts of stages 5 to 7 that have no page of their own.
 *   screen        S5.2a  the display PIN of the person; the household head answers 'May screen guests use this screen?'
 *   defaults      S6.1   the defaults the box uses for this person now, read live; the theme; for the owner, who may make an account
 *   box_defaults  S6.2   the daily release check and a second place for backups (owner)
 *   routine       S7.5   a morning brief at a time, and the daily digest
 * PROP CONTRACT (useSetupSubmit): all data arrives through props with `setup`; every save goes through useSetupSubmit. */
import { computed, reactive } from 'vue';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';
import { useSetupSubmit } from '@/composables/useSetupSubmit';

const props = defineProps({
    part: { type: String, required: true },
    setup: { type: Object, default: null },
    // screen
    has_pin: { type: Boolean, default: false }, household_size: { type: Number, default: 1 }, ask_guests: { type: Boolean, default: false }, screen_guests: { type: Boolean, default: true },
    // defaults
    rows: { type: Array, default: () => [] }, is_owner: { type: Boolean, default: false }, registration: { type: Object, default: null }, themes: { type: Array, default: () => [] },
    // box defaults
    daily_check: { type: Boolean, default: false }, updates_ready: { type: Boolean, default: true }, backup_kind: { type: String, default: 'none' },
    backup_destination: { type: String, default: null }, backup_ready: { type: Boolean, default: true }, backup_kinds: { type: Array, default: () => [] },
    // routine
    time: { type: String, default: '07:30' }, has_brief: { type: Boolean, default: false }, digest_times: { type: Array, default: () => [] },
});
const { t } = useI18n();
const w = (k, args) => t(`c_setupconnect.${k}`, args || {});
const { busy, error, errors, send } = useSetupSubmit(() => props.setup, t);

const title = computed(() => ({ screen: w('screen_t'), defaults: w('defaults_t'), box_defaults: w('box_t'), routine: w('routine_t') })[props.part] || '');

/* screen */
const screen = reactive({ pin: '', password: '', screen_guests: props.screen_guests });
const saveScreen = () => {
    const body = {};
    if (screen.pin) { body.pin = screen.pin; body.password = screen.password; }
    if (props.ask_guests) body.screen_guests = !!screen.screen_guests;
    return send(body);
};

/* defaults: one sentence per row, from the value the box reads now. */
const choice = reactive({ theme: (props.rows.find(r => r.id === 'theme') || {}).value || '', registration_mode: props.registration?.mode || '' });
/* The schedule words of the box ('hourly', 'daily', 'dailyAt 02:40') in plain words. */
function when(v) {
    if (!v) return w('def_unknown_short');
    if (v === 'hourly') return w('def_backup_hourly');
    if (v === 'daily') return w('def_backup_daily');
    const at = /^dailyAt (\d{1,2}:\d{2})$/.exec(v);
    return at ? w('def_backup_daily_at', { time: at[1] }) : v;
}
function line(r) {
    if (r.kind === 'rule') return w(`def_${r.id}`);
    if (r.kind === 'not_built') return `${w(`def_${r.id}`)} ${w('defaults_not_built')}`;
    const v = r.value;
    if (v === null || v === undefined) return w('def_unknown');
    switch (r.id) {
        case 'profile_findable': case 'memory': case 'previews': case 'second_factor':
            return w(`def_${r.id}_${v ? 'on' : 'off'}`);
        case 'quiet_hours': return v === false ? w('def_quiet_hours_off') : w('def_quiet_hours_on', { value: v });
        case 'digests': return v ? w('def_digests', { value: v }) : w('def_digests_none');
        case 'theme': return v === 'device' ? w('def_theme_device') : w('def_theme', { value: w(`theme_${v}`) });
        case 'backups': return w('def_backups', { people: when(v.people), files: when(v.files) });
        case 'registration': return w('def_registration', { value: w(`reg_${v}`) });
        default: return w(`def_${r.id}`, { value: v });
    }
}
const saveDefaults = () => send({
    theme: choice.theme || null,
    // The mode is sent only when the owner changed it. An untouched control leaves the settings file in charge.
    ...(props.is_owner && choice.registration_mode && choice.registration_mode !== (props.registration?.mode || '') ? { registration_mode: choice.registration_mode } : {}),
});

/* box defaults */
const box = reactive({ daily_check: props.daily_check, backup_kind: props.backup_kind, destination: props.backup_destination || '', endpoint: '', access_key: '', secret: '' });
const saveBox = () => {
    const body = { daily_check: !!box.daily_check, backup_kind: box.backup_kind };
    if (box.backup_kind !== 'none') body.destination = box.destination;
    if (box.backup_kind === 's3') Object.assign(body, { endpoint: box.endpoint, access_key: box.access_key, secret: box.secret || null });
    if (box.backup_kind === 'rsync' && box.secret) body.secret = box.secret;
    return send(body);
};

/* routine */
const routine = reactive({ brief: true, time: props.time, digest: false });
const saveRoutine = () => send({ brief: !!routine.brief, time: routine.brief || routine.digest ? routine.time : null, digest: !!routine.digest });
const skip = () => send(props.part === 'routine' ? { brief: false } : {});
</script>

<template>
    <PageScaffold :title="title">
        <p v-if="setup?.mode === 'rehearsal'" class="muted" role="note">{{ w('rehearsal_note') }}</p>

        <!-- S5.2a: a shared screen. -->
        <form v-if="part === 'screen'" class="app-setting-card stack" @submit.prevent="saveScreen">
            <p v-if="has_pin" class="muted">{{ w('screen_has_pin') }}</p>
            <Field :label="w('screen_pin')" :hint="w('screen_pin_hint')" :error="errors.pin?.[0]">
                <template #control="{ id, describedBy }"><input :id="id" v-model="screen.pin" :aria-describedby="describedBy" class="field-input" inputmode="numeric" maxlength="8" autocomplete="off"></template>
            </Field>
            <Field v-if="screen.pin" :label="w('screen_password')" :hint="w('screen_password_hint')" :error="errors.password?.[0]">
                <template #control="{ id, describedBy }"><input :id="id" v-model="screen.password" :aria-describedby="describedBy" class="field-input" type="password" autocomplete="current-password" required></template>
            </Field>
            <template v-if="ask_guests">
                <h2>{{ w('screen_guests_ask') }}</h2>
                <RadioGroup v-model="screen.screen_guests" name="screen-guests" :label="w('screen_guests_ask')" :options="[{ value: true, label: w('screen_guests_yes') }, { value: false, label: w('screen_guests_no') }]" />
                <p class="muted">{{ w('screen_guests_note') }}</p>
            </template>
            <div class="cluster">
                <a v-if="setup?.back_url" class="btn btn--secondary" :href="setup.back_url">{{ w('back') }}</a>
                <Btn variant="secondary" :disabled="busy" @click="skip">{{ w('skip') }}</Btn>
                <Btn type="submit" variant="primary" :disabled="busy">{{ w('continue') }}</Btn>
            </div>
        </form>

        <!-- S6.1: your defaults, read from what the box uses now. -->
        <form v-if="part === 'defaults'" class="app-setting-card stack" @submit.prevent="saveDefaults">
            <p>{{ w('defaults_b') }}</p>
            <ul class="cnx-rows">
                <li v-for="r in rows" :key="r.id">
                    {{ line(r) }}
                    <a v-if="r.href && r.id !== 'registration'" :href="r.href">{{ w('defaults_change') }}</a>
                </li>
            </ul>
            <Field v-if="themes.length" :label="w('theme_pick')">
                <template #control="{ id }"><select :id="id" v-model="choice.theme" class="select">
                        <option v-for="th in themes" :key="th" :value="th">{{ w(`theme_${th}`) }}</option>
                    </select></template>
            </Field>
            <template v-if="is_owner && registration">
                <h2>{{ w('reg_t') }}</h2>
                <RadioGroup v-model="choice.registration_mode" name="registration-mode" :label="w('reg_t')" :options="registration.modes.map(m => ({ value: m, label: w(`reg_${m}`) }))" />
                <p v-if="registration.source === 'file'" class="muted">{{ w('reg_source_file') }}</p>
                <p class="muted">{{ w('reg_guest_note') }}</p>
            </template>
            <div class="cluster">
                <a v-if="setup?.back_url" class="btn btn--secondary" :href="setup.back_url">{{ w('back') }}</a>
                <Btn type="submit" variant="primary" :disabled="busy">{{ w('continue') }}</Btn>
            </div>
        </form>

        <!-- S6.2: box defaults, for the owner. -->
        <form v-if="part === 'box_defaults'" class="app-setting-card stack" @submit.prevent="saveBox">
            <p v-if="!updates_ready || !backup_ready" class="settings-notice">{{ w('box_not_ready') }}</p>
            <CheckboxField v-model="box.daily_check">{{ w('box_daily') }}</CheckboxField>
            <p class="muted">{{ w('box_daily_note') }}</p>
            <h2>{{ w('box_backup_t') }}</h2>
            <RadioGroup v-model="box.backup_kind" name="backup-kind" :label="w('box_backup_t')" :options="backup_kinds.map(k => ({ value: k, label: w(`box_backup_${k}`) }))" />
            <template v-if="box.backup_kind !== 'none'">
                <Field :label="w('box_backup_dest')" :hint="w(`box_backup_dest_hint_${box.backup_kind}`)" :error="errors.destination?.[0]">
                    <template #control="{ id, describedBy }"><input :id="id" v-model="box.destination" :aria-describedby="describedBy" class="field-input" maxlength="300" autocomplete="off" spellcheck="false"></template>
                </Field>
                <template v-if="box.backup_kind === 's3'">
                    <Field :label="w('box_backup_endpoint')" :error="errors.endpoint?.[0]">
                        <template #control="{ id }"><input :id="id" v-model="box.endpoint" class="field-input" maxlength="300" autocomplete="off" spellcheck="false"></template>
                    </Field>
                    <Field :label="w('box_backup_access_key')" :error="errors.access_key?.[0]">
                        <template #control="{ id }"><input :id="id" v-model="box.access_key" class="field-input" maxlength="300" autocomplete="off" spellcheck="false" data-1p-ignore data-lpignore="true"></template>
                    </Field>
                </template>
                <Field v-if="box.backup_kind !== 'folder'" :label="box.backup_kind === 's3' ? w('box_backup_secret') : w('box_backup_ssh_key')" :error="errors.secret?.[0]">
                    <template #control="{ id }"><textarea :id="id" v-model="box.secret" class="field-input settings-secret" rows="3" maxlength="8000" autocomplete="off" spellcheck="false" data-1p-ignore data-lpignore="true"></textarea></template>
                </Field>
            </template>
            <div class="cluster">
                <a v-if="setup?.back_url" class="btn btn--secondary" :href="setup.back_url">{{ w('back') }}</a>
                <Btn type="submit" variant="primary" :disabled="busy">{{ w('continue') }}</Btn>
            </div>
        </form>

        <!-- S7.5: a first routine. -->
        <form v-if="part === 'routine'" class="app-setting-card stack" @submit.prevent="saveRoutine">
            <h2>{{ w('routine_ask') }}</h2>
            <p v-if="has_brief" class="muted">{{ w('routine_has') }}</p>
            <CheckboxField v-model="routine.brief">{{ w('routine_yes') }}</CheckboxField>
            <Field :label="w('routine_time')" :error="errors.time?.[0]">
                <template #control="{ id }"><input :id="id" v-model="routine.time" class="field-input" type="time" required></template>
            </Field>
            <CheckboxField v-model="routine.digest">{{ w('routine_digest') }}</CheckboxField>
            <div class="cluster">
                <a v-if="setup?.back_url" class="btn btn--secondary" :href="setup.back_url">{{ w('back') }}</a>
                <Btn variant="secondary" :disabled="busy" @click="skip">{{ w('skip') }}</Btn>
                <Btn type="submit" variant="primary" :disabled="busy">{{ w('continue') }}</Btn>
            </div>
        </form>

        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </PageScaffold>
</template>

<style scoped>
.cnx-rows { display: grid; gap: 0.4rem; padding-inline-start: 1.25rem; }
</style>
