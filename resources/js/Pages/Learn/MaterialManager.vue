<script setup>
/**
 * Learn/MaterialManager — the training-material shelf (LE-2, F-EDU-002).
 *
 * Reading is open to everyone (the read-everywhere rule): the module list
 * renders for any viewer. Filing is R-23's — can.publish gates the form; a
 * non-holder sees a read-only preview. The engine is the real gate.
 *
 * This form writes module STRUCTURE only. Lesson prose is authored in the
 * K-2 source, never here, and the answer key never touches this surface.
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
    modules: { type: Object, default: () => ({ rows: [], pages: {} }) },
});

const form = reactive({
    module_key: '', title: '', track_key: '', surface_id: '',
    minutes: null, status: 'draft', action: 'publish', ip_register_entry_id: '',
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
        onError: (errors) => { error.value = Object.values(errors)[0] || t('c_front.material_manager.error_generic', 'The publication could not be filed. Please retry.'); },
        onSuccess: () => { notice.value = t('c_front.material_manager.notice_filed', 'Publication filed on the public record.'); form.module_key = ''; form.title = ''; },
    });
}
</script>

<template>
    <div class="frame-page">
        <SpaceHead space="organizations" :title="t('c_front.material_manager.page_title', 'Manage training material')" :intro="t('c_orgspace_gov.mm_intro', 'Publish and revise the training modules that learners take. Everyone may read this list.')" />

        <p v-if="!can.publish" role="status" class="og-note">
            <Icon name="info" size="sm" />
            <span>{{ t('c_orgspace_gov.mm_preview', 'Read-only preview. Only the representative of the organization that writes the material can publish or revise it.') }}</span>
        </p>

        <FrameCard v-if="can.publish" :title="t('c_front.material_manager.form_h', 'Publish or revise a module')">
            <form class="og-form" :aria-busy="busy" @submit.prevent="submit">
                <p class="og-muted og-first">{{ t('c_orgspace_gov.mm_gloss', 'This form sets the module details only. The lesson text and the answer key are written elsewhere and never pass through this form.') }}</p>

                <label for="material-action">{{ t('c_front.material_manager.action_label', 'Action') }}</label>
                <select id="material-action" v-model="form.action" class="select">
                    <option value="publish">{{ t('c_front.material_manager.opt_publish', 'Publish (first edition)') }}</option>
                    <option value="revise">{{ t('c_front.material_manager.opt_revise', 'Revise (existing module)') }}</option>
                </select>

                <label for="material-module-key">{{ t('c_orgspace_gov.mm_key_label', 'Short name of the module') }}</label>
                <input id="material-module-key" v-model="form.module_key" class="input" maxlength="64" required aria-describedby="material-module-key-hint" />
                <p id="material-module-key-hint" class="og-muted">{{ t('c_orgspace_gov.mm_key_hint', 'Lower-case words joined by dashes. It stays the same across revisions.') }}</p>

                <label for="material-title">{{ t('c_front.material_manager.title_label', 'Title') }}</label>
                <input id="material-title" v-model="form.title" class="input" maxlength="160" required />

                <label for="material-track">{{ t('c_front.material_manager.track_label', 'Track') }}</label>
                <select id="material-track" v-model="form.track_key" class="select" required>
                    <option value="" disabled>{{ t('c_front.material_manager.select_track', 'Select a track') }}</option>
                    <option v-for="track in tracks" :key="track.key" :value="track.key">{{ track.title }} ({{ stateWord(track.status) }})</option>
                </select>

                <label for="material-surface">{{ t('c_orgspace_gov.mm_page_label', 'Page it belongs to') }}</label>
                <select id="material-surface" v-model="form.surface_id" class="select" required>
                    <option value="" disabled>{{ t('c_orgspace_gov.mm_select_page', 'Select a page') }}</option>
                    <option v-for="s in surfaces" :key="s.id" :value="s.id">{{ s.title }}</option>
                </select>

                <label for="material-minutes">{{ t('c_front.material_manager.minutes_label', 'Minutes (optional)') }}</label>
                <input id="material-minutes" v-model="form.minutes" class="input" type="number" min="0" max="65535" inputmode="numeric" />

                <label for="material-status">{{ t('c_front.material_manager.status_label', 'Status') }}</label>
                <select id="material-status" v-model="form.status" class="select">
                    <option value="draft">{{ t('c_orgspace_gov.mm_status_draft', 'Draft: learners do not see it yet') }}</option>
                    <option value="live">{{ t('c_orgspace_gov.mm_status_live', 'Live: learners see it, and the role it trains for asks for it') }}</option>
                </select>

                <label for="material-ip">{{ t('c_orgspace_gov.mm_ip_label', 'Public domain record reference (optional)') }}</label>
                <input id="material-ip" v-model="form.ip_register_entry_id" class="input" maxlength="64" />

                <div>
                    <button type="submit" class="btn btn--primary" :disabled="busy || !form.module_key.trim() || !form.title.trim() || !form.track_key || !form.surface_id">{{ form.action === 'revise' ? t('c_front.material_manager.submit_revise', 'File revision') : t('c_front.material_manager.submit_publish', 'Publish module') }}</button>
                </div>
                <p v-if="busy" class="og-muted" role="status">{{ t('c_front.material_manager.filing', 'Filing publication…') }}</p>
                <p v-if="error" class="og-err" role="alert">{{ error }}</p>
                <p v-if="notice" class="og-ok" role="status">{{ notice }}</p>
            </form>
        </FrameCard>

        <FrameCard :title="t('c_front.material_manager.modules_h', 'Published and draft modules')">
            <ul v-if="modules.rows.length" class="frame-list">
                <li v-for="m in modules.rows" :key="m.module_key + m.track_key">
                    <Link :href="m.edit_href" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ m.title }}</span>
                            <span class="frame-row-s">
                                {{ m.track_title }} · {{ m.module_key }} · {{ t('c_front.material_manager.revision', { n: m.revision_number }) }}
                                <template v-if="m.published_by"> · {{ t('c_front.material_manager.published_by', { who: m.published_by }) }}</template>
                                <template v-if="m.published_at"> · {{ m.published_at }}</template>
                            </span>
                        </span>
                        <span class="frame-chip" :class="m.status === 'live' ? 'frame-chip--ok' : 'frame-chip--muted'"><Icon :name="m.status === 'live' ? 'check' : 'file-text'" size="sm" />{{ stateWord(m.status) }}</span>
                        <Icon name="chevron-right" size="sm" />
                    </Link>
                </li>
            </ul>
            <EmptyState v-else icon="book-open" :title="t('c_front.material_manager.no_modules', 'No modules are published yet.')" :body="can.publish ? t('c_orgspace_gov.mm_none_body', 'Publish the first module with the form above.') : ''" />
            <div v-if="modules.pages && modules.pages.next" class="frame-card-foot">
                <Link :href="modules.pages.next" class="btn btn--ghost btn--sm">{{ t('c_front.material_manager.next_modules', 'Next modules') }}</Link>
            </div>
        </FrameCard>
    </div>
</template>

<style scoped>
.og-first { margin-block-start: 0; }
.og-muted { margin: 0; color: var(--gov-fg-muted); font-size: var(--text-sm); overflow-wrap: anywhere; }
.og-err { margin: 0; color: var(--status-danger-fg, var(--gov-fg)); font-weight: 600; }
.og-ok { margin: 0; color: var(--status-success-fg, var(--gov-fg)); font-weight: 600; }
.og-note { display: flex; align-items: flex-start; gap: var(--space-2); margin: 0; padding: var(--space-2) var(--space-3); border-radius: var(--radius-lg); border: 1px solid var(--status-info); background: color-mix(in oklch, var(--status-info) 12%, var(--gov-surface)); color: var(--status-info-fg, var(--gov-fg)); overflow-wrap: anywhere; }
.og-form { display: grid; gap: var(--space-2); max-inline-size: 42rem; }
.og-form .input, .og-form .select { min-block-size: var(--frame-target, 2.75rem); inline-size: 100%; min-inline-size: 0; }
.btn { min-block-size: var(--frame-target, 2.75rem); }
.btn:focus-visible, a.frame-row:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: 2px; }
.frame-chip { white-space: normal; }
</style>
