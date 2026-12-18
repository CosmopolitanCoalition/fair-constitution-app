<script setup>
/**
 * Learn/MaterialEdit — revise one existing training module (LE-2, F-EDU-002).
 *
 * Pre-filled from the module's current row; action defaults to revise. Same
 * rails as the manager: reading is open, filing is R-23's (engine-enforced),
 * structure only, no answer key, prose stays in the K-2 source.
 */
import { reactive, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';

defineOptions({ layout: AppShellV2 });

const { t } = useI18n();
/* A module's or track's state in plain words. */
const stateWord = (v) => (v === 'live'
    ? t('c_orgspace_gov.mm_state_live', 'Shown to learners')
    : v === 'draft' ? t('c_orgspace_gov.mm_state_draft', 'Draft') : String(v ?? '').replaceAll('_', ' '));

const props = defineProps({
    surface: { type: Object, required: true },
    can: { type: Object, default: () => ({ publish: false }) },
    tracks: { type: Array, default: () => [] },
    surfaces: { type: Array, default: () => [] },
    module: { type: Object, required: true },
});

const form = reactive({
    module_key: props.module.module_key || '',
    title: props.module.title || '',
    track_key: props.module.track_key || '',
    surface_id: props.module.surface_id || '',
    minutes: props.module.minutes ?? null,
    status: props.module.status || 'draft',
    action: 'revise',
    ip_register_entry_id: '',
});
const busy = ref(false), error = ref(''), notice = ref('');

function submit() {
    if (busy.value || !props.can.publish) return;
    if (!form.module_key.trim() || !form.title.trim() || !form.track_key || !form.surface_id) return;
    const data = {
        module_key: form.module_key.trim(), title: form.title.trim(), action: form.action,
        track_key: form.track_key, surface_id: form.surface_id,
        minutes: form.minutes === null || form.minutes === '' ? null : Number(form.minutes),
        status: form.status,
        ip_register_entry_id: form.ip_register_entry_id.trim() || null,
    };
    router.post('/learn/manage', data, {
        preserveScroll: true,
        onStart: () => { busy.value = true; error.value = ''; notice.value = ''; },
        onFinish: () => { busy.value = false; },
        onError: (errors) => { error.value = Object.values(errors)[0] || t('c_front.material_edit.error_generic', 'The revision could not be filed. Please retry.'); },
        onSuccess: () => { notice.value = t('c_front.material_edit.notice_filed', 'Revision filed on the public record.'); },
    });
}
</script>

<template>
    <div class="frame-page">
        <SpaceHead space="organizations" :title="t('c_front.material_edit.page_title', 'Edit a training module')" :intro="t('c_orgspace_gov.me_intro', 'Change the details of this module. Each change is filed as a new revision on the public record.')">
            <Link href="/learn/manage" class="btn btn--ghost btn--sm">{{ t('c_front.material_edit.back_all', 'Back to all modules') }}</Link>
        </SpaceHead>

        <p class="og-chips">
            <span class="frame-chip frame-chip--muted"><Icon name="file-text" size="sm" />{{ t('c_front.material_edit.current_revision', { n: module.revision_number }) }}</span>
            <span class="frame-chip" :class="module.status === 'live' ? 'frame-chip--ok' : 'frame-chip--muted'"><Icon :name="module.status === 'live' ? 'check' : 'file-text'" size="sm" />{{ stateWord(module.status) }}</span>
        </p>

        <p v-if="!can.publish" role="status" class="og-note">
            <Icon name="info" size="sm" />
            <span>{{ t('c_orgspace_gov.mm_preview', 'Read-only preview. Only the representative of the organization that writes the material can publish or revise it.') }}</span>
        </p>

        <FrameCard v-if="can.publish" :title="t('c_front.material_edit.form_h', 'Revise or re-publish this module')">
            <form class="og-form" :aria-busy="busy" @submit.prevent="submit">
                <p class="og-muted">{{ t('c_orgspace_gov.mm_gloss', 'This form sets the module details only. The lesson text and the answer key are written elsewhere and never pass through this form.') }}</p>

                <label for="edit-action">{{ t('c_front.material_edit.action_label', 'Action') }}</label>
                <select id="edit-action" v-model="form.action" class="select">
                    <option value="revise">{{ t('c_orgspace_gov.me_opt_revise', 'Revise: the revision number goes up by one') }}</option>
                    <option value="publish">{{ t('c_orgspace_gov.me_opt_publish', 'Publish again: the revision number starts at one') }}</option>
                </select>

                <label for="edit-module-key">{{ t('c_orgspace_gov.mm_key_label', 'Short name of the module') }}</label>
                <input id="edit-module-key" v-model="form.module_key" class="input" maxlength="64" required aria-describedby="edit-module-key-hint" />
                <p id="edit-module-key-hint" class="og-muted">{{ t('c_orgspace_gov.mm_key_hint', 'Lower-case words joined by dashes. It stays the same across revisions.') }}</p>

                <label for="edit-title">{{ t('c_front.material_edit.title_label', 'Title') }}</label>
                <input id="edit-title" v-model="form.title" class="input" maxlength="160" required />

                <label for="edit-track">{{ t('c_front.material_edit.track_label', 'Track') }}</label>
                <select id="edit-track" v-model="form.track_key" class="select" required>
                    <option value="" disabled>{{ t('c_front.material_edit.select_track', 'Select a track') }}</option>
                    <option v-for="track in tracks" :key="track.key" :value="track.key">{{ track.title }} ({{ stateWord(track.status) }})</option>
                </select>

                <label for="edit-surface">{{ t('c_orgspace_gov.mm_page_label', 'Page it belongs to') }}</label>
                <select id="edit-surface" v-model="form.surface_id" class="select" required>
                    <option value="" disabled>{{ t('c_orgspace_gov.mm_select_page', 'Select a page') }}</option>
                    <option v-for="s in surfaces" :key="s.id" :value="s.id">{{ s.title }}</option>
                </select>

                <label for="edit-minutes">{{ t('c_front.material_edit.minutes_label', 'Minutes (optional)') }}</label>
                <input id="edit-minutes" v-model="form.minutes" class="input" type="number" min="0" max="65535" inputmode="numeric" />

                <label for="edit-status">{{ t('c_front.material_edit.status_label', 'Status') }}</label>
                <select id="edit-status" v-model="form.status" class="select">
                    <option value="draft">{{ t('c_orgspace_gov.mm_status_draft', 'Draft: learners do not see it yet') }}</option>
                    <option value="live">{{ t('c_orgspace_gov.mm_status_live', 'Live: learners see it, and the role it trains for asks for it') }}</option>
                </select>

                <label for="edit-ip">{{ t('c_orgspace_gov.mm_ip_label', 'Public domain record reference (optional)') }}</label>
                <input id="edit-ip" v-model="form.ip_register_entry_id" class="input" maxlength="64" />

                <div>
                    <button type="submit" class="btn btn--primary" :disabled="busy || !form.module_key.trim() || !form.title.trim() || !form.track_key || !form.surface_id">{{ form.action === 'revise' ? t('c_front.material_edit.submit_revise', 'File revision') : t('c_front.material_edit.submit_republish', 'Re-publish module') }}</button>
                </div>
                <p v-if="busy" class="og-muted" role="status">{{ t('c_front.material_edit.filing', 'Filing revision…') }}</p>
                <p v-if="error" class="og-err" role="alert">{{ error }}</p>
                <p v-if="notice" class="og-ok" role="status">{{ notice }}</p>
            </form>
        </FrameCard>
    </div>
</template>

<style scoped>
.og-muted { margin: 0; color: var(--gov-fg-muted); font-size: var(--text-sm); overflow-wrap: anywhere; }
.og-err { margin: 0; color: var(--status-danger-fg, var(--gov-fg)); font-weight: 600; }
.og-ok { margin: 0; color: var(--status-success-fg, var(--gov-fg)); font-weight: 600; }
.og-chips { display: flex; flex-wrap: wrap; gap: var(--space-2); margin: 0; }
.og-note { display: flex; align-items: flex-start; gap: var(--space-2); margin: 0; padding: var(--space-2) var(--space-3); border-radius: var(--radius-lg); border: 1px solid var(--status-info); background: color-mix(in oklch, var(--status-info) 12%, var(--gov-surface)); color: var(--status-info-fg, var(--gov-fg)); overflow-wrap: anywhere; }
.og-form { display: grid; gap: var(--space-2); max-inline-size: 42rem; }
.og-form .input, .og-form .select { min-block-size: var(--frame-target, 2.75rem); inline-size: 100%; min-inline-size: 0; }
.btn { min-block-size: var(--frame-target, 2.75rem); }
.btn:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: 2px; }
.frame-chip { white-space: normal; }
</style>
