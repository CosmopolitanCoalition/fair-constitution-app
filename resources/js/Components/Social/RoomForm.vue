<script setup>
/** W-1114: a room of an organization: its name, its section, what it is for, and who it is for. */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';

const props = defineProps({ room: { type: Object, default: null }, levels: { type: Array, default: () => [] }, groups: { type: Array, default: () => [] }, busy: { type: Boolean, default: false } });
const emit = defineEmits(['save', 'close']);
const { t } = useI18n();
const r = props.room;
const form = ref({
    name: r?.name || '', section: r?.section || '', about: r?.about || '',
    who: !r || r.audience.members ? 'members' : r.audience.officers ? 'officers' : 'some',
    levels: (r?.audience.levels || []).map((x) => x.id), groups: (r?.audience.groups || []).map((x) => x.id),
});
const some = computed(() => props.levels.length + props.groups.length > 0);
const ready = computed(() => form.value.who !== 'some' || form.value.levels.length + form.value.groups.length > 0);
function save() {
    const f = form.value;
    emit('save', { name: f.name, section: f.section || null, about: f.about || null, audience: f.who === 'some' ? { levels: f.levels, groups: f.groups } : { [f.who]: true } });
}
</script>

<template>
    <form class="me-form" @submit.prevent="save">
        <Field :label="t('c_outsocial.rm_name')"><template #control="{ id }"><input :id="id" v-model="form.name" class="field-input" required maxlength="100"></template></Field>
        <div class="me-form-pair">
            <Field :label="t('c_outsocial.rm_section')" :hint="t('c_outsocial.rm_section_hint')"><template #control="{ id, describedBy }"><input :id="id" v-model="form.section" class="field-input" maxlength="100" :aria-describedby="describedBy"></template></Field>
            <Field :label="t('c_outsocial.rm_about')"><template #control="{ id }"><input :id="id" v-model="form.about" class="field-input" maxlength="300"></template></Field>
        </div>
        <Field :label="t('c_outsocial.rm_who')">
            <template #control="{ id }"><select :id="id" v-model="form.who" class="select">
                <option value="members">{{ t('c_outsocial.rm_members') }}</option>
                <option value="officers">{{ t('c_outsocial.rm_officers') }}</option>
                <option v-if="some" value="some">{{ t('c_outsocial.rm_some') }}</option>
            </select></template>
        </Field>
        <fieldset v-if="form.who === 'some'"><legend>{{ t('c_outsocial.rm_some_which') }}</legend>
            <label v-for="l in levels" :key="l.id" class="checkbox so-check"><input v-model="form.levels" type="checkbox" :value="l.id"> <span>{{ t('c_outsocial.rm_level', { name: l.name }) }}</span></label>
            <label v-for="g in groups" :key="g.id" class="checkbox so-check"><input v-model="form.groups" type="checkbox" :value="g.id"> <span>{{ t('c_outsocial.rm_group', { name: g.name }) }}</span></label>
        </fieldset>
        <div class="frame-card-foot"><Btn type="submit" variant="primary" :disabled="busy || !ready">{{ room ? t('c_outsocial.save') : t('c_outsocial.rm_make') }}</Btn>
            <Btn v-if="room" variant="ghost" @click="emit('close')">{{ t('c_outsocial.close') }}</Btn></div>
    </form>
</template>

<style scoped>
fieldset { border: 0; margin: 0; padding: 0; min-inline-size: 0; }
.so-check { display: flex; gap: var(--space-3); align-items: center; min-block-size: 2.75rem; }
</style>
