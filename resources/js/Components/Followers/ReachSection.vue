<script setup>
/**
 * Lane follower-counts: "Our reach" of an organization and "My reach" of a person. One row per account and a total.
 * Members read it. An officer (or the person) also gets the settings: what an account counts, a read now, the
 * permission a count needs, whether a site may show the number, and the public names an organization follows.
 */
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import SortTh from '@/Components/Ui/SortTh.vue';
import SortedRows from '@/Components/Ui/SortedRows.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({ organizationId: { type: String, default: '' },
    // It counts up when the list of accounts above changes. The numbers are read again then.
    changes: { type: Number, default: 0 } });
const emit = defineEmits(['ready']); // the numbers have their place on the page
const { t } = useI18n();
const fmt = useLocaleFormat();
const ours = props.organizationId !== '';
const base = ours ? `/organizations/${props.organizationId}/reach` : '/connections/reach';
const view = ref(null), loaded = ref(false), busy = ref(false), error = ref(''), notice = ref('');
const targets = reactive({}), follow = reactive({ service: '', name: '' });

const day = (v) => (v ? fmt.date(new Date(`${v}T12:00:00`), { dateStyle: 'medium' }) : '');
const signed = (n) => (n === null ? t('c_followers.no_change_yet') : (n > 0 ? '+' : '') + fmt.number(n));
const nameOf = (r) => (r.name ? `${r.service_name}, ${r.name}` : r.service_name);
const why = (r) => {
    if (!r.connected) return t('c_followers.not_connected');
    if (!r.allowed) return t(ours ? 'c_followers.not_allowed' : 'c_followers.not_allowed_own');
    return r.message || (r.count === null ? t('c_followers.waits') : '');
};
// The field that says what to count stands at the open point while the answer is missing or wrong, else in the settings.
const asks = (r) => !!r.target && (!r.target.value || r.status === 'target');
const todo = computed(() => (view.value?.rows || []).filter((r) => why(r) !== ''));
const picked = computed(() => (view.value?.public_services || []).find((s) => s.id === follow.service) || view.value?.public_services?.[0]);

async function call(path, method, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(base + path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        if (Array.isArray(j.rows)) {
            view.value = j;
            j.rows.forEach((row) => { if (row.target) targets[row.id] = row.target.value; });
        }
        if (j.read && !j.read.ok) error.value = j.read.message || t('c_personal.failed');
        else if (done) notice.value = done;
        return true;
    } catch (e) { error.value = e.message; return false; } finally {
        busy.value = false;
        if (!loaded.value) { loaded.value = true; emit('ready'); }
    }
}
const readNow = (r) => call(`/${r.id}/read`, 'POST', {}, t('c_followers.read_done'));
const saveTarget = (r) => call(`/${r.id}`, 'PATCH', { target: targets[r.id] || '' }, t('c_followers.saved'));
const onSite = (r, on) => call(`/${r.id}`, 'PATCH', { on_site: on }, t('c_followers.saved'));
const stop = (r) => { if (window.confirm(t('c_followers.stop_sure', { name: nameOf(r) }))) call(`/${r.id}`, 'DELETE', null, t('c_followers.saved')); };
async function followName() {
    if (await call('', 'POST', { service: picked.value.id, name: follow.name }, t('c_followers.followed'))) follow.name = '';
}
onMounted(() => call('', 'GET'));
watch(() => props.changes, () => call('', 'GET'));
</script>

<template>
    <FrameCard id="reach" :title="t(ours ? 'c_followers.our_reach' : 'c_followers.my_reach')">
        <p v-if="!loaded" class="muted">{{ t('c_followers.loading') }}</p>
        <p v-else-if="!view" class="muted">{{ error || t('c_followers.members_only') }}</p>
        <div v-else class="flc">
            <p class="muted">{{ t(ours ? 'c_followers.our_intro' : 'c_followers.my_intro') }}</p>
            <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
            <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
            <p v-if="!view.rows.length">{{ t('c_followers.none') }}</p>
            <template v-else>
                <SortedRows v-slot="{ rows: sortedRows, sort: tableSort }" :rows="view.rows"><table class="table table--stack">
                    <thead><tr><SortTh :sort="tableSort" col="service_name">{{ t('c_followers.col_account') }}</SortTh><SortTh :sort="tableSort" col="count">{{ t('c_followers.col_count') }}</SortTh><SortTh :sort="tableSort" col="change">{{ t('c_followers.col_change') }}</SortTh><SortTh :sort="tableSort" col="day">{{ t('c_followers.col_day') }}</SortTh></tr></thead>
                    <tbody>
                        <tr v-for="r in sortedRows" :key="r.id">
                            <th scope="row"><span>{{ r.service_name }}<span v-if="r.name" class="muted"> · {{ r.name }}</span></span></th>
                            <td :data-label="t('c_followers.col_count')">{{ r.count === null ? t('c_followers.no_number') : t(`c_followers.${r.noun}_n`, { n: fmt.number(r.count) }) }}</td>
                            <td :class="{ 'flc-empty': r.count === null }" :data-label="t('c_followers.col_change')">{{ r.count === null ? '' : signed(r.change) }}</td>
                            <td :class="{ 'flc-empty': !r.day }" :data-label="t('c_followers.col_day')">{{ day(r.day) }}</td>
                        </tr>
                        <tr v-if="view.counted > 1" class="flc-total">
                            <th scope="row">{{ t('c_followers.total') }}</th>
                            <td :data-label="t('c_followers.col_count')"><strong>{{ fmt.number(view.total) }}</strong></td>
                            <td :data-label="t('c_followers.col_change')">{{ signed(view.change) }}</td>
                            <td class="flc-empty"></td>
                        </tr>
                    </tbody>
                </table></SortedRows>
                <p v-if="view.counted > 1" class="muted">{{ t('c_followers.total_note') }} <template v-if="view.waiting">{{ t('c_followers.total_missing', { n: view.waiting }) }}</template></p>
                <ul v-if="view.rows.some((r) => r.note)" class="flc-notes muted"><template v-for="r in view.rows" :key="r.id"><li v-if="r.note">{{ nameOf(r) }}: {{ r.note }}</li></template></ul>
            </template>

            <section v-if="view.can_manage && todo.length" aria-labelledby="flc-todo">
                <h3 id="flc-todo">{{ t('c_followers.to_do') }}</h3>
                <ul class="flc-list">
                    <li v-for="r in todo" :key="r.id">
                        <p><strong>{{ nameOf(r) }}</strong><br>{{ why(r) }} <template v-if="r.count !== null && r.status">{{ t('c_followers.old_number') }}</template></p>
                        <template v-if="r.permission">
                            <p>{{ r.permission.how }}</p>
                            <div class="cluster">
                                <a v-if="r.permission.link" class="btn btn--secondary" :href="r.permission.link" target="_blank" rel="noopener noreferrer">{{ t('c_followers.permission_open') }}</a>
                                <a class="btn btn--primary" :href="r.permission.sign_in">{{ t('c_followers.permission_sign_in') }}</a>
                            </div>
                        </template>
                        <div v-if="r.guide"><a class="btn btn--primary" :href="r.guide">{{ t('c_connectguide.org_settings') }}</a></div>
                        <form v-if="asks(r) && r.connected && r.allowed" class="flc-form" @submit.prevent="saveTarget(r)">
                            <Field :label="r.target.label" :hint="r.target.where"><template #control="{ id, describedBy }"><input :id="id" v-model="targets[r.id]" :aria-describedby="describedBy" type="text" maxlength="200" required class="field-input" autocomplete="off" autocapitalize="off" spellcheck="false"></template></Field>
                            <div><button class="btn btn--primary" :disabled="busy" :aria-label="t('c_followers.save_name', { name: nameOf(r) })">{{ t('c_followers.save') }}</button></div>
                        </form>
                        <div v-else-if="r.can_read"><button type="button" class="btn btn--secondary" :disabled="busy" :aria-label="t('c_followers.read_now_name', { name: nameOf(r) })" @click="readNow(r)">{{ t('c_followers.read_now') }}</button></div>
                    </li>
                </ul>
            </section>

            <details v-if="view.can_manage && view.rows.length" class="flc-more">
                <summary>{{ t('c_followers.settings') }}</summary>
                <fieldset v-for="r in view.rows" :key="r.id" class="flc-form">
                    <legend>{{ t('c_followers.settings_of', { name: nameOf(r) }) }}</legend>
                    <form v-if="r.target && !asks(r)" class="flc-form" @submit.prevent="saveTarget(r)">
                        <Field :label="r.target.label" :hint="r.target.where"><template #control="{ id, describedBy }"><input :id="id" v-model="targets[r.id]" :aria-describedby="describedBy" type="text" maxlength="200" class="field-input" autocomplete="off" autocapitalize="off" spellcheck="false"></template></Field>
                        <div><button class="btn btn--secondary" :disabled="busy" :aria-label="t('c_followers.save_name', { name: nameOf(r) })">{{ t('c_followers.save') }}</button></div>
                    </form>
                    <CheckboxField :model-value="r.on_site" :disabled="busy" @update:model-value="onSite(r, $event)">{{ t('c_followers.on_site') }}</CheckboxField>
                    <div class="cluster">
                        <button v-if="r.can_read && why(r) === ''" type="button" class="btn btn--secondary" :disabled="busy" :aria-label="t('c_followers.read_now_name', { name: nameOf(r) })" @click="readNow(r)">{{ t('c_followers.read_now') }}</button>
                        <button v-if="r.public" type="button" class="btn btn--ghost" :disabled="busy" @click="stop(r)">{{ t('c_followers.stop', { name: nameOf(r) }) }}</button>
                    </div>
                </fieldset>
            </details>

            <details v-if="picked" class="flc-more">
                <summary>{{ t('c_followers.follow_title') }}</summary>
                <form class="flc-form" @submit.prevent="followName">
                    <p class="muted">{{ t('c_followers.follow_note') }}</p>
                    <Field :label="t('c_followers.follow_service')"><template #control="{ id }"><select :id="id" :value="picked.id" class="select" @change="follow.service = $event.target.value"><option v-for="s in view.public_services" :key="s.id" :value="s.id">{{ s.name }}</option></select></template></Field>
                    <Field :label="picked.label" :hint="picked.where"><template #control="{ id, describedBy }"><input :id="id" v-model="follow.name" :aria-describedby="describedBy" type="text" maxlength="300" required class="field-input" autocomplete="off" autocapitalize="off" spellcheck="false"></template></Field>
                    <div><button class="btn btn--primary" :disabled="busy">{{ t('c_followers.follow_do') }}</button></div>
                </form>
            </details>
        </div>
    </FrameCard>
</template>

<style scoped>
.flc, .flc-list, .flc-form { display: grid; gap: var(--space-3, 0.75rem); min-inline-size: 0; }
.flc p, .flc h3 { margin: 0; overflow-wrap: anywhere; }
.flc-list { list-style: none; margin: var(--space-2, 0.5rem) 0 0; padding: 0; }
.flc-list > li, fieldset.flc-form { border: 1px solid var(--gov-border); border-radius: var(--radius-md); padding: var(--space-3, 0.75rem); display: grid; gap: var(--space-2, 0.5rem); margin: 0 0 var(--space-2, 0.5rem); }
.flc-notes { margin: 0; padding-inline-start: 1.25rem; }
.flc-total > * { border-block-start: 2px solid var(--gov-border-strong); }
.flc tbody th { text-transform: none; letter-spacing: normal; }
/* The summary keeps its arrow, so a person sees that it opens. */
.flc-more > summary { cursor: pointer; min-block-size: var(--frame-target, 2.75rem); padding-block: var(--space-2, 0.5rem); }
/* On a phone a row is a card. An account with no number has no empty lines there. */
@media (max-width: 40rem) { .flc td.flc-empty { display: none !important; } }
:deep(.btn), :deep(input:not([type=checkbox])), :deep(select) { min-block-size: var(--frame-target, 2.75rem); }
</style>
