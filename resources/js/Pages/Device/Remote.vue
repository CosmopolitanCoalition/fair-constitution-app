<script setup>
/**
 * Device/Remote: the phone as a remote and a keyboard for a television (work row W-0923).
 * The person picks one of their own paired screens. The arrows, OK and Back go to that screen as
 * key acts. A line typed here goes to the text field that has the focus on that screen.
 * The node checks that the screen is the person's own and that they are signed in on it.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';
import { remoteBody, remoteUrl, textParts } from '@/lib/remoteActs';

const props = defineProps({ screens: { type: Array, default: () => [] }, keys: { type: Array, default: () => [] }, text_max: { type: Number, default: 200 } });
const { t, te } = useI18n();
const list = ref(props.screens);
const chosen = ref(list.value.find(s => s.online)?.id ?? list.value[0]?.id ?? '');
const text = ref('');
const note = ref('');
const failed = ref(false);
const screen = computed(() => list.value.find(s => s.id === chosen.value) || null);
/* The rows of the pad. Each key is one of the keys the node allows. */
const LABELS = {
    up: 'c_personal.rmt_key_up', down: 'c_personal.rmt_key_down', left: 'c_personal.rmt_key_left', right: 'c_personal.rmt_key_right',
    enter: 'c_personal.rmt_key_enter', back: 'c_personal.rmt_key_back', delete: 'c_personal.rmt_key_delete',
};
const PAD = [['up'], ['left', 'enter', 'right'], ['down'], ['back', 'delete']];
const pad = computed(() => PAD.map(row => row.filter(k => props.keys.includes(k))).filter(row => row.length));

/* One act after the other, so the screen gets them in the order they were pressed. */
let line = Promise.resolve();
function send(kind, value) {
    const body = remoteBody(kind, value);
    if (!body || !chosen.value) return line;
    const to = chosen.value;
    line = line.then(async () => {
        try {
            const r = await csrfFetch(remoteUrl(to), { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body) });
            const j = await r.json().catch(() => ({}));
            failed.value = !r.ok;
            const key = `c_personal.rmt_refused_${String(j.refused || '').replace(/-/g, '_')}`;
            note.value = r.ok ? '' : (j.refused && te(key) ? t(key, { screen: screen.value?.name ?? '' }) : t('c_personal.rmt_failed'));
        } catch {
            failed.value = true;
            note.value = t('c_personal.rmt_failed');
        }
    });
    return line;
}
function sendText() {
    const parts = textParts(text.value);
    if (!parts.length) return;
    text.value = '';
    for (const part of parts) send('text', part);
}

/* Which screens are online changes while the page is open. */
let timer = null;
function refresh() {
    router.reload({ only: ['screens'], preserveScroll: true, preserveState: true, onSuccess: p => { list.value = p.props.screens ?? list.value; } });
}
onMounted(() => { timer = setInterval(refresh, 15000); });
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <Head :title="t('c_personal.rmt_title')" />
    <div class="remote">
        <h1>{{ t('c_personal.rmt_title') }}</h1>
        <p class="remote-lead">{{ t('c_personal.rmt_lead') }}</p>

        <p v-if="!list.length" class="remote-none">{{ t('c_personal.rmt_none') }}
            <Btn as="a" href="/settings/interfaces" variant="secondary">{{ t('c_personal.rmt_pair') }}</Btn>
        </p>
        <template v-else>
            <Field :label="t('c_personal.rmt_screen')" :hint="screen && !screen.online ? t('c_personal.rmt_offline', { screen: screen.name }) : null">
                <template #control="{ id, describedBy }">
                    <select :id="id" v-model="chosen" class="select" :aria-describedby="describedBy">
                        <option v-for="s in list" :key="s.id" :value="s.id">{{ s.name }}{{ s.online ? '' : ' ' + t('c_personal.rmt_off_mark') }}</option>
                    </select>
                </template>
            </Field>

            <div class="remote-pad" role="group" :aria-label="t('c_personal.rmt_pad')">
                <div v-for="(row, i) in pad" :key="i" class="remote-row">
                    <Btn v-for="k in row" :key="k" class="remote-key" :variant="k === 'enter' ? 'primary' : 'secondary'" :data-remote-key="k" @click="send('key', k)">{{ t(LABELS[k]) }}</Btn>
                </div>
            </div>

            <form class="remote-type" @submit.prevent="sendText">
                <Field :label="t('c_personal.rmt_type')" :hint="t('c_personal.rmt_type_hint')">
                    <template #control="{ id, describedBy }">
                        <input :id="id" v-model="text" class="field-input" type="text" autocomplete="off" autocapitalize="off" :aria-describedby="describedBy">
                    </template>
                </Field>
                <Btn type="submit" variant="primary" :disabled="!text">{{ t('c_personal.rmt_type_send') }}</Btn>
            </form>

            <p class="remote-note" role="status" aria-live="polite" :class="{ failed }">{{ note }}</p>
        </template>
    </div>
</template>

<style scoped>
.remote { max-inline-size: 32rem; margin-inline: auto; display: flex; flex-direction: column; gap: 1rem; }
.remote h1 { margin: 0; }
.remote-lead, .remote-none, .remote-note { margin: 0; }
.remote-pad { display: flex; flex-direction: column; gap: 0.5rem; touch-action: manipulation; }
.remote-row { display: flex; justify-content: center; gap: 0.5rem; }
.remote-key { flex: 1 1 0; max-inline-size: 10rem; min-block-size: 4rem; font-size: 1.1rem; justify-content: center; }
.remote-type { display: flex; flex-direction: column; gap: 0.5rem; }
.remote-note { min-block-size: 1.5em; }
.remote-note.failed { color: var(--gov-danger, inherit); font-weight: 600; }
</style>
