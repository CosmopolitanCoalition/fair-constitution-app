<script setup>
/**
 * Node/BackupDriveChoice (rows W-0511, W-0513) - the drives that are attached to the box.
 *
 * The names, sizes and formats come from the drive program of the machine. No file of a drive is
 * ever listed. When the program is not set up, the one command that sets it up shows here.
 */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import ChoiceCards from '@/Components/Setup/ChoiceCards.vue';
import CopyValue from '@/Components/Wizard/CopyValue.vue';
import Icon from '@/Components/Ui/Icon.vue';

const model = defineModel({ type: String, default: '' });
const props = defineProps({
    /** state() of App\Services\Backup\BackupDrive. */
    drive: { type: Object, default: null },
    size: { type: Function, required: true },
});
const { t } = useI18n({ useScope: 'global' });
const options = computed(() => (props.drive?.drives || []).map((d) => ({
    value: d.uuid, icon: 'hard-drive', label: d.label || t('c_boxpages.bv_no_name'), note: t('c_boxpages.bv_drive_fmt', { size: props.size(d.bytes), format: d.format }),
})));
</script>

<template>
    <div v-if="!drive || drive.helper !== 'running'" class="wz-form">
        <div class="wz-msg" role="status"><Icon name="info" size="sm" /><p>{{ t(drive?.helper === 'stopped' ? 'c_boxpages.bv_stopped' : 'c_boxpages.bv_missing') }}</p></div>
        <CopyValue :label="t('c_boxpages.bv_command')" :hint="t('c_boxpages.bv_command_note')" value="sudo python3 scripts/ops/backup_drive.py install" />
    </div>
    <template v-else>
        <div v-if="options.length === 0" class="wz-msg" role="status"><Icon name="info" size="sm" /><p>{{ t('c_boxpages.bv_none') }}</p></div>
        <ChoiceCards v-else v-model="model" :label="t('c_boxpages.bv_choose')" :options="options" one />
        <p class="frame-row-s"><Icon name="shield" size="sm" /> {{ t('c_boxpages.bv_promise') }}</p>
    </template>
</template>
