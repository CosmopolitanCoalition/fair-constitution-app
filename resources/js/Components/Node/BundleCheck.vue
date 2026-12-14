<script setup>
/**
 * Lane bundle-check (W-0747). The check before a bundle, a bundle program or a host package is
 * added or removed.
 *
 * Before an install the page shows a score, each finding in plain words, and a colour with a text
 * label. A low score holds the install: only the node operator goes on, on a card that names the
 * findings. Anyone can stop at the check. A pasted description is checked without fetching anything.
 *
 * Before a removal the page shows what breaks and what data stays. Removing the data is a separate
 * step: the operator types the name to confirm it.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ programs: { type: Array, default: () => [] }, sets: { type: Array, default: () => [] } });
const { t } = useI18n();

const pick = ref(props.programs.length ? 'program:' + props.programs[0].id : (props.sets.length ? 'bundle:' + props.sets[0].id : ''));
const pasted = ref('');
const busy = ref(false), error = ref(''), notice = ref('');
// The install check shown now, its stored id, and whether a decision was taken on it.
const install = ref(null), installId = ref(null), installDone = ref(false);
// The removal check shown now, its stored id, and whether a decision was taken on it.
const removal = ref(null), removalId = ref(null), removalDone = ref(false);
const canConfirm = ref(false);
const typedName = ref('');

// The colour of a finding, always shown with its text label.
const toneOf = level => ({ good: 'success', notice: 'info', warning: 'warning', danger: 'danger' })[level] || 'neutral';
const levelLabel = f => (['good', 'notice', 'warning', 'danger'].includes(f.level) ? t('c_personal.bck_level_' + f.level) : f.label);
// A bundle carries one check for each of its programs. A program or a package is one check.
const installChecks = computed(() => install.value ? (install.value.kind === 'bundle' ? install.value.programs : [install.value]) : []);
// The findings the card names: every finding that takes points away.
const heldFindings = computed(() => installChecks.value.flatMap(c => c.findings.filter(f => f.points > 0).map(f => ({ ...f, owner: c.name }))));

async function post(url, body) {
    const r = await csrfFetch(url, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}

function subject() {
    const [kind, id] = pick.value.split(':');
    return kind === 'program' ? { program: id } : { bundle: id };
}

async function runInstall(body) {
    busy.value = true; error.value = ''; notice.value = ''; removal.value = null;
    try {
        const j = await post('/node/bundles/checks/install', body);
        install.value = j.check; installId.value = j.id; installDone.value = false; canConfirm.value = j.can_confirm;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

async function runRemoval() {
    busy.value = true; error.value = ''; notice.value = ''; install.value = null; typedName.value = '';
    try {
        const j = await post('/node/bundles/checks/remove', subject());
        removal.value = j.check; removalId.value = j.id; removalDone.value = false; canConfirm.value = j.can_confirm;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

async function decide(id, action, which) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const j = await post(`/node/bundles/checks/${id}/decide`, { action });
        notice.value = j.message;
        if (which === 'install') installDone.value = true; else removalDone.value = true;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

async function removeData() {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const j = await post(`/node/bundles/checks/${removalId.value}/remove-data`, { name: typedName.value });
        notice.value = j.removed.text;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
</script>

<template>
    <section class="app-setting-card" aria-labelledby="bck-title">
        <h2 id="bck-title">{{ t('c_personal.bck_title') }}</h2>
        <p>{{ t('c_personal.bck_intro') }}</p>
        <p v-if="notice" role="status">{{ notice }}</p>
        <p v-if="error" role="alert">{{ error }}</p>

        <Field :label="t('c_personal.bck_pick')">
            <template #control="{ id }"><select :id="id" class="select" v-model="pick" :disabled="busy">
                <optgroup v-if="programs.length" :label="t('c_personal.bck_pick_programs')">
                    <option v-for="p in programs" :key="'p' + p.id" :value="'program:' + p.id">{{ p.name }}</option>
                </optgroup>
                <optgroup v-if="sets.length" :label="t('c_personal.bck_pick_bundles')">
                    <option v-for="b in sets" :key="'b' + b.id" :value="'bundle:' + b.id">{{ b.name }}</option>
                </optgroup>
            </select></template>
        </Field>
        <p class="bck-actions">
            <Btn variant="secondary" :disabled="busy || !pick" @click="runInstall(subject())">{{ t('c_personal.bck_check_add') }}</Btn>
            <Btn variant="secondary" :disabled="busy || !pick" @click="runRemoval()">{{ t('c_personal.bck_check_remove') }}</Btn>
        </p>

        <details>
            <summary>{{ t('c_personal.bck_paste_title') }}</summary>
            <p class="muted">{{ t('c_personal.bck_paste_note') }}</p>
            <Field :label="t('c_personal.bck_paste_label')">
                <template #control="{ id }"><textarea :id="id" v-model="pasted" class="field-input" rows="8" spellcheck="false" :disabled="busy"></textarea></template>
            </Field>
            <Btn variant="secondary" :disabled="busy || !pasted.trim()" @click="runInstall({ declaration: pasted })">{{ t('c_personal.bck_paste_check') }}</Btn>
        </details>

        <section v-if="install" aria-labelledby="bck-result" class="bck-result">
            <h3 id="bck-result">
                {{ install.name }}: {{ t('c_personal.bck_score', { score: install.score, threshold: install.threshold }) }}
                <StatusBadge :tone="install.held ? 'danger' : 'success'">{{ install.held ? t('c_personal.bck_held') : t('c_personal.bck_passes') }}</StatusBadge>
            </h3>
            <p v-if="install.note">{{ install.note }}</p>
            <article v-for="c in installChecks" :key="c.hash" class="bck-check">
                <h4 v-if="install.kind === 'bundle'">{{ c.name }}: {{ t('c_personal.bck_score', { score: c.score, threshold: c.threshold }) }}</h4>
                <template v-for="part in c.parts" :key="part.id">
                    <h5 v-if="part.findings.length">{{ part.name }}</h5>
                    <ul v-if="part.findings.length">
                        <li v-for="(f, i) in part.findings" :key="part.id + i">
                            <StatusBadge :tone="toneOf(f.level)">{{ levelLabel(f) }}</StatusBadge>
                            {{ f.text }}
                            <span v-if="f.points" class="muted">{{ t('c_personal.bck_points', { n: f.points }) }}</span>
                        </li>
                    </ul>
                </template>
            </article>

            <div v-if="install.held && !installDone" class="bck-card" role="group" aria-labelledby="bck-held-title">
                <h4 id="bck-held-title">{{ t('c_personal.bck_held_title') }}</h4>
                <p>{{ t('c_personal.bck_held_text') }}</p>
                <ul>
                    <li v-for="(f, i) in heldFindings" :key="'h' + i">
                        <StatusBadge :tone="toneOf(f.level)">{{ levelLabel(f) }}</StatusBadge>
                        <template v-if="install.kind === 'bundle'">{{ f.owner }}: </template>{{ f.text }}
                    </li>
                </ul>
                <p v-if="!canConfirm" class="muted">{{ t('c_personal.bck_held_operator_only') }}</p>
            </div>

            <p v-if="!installId" class="muted">{{ t('c_personal.bck_not_saved') }}</p>
            <p v-else-if="!installDone" class="bck-actions">
                <Btn variant="secondary" :disabled="busy" @click="decide(installId, 'stop', 'install')">{{ t('c_personal.bck_stop') }}</Btn>
                <Btn v-if="!install.held" variant="primary" :disabled="busy" @click="decide(installId, 'proceed', 'install')">{{ t('c_personal.bck_go_on') }}</Btn>
                <Btn v-if="install.held && canConfirm" variant="danger" :disabled="busy" @click="decide(installId, 'confirm', 'install')">{{ t('c_personal.bck_confirm') }}</Btn>
            </p>
        </section>

        <section v-if="removal" aria-labelledby="bck-removal" class="bck-result">
            <h3 id="bck-removal">{{ t('c_personal.bck_removal_title', { name: removal.name }) }}</h3>
            <h4>{{ t('c_personal.bck_breaks') }}</h4>
            <ul><li v-for="(line, i) in removal.lines" :key="'l' + i">{{ line }}</li></ul>
            <h4>{{ t('c_personal.bck_stays') }}</h4>
            <p>{{ removal.keeps.text }}</p>
            <ul v-if="removal.keeps.places.length"><li v-for="place in removal.keeps.places" :key="place"><code>{{ place }}</code></li></ul>
            <p class="muted">{{ removal.keeps.how }}</p>

            <p v-if="!removalId" class="muted">{{ t('c_personal.bck_not_saved') }}</p>
            <p v-else-if="!removalDone" class="bck-actions">
                <Btn variant="secondary" :disabled="busy" @click="decide(removalId, 'stop', 'removal')">{{ t('c_personal.bck_stop') }}</Btn>
                <Btn variant="primary" :disabled="busy" @click="decide(removalId, 'proceed', 'removal')">{{ t('c_personal.bck_remove_go_on') }}</Btn>
            </p>

            <div v-if="removalId && canConfirm && removal.keeps.places.length" class="bck-card" role="group" aria-labelledby="bck-data-title">
                <h4 id="bck-data-title">{{ t('c_personal.bck_data_title') }}</h4>
                <p>{{ t('c_personal.bck_data_text', { name: removal.name }) }}</p>
                <Field :label="t('c_personal.bck_data_label')">
                    <template #control="{ id }"><input :id="id" v-model="typedName" class="field-input" type="text" autocomplete="off" :disabled="busy" /></template>
                </Field>
                <Btn variant="danger" :disabled="busy || typedName.trim().toLowerCase() !== removal.name.toLowerCase()" @click="removeData()">{{ t('c_personal.bck_data_remove') }}</Btn>
            </div>
        </section>
    </section>
</template>

<style scoped>
.bck-actions { display: flex; flex-wrap: wrap; gap: 0.5rem; }
.bck-result { margin-top: 1rem; }
.bck-check { margin-top: 0.75rem; }
.bck-card { margin-top: 1rem; padding: 0.75rem; border: 2px solid currentColor; border-radius: 0.5rem; }
</style>
