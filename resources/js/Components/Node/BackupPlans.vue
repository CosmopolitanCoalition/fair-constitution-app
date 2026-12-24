<script setup>
/**
 * Node/BackupPlans (rows W-0511, W-0513) - when each kind of backup runs and how long the copies stay.
 *
 * One card for each kind: the plan in one sentence, the next time, the run on the way, the last restore
 * test. The owner opens a card to change it, starts a copy, or starts a restore test. The page holds
 * the calls; this component only says what the owner chose (save, make, test).
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import StateChip from '@/Components/Node/StateChip.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { localeFormat } from '@/composables/useLocaleFormat';
import { whenText } from '@/lib/boxPages.js';

const props = defineProps({
    plans: { type: Array, required: true },
    canManage: { type: Boolean, default: false },
    ready: { type: Boolean, default: false },
    busy: { type: Boolean, default: false },
    /** The kind of the second place, or null. The number of days there shows only when copies can be removed there. */
    place: { type: String, default: null },
});
const emit = defineEmits(['save', 'make', 'test']);
const { t, locale } = useI18n({ useScope: 'global' });
const open = ref(''), form = ref({});

const EVERY = ['hourly', 'six_hours', 'daily', 'weekly', 'monthly'];
const lf = computed(() => localeFormat(locale.value));
// 1 January 2023 was a Sunday, so day d of the week is 1 + d.
const dayName = (d) => lf.value.dateTime(new Date(Date.UTC(2023, 0, 1 + d, 12)), { weekday: 'long', timeZone: 'UTC' });
const hourName = (h) => lf.value.dateTime(new Date(Date.UTC(2023, 0, 1, h)), { hour: 'numeric', minute: '2-digit', timeZone: 'UTC' });
const when = (v) => whenText(v, t('c_personal.bkd_none_yet'), locale.value);
const sentence = (p) => (p.enabled ? t(`c_boxpages.bq_runs_${p.every}`, { time: hourName(p.hour), day: dayName(p.weekday) }) : t('c_boxpages.bq_runs_off'));
const removable = computed(() => ['drive', 'folder', 'rsync'].includes(props.place));

function edit(p) {
    open.value = p.kind;
    form.value = { kind: p.kind, every: p.enabled ? p.every : 'off', hour: p.hour, weekday: p.weekday, keep: p.keep ?? '', keep_days: p.keep_days || '' };
}
function save() {
    const f = form.value;
    const d = { kind: f.kind, enabled: f.every !== 'off', hour: Number(f.hour), weekday: Number(f.weekday), keep: f.keep === '' ? null : Number(f.keep) };
    if (f.every !== 'off') d.every = f.every;
    // The days at the second place are sent only when the field shows. A plan saved before a place is chosen
    // leaves them open, so a drive chosen later starts with its own number of days and does not fill up.
    if (removable.value) d.keep_days = f.keep_days === '' ? 0 : Number(f.keep_days);
    emit('save', d);
    open.value = '';
}
</script>

<template>
    <section class="bx-body" aria-labelledby="bq-h">
        <h2 id="bq-h">{{ t('c_boxpages.bq_title') }}</h2>
        <p class="frame-row-s">{{ t('c_boxpages.bq_note') }}</p>
        <div class="frame-grid">
            <FrameCard v-for="p in plans" :key="p.kind" :title="t(`c_boxpages.bq_kind_${p.kind}`)" mark="clock" space="box">
                <p>{{ sentence(p) }}</p>
                <dl class="wz-facts bx-facts" aria-live="polite">
                    <template v-if="p.next"><dt>{{ t('c_boxpages.bq_next') }}</dt><dd>{{ when(p.next) }}</dd></template>
                    <template v-if="p.run && (p.kind !== 'people')">
                        <dt>{{ t('c_boxpages.bn_state') }}</dt>
                        <dd>
                            <StateChip :state="p.run.status">{{ t(`c_boxpages.bn_status_${p.run.status}`) }}</StateChip> {{ when(p.run.at) }}
                            <span v-if="p.run.progress" class="frame-row-s"> · {{ t('c_boxpages.bq_tables_fmt', { done: p.run.progress.done, total: p.run.progress.total }) }}</span>
                            <span v-if="p.run.detail" class="bx-detail">{{ p.run.detail }}</span>
                        </dd>
                    </template>
                    <dt>{{ t('c_personal.bkr_database_test') }}</dt>
                    <dd>
                        <template v-if="p.test_waits">{{ t('c_boxpages.bq_test_waits') }}</template>
                        <template v-else-if="p.test">
                            <StateChip :state="p.test.status">{{ t(`c_boxpages.bq_test_${p.test.status}`) }}</StateChip> {{ when(p.test.at) }}
                            <span v-if="p.test.detail" class="bx-detail">{{ p.test.detail }}</span>
                        </template>
                        <template v-else>{{ t('c_personal.bkd_none_yet') }}</template>
                    </dd>
                </dl>
                <template v-if="canManage && ready">
                    <form v-if="open === p.kind" class="wz-form bx-edit" @submit.prevent="save">
                        <Field :label="t('c_boxpages.bq_every')">
                            <template #control="{ id }"><select :id="id" class="select" v-model="form.every">
                                <option v-if="p.kind !== 'people'" value="off">{{ t('c_boxpages.bq_every_off') }}</option>
                                <option v-for="e in EVERY" :key="e" :value="e">{{ t(`c_boxpages.bq_every_${e}`) }}</option>
                            </select></template>
                        </Field>
                        <Field v-if="form.every === 'weekly'" :label="t('c_boxpages.bq_day')">
                            <template #control="{ id }"><select :id="id" class="select" v-model="form.weekday">
                                <option v-for="d in 7" :key="d" :value="d - 1">{{ dayName(d - 1) }}</option>
                            </select></template>
                        </Field>
                        <Field v-if="['daily', 'weekly', 'monthly'].includes(form.every)" :label="t('c_boxpages.bq_hour')" :hint="t('c_boxpages.bq_hour_note')">
                            <template #control="{ id, describedBy }"><select :id="id" class="select" v-model="form.hour" :aria-describedby="describedBy">
                                <option v-for="h in 24" :key="h" :value="h - 1">{{ hourName(h - 1) }}</option>
                            </select></template>
                        </Field>
                        <Field :label="t('c_boxpages.bq_keep')" :hint="t('c_boxpages.bq_keep_note')">
                            <template #control="{ id, describedBy }"><input :id="id" class="field-input" v-model="form.keep" type="number" inputmode="numeric" min="1" max="500" :aria-describedby="describedBy"></template>
                        </Field>
                        <Field v-if="removable" :label="t('c_boxpages.bq_keep_days')" :hint="t('c_boxpages.bq_keep_days_note')">
                            <template #control="{ id, describedBy }"><input :id="id" class="field-input" v-model="form.keep_days" type="number" inputmode="numeric" min="1" max="3650" :aria-describedby="describedBy"></template>
                        </Field>
                        <div class="wz-actions">
                            <Btn variant="ghost" @click="open = ''">{{ t('c_boxpages.cancel') }}</Btn>
                            <span class="wz-grow"></span>
                            <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_boxpages.bq_save') }}</Btn>
                        </div>
                    </form>
                    <div v-else class="frame-card-foot">
                        <Btn variant="secondary" :aria-label="t('c_boxpages.bq_change_label', { kind: t(`c_boxpages.bq_kind_${p.kind}`) })" @click="edit(p)"><Icon name="clock" size="sm" />{{ t('c_boxpages.bq_change') }}</Btn>
                        <Btn v-if="p.kind !== 'people'" variant="secondary" :disabled="busy" :aria-label="t('c_boxpages.bq_make_label', { kind: t(`c_boxpages.bq_kind_${p.kind}`) })" @click="emit('make', p.kind)"><Icon name="hard-drive" size="sm" />{{ t('c_personal.bkd_make_now') }}</Btn>
                        <Btn v-if="p.has_backup" variant="ghost" :disabled="busy" :aria-label="t('c_boxpages.bq_test_label', { kind: t(`c_boxpages.bq_kind_${p.kind}`) })" @click="emit('test', p.kind)"><Icon name="list-checks" size="sm" />{{ t('c_boxpages.bq_test') }}</Btn>
                    </div>
                </template>
            </FrameCard>
        </div>
        <p class="frame-row-s">{{ t('c_boxpages.bq_test_note') }}</p>
    </section>
</template>
