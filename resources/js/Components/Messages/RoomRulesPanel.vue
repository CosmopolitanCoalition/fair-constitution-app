<script setup>
/**
 * W-0504: the rules of a room of messages. Every member reads the two rules. An admin of the room
 * changes them: who reads the earlier messages (every member, or each member from the time that
 * member joined), and who the admins are (everybody, one person, a few people).
 * The same panel serves a private room and a group conversation.
 */
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import { ADMIN_MODES, HISTORIES, adminProblem, rulesBody } from '@/lib/roomRules.js';
import Btn from '@/Components/Ui/Btn.vue';
import { listText } from '@/lib/listText.js';

const props = defineProps({
    // { history, admins, can_set, url } and the list of admins under `listName`.
    rules: { type: Object, required: true },
    // [{ key, label }]: the people in the room.
    people: { type: Array, default: () => [] },
    // 'admin_members' for a private room, 'admin_ids' for a group conversation.
    listName: { type: String, default: 'admin_ids' },
    // True when the messages are end-to-end encrypted in the person's Matrix app.
    encrypted: { type: Boolean, default: false },
});
const emit = defineEmits(['changed']);
const { t } = useI18n();
// Every key is written in full, so the catalogue checks find it.
const historyText = { all: () => t('c_personal.rrl_history_all'), joined: () => t('c_personal.rrl_history_joined') };
const adminsText = { everyone: () => t('c_personal.rrl_admins_everyone'), one: () => t('c_personal.rrl_admins_one'), few: () => t('c_personal.rrl_admins_few') };
const problemText = { 'c_personal.rrl_need_one': () => t('c_personal.rrl_need_one'), 'c_personal.rrl_need_few': () => t('c_personal.rrl_need_few') };

const history = ref(props.rules.history);
const mode = ref(props.rules.admins);
const picked = ref([...(props.rules[props.listName] || [])]);
const busy = ref(false);
const problem = ref('');
const saved = ref(false);
watch(() => props.rules, (r) => {
    history.value = r.history;
    mode.value = r.admins;
    picked.value = [...(r[props.listName] || [])];
});

const adminNames = computed(() => {
    if (props.rules.admins === 'everyone') return t('c_personal.rrl_admins_everyone');
    const keys = props.rules[props.listName] || [];
    return listText(props.people.filter(p => keys.includes(p.key)).map(p => p.label));
});
const missing = computed(() => adminProblem(mode.value, picked.value));

function pick(key) {
    if (mode.value === 'one') picked.value = [key];
    else picked.value = picked.value.includes(key) ? picked.value.filter(k => k !== key) : [...picked.value, key];
}

async function save() {
    problem.value = '';
    saved.value = false;
    if (missing.value) { problem.value = problemText[missing.value](); return; }
    busy.value = true;
    try {
        const res = await csrfFetch(props.rules.url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(rulesBody(history.value, mode.value, picked.value, props.listName)),
        }, t);
        const j = await res.json().catch(() => ({}));
        if (!res.ok) { problem.value = j.message || t('c_personal.rrl_failed'); return; }
        saved.value = true;
        emit('changed', j.rules);
    } catch (e) {
        problem.value = e?.message || t('c_personal.rrl_failed');
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <section class="room-rules" aria-labelledby="room-rules-h">
        <h3 id="room-rules-h">{{ t('c_personal.rrl_title') }}</h3>
        <p class="muted">{{ rules.history === 'joined' ? t('c_personal.rrl_now_joined') : t('c_personal.rrl_now_all') }}</p>
        <p class="muted">{{ t('c_personal.rrl_now_admins', { names: adminNames }) }}</p>
        <p v-if="encrypted" class="muted">{{ t('c_personal.rrl_encrypted_note') }}</p>

        <form v-if="rules.can_set" class="me-form" @submit.prevent="save">
            <fieldset>
                <legend>{{ t('c_personal.rrl_history') }}</legend>
                <label v-for="h in HISTORIES" :key="h" class="room-rules-choice">
                    <input v-model="history" type="radio" name="room-rules-history" :value="h">
                    {{ historyText[h]() }}
                </label>
            </fieldset>
            <fieldset>
                <legend>{{ t('c_personal.rrl_admins') }}</legend>
                <label v-for="m in ADMIN_MODES" :key="m" class="room-rules-choice">
                    <input v-model="mode" type="radio" name="room-rules-admins" :value="m" @change="picked = m === 'one' ? picked.slice(0, 1) : picked">
                    {{ adminsText[m]() }}
                </label>
            </fieldset>
            <fieldset v-if="mode !== 'everyone'">
                <legend>{{ mode === 'one' ? t('c_personal.rrl_pick_one') : t('c_personal.rrl_pick_few') }}</legend>
                <label v-for="p in people" :key="p.key" class="room-rules-choice">
                    <input :type="mode === 'one' ? 'radio' : 'checkbox'" name="room-rules-person" :checked="picked.includes(p.key)" @change="pick(p.key)">
                    {{ p.label }}
                </label>
            </fieldset>
            <p v-if="problem" role="alert" class="frame-chip frame-chip--warn">{{ problem }}</p>
            <p v-else-if="saved" role="status" class="muted">{{ t('c_personal.rrl_saved') }}</p>
            <Btn type="submit" variant="secondary" size="sm" :disabled="busy">{{ t('c_personal.rrl_save') }}</Btn>
        </form>
        <p v-else class="muted">{{ t('c_personal.rrl_not_admin') }}</p>
    </section>
</template>

<style scoped>
.room-rules fieldset { border: 0; padding: 0; margin: 0 0 var(--space-3, 0.75rem); }
.room-rules legend { font-weight: 600; padding: 0; }
.room-rules-choice { display: flex; gap: 0.5rem; align-items: center; min-height: 2.75rem; }
</style>
