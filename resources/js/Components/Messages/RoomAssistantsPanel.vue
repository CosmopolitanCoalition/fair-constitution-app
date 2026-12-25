<script setup>
/**
 * W-1113: the assistants of a private room. Every person in the room reads who runs the model of each
 * one and under which arrangement, and says yes or no. An admin of the room adds and removes them. The
 * box decides every right again on each request.
 */
import { computed, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import { modelChoice, roomState, roomTerms } from '@/lib/roomAssistants.js';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';
import { listText } from '@/lib/listText.js';

const props = defineProps({
    // { url, consent, can_set, full, members, seats, mine_to_add, models }: RoomAssistants::view on the box.
    assistants: { type: Object, required: true },
});
const emit = defineEmits(['changed', 'ask']);
const { t } = useI18n();
const view = ref(props.assistants);
const busy = ref(false), problem = ref(''), notice = ref(''), asking = ref(''), adding = ref(false);
const blank = () => ({ assistant_id: '', name: '', model: view.value.models[0]?.key || '', limit: 30 });
const form = ref(blank());
const limits = ref({});
const fill = () => { limits.value = Object.fromEntries(view.value.seats.map((s) => [s.id, s.limit])); };
fill();
watch(() => props.assistants, (v) => { view.value = v; fill(); });
const picked = computed(() => view.value.mine_to_add.find((a) => a.id === form.value.assistant_id));
watch(() => form.value.assistant_id, () => { form.value.name = picked.value?.name || ''; });

async function send(method, path, body) {
    busy.value = true; problem.value = ''; notice.value = '';
    try {
        const res = await csrfFetch(view.value.url + path, { method, headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: body ? JSON.stringify(body) : undefined }, t);
        const j = await res.json().catch(() => ({}));
        if (!res.ok) { problem.value = j.message || t('c_assistants.room_failed'); return false; }
        view.value = j.assistants; fill();
        asking.value = ''; notice.value = t('c_assistants.room_saved');
        emit('changed');

        return true;
    } catch (e) {
        problem.value = e?.message || t('c_assistants.room_failed');

        return false;
    } finally { busy.value = false; }
}
async function add() {
    if (await send('POST', '', { ...form.value, name: form.value.name.trim() || null, limit: Number(form.value.limit) || null })) { adding.value = false; form.value = blank(); }
}
</script>

<template>
    <section class="room-ast" aria-labelledby="room-ast-h">
        <h3 id="room-ast-h" class="sr-only">{{ t('c_assistants.room_title') }}</h3>
        <p class="muted">{{ t('c_assistants.room_lede') }}</p>
        <p v-if="!view.seats.length" class="muted">{{ t('c_assistants.room_none') }}</p>
        <ul v-else class="room-ast-list">
            <li v-for="s in view.seats" :key="s.id" class="room-ast-one" role="group" :aria-labelledby="`room-ast-${s.id}`">
                <p class="room-ast-head"><Icon name="sparkles" size="sm" /> <strong :id="`room-ast-${s.id}`">{{ s.name }}</strong>
                    <span class="frame-chip" :class="{ 'frame-chip--warn': s.state !== 'ready' }">{{ roomState(s.state, t) }}</span></p>
                <p v-for="(line, i) in roomTerms(s, t)" :key="i">{{ line }}</p>
                <p class="muted">{{ t('c_assistants.room_used', { used: s.used, limit: s.limit }) }}
                    {{ view.consent === 'everyone' ? t('c_assistants.room_agreed', { agreed: s.agreed, members: view.members }) : '' }}</p>
                <p v-if="s.my_answer" class="muted">{{ s.my_answer === 'yes' ? t('c_assistants.room_my_yes') : t('c_assistants.room_my_no') }}</p>
                <div class="me-seg">
                    <Btn v-if="s.state === 'ready'" variant="primary" size="sm" @click="emit('ask', s.name)">{{ t('c_assistants.room_call', { name: s.name }) }}</Btn>
                    <Btn v-if="s.my_answer !== 'yes' && s.state !== 'changed'" variant="secondary" size="sm" :disabled="busy" @click="send('POST', `/${s.id}/answer`, { yes: true, terms: s.terms })">{{ t('c_assistants.room_yes') }}</Btn>
                    <Btn v-if="s.my_answer !== 'no'" variant="ghost" size="sm" :disabled="busy" @click="send('POST', `/${s.id}/answer`, { yes: false, terms: s.terms })">{{ t('c_assistants.room_no') }}</Btn>
                    <Btn v-if="s.can_confirm" variant="primary" size="sm" :disabled="busy" @click="send('PATCH', `/${s.id}`, { confirm: true })">{{ t('c_assistants.room_confirm') }}</Btn>
                    <Btn v-if="s.can_remove && asking !== s.id" variant="ghost" size="sm" icon="trash" :disabled="busy" @click="asking = s.id">{{ t('c_assistants.room_remove') }}</Btn>
                </div>
                <div v-if="asking === s.id" role="group" :aria-labelledby="`room-ast-del-${s.id}`" @keydown.esc="asking = ''">
                    <p :id="`room-ast-del-${s.id}`">{{ t('c_assistants.room_remove_ask', { name: s.name }) }}</p>
                    <div class="me-seg">
                        <Btn variant="danger" size="sm" :disabled="busy" @click="send('DELETE', `/${s.id}`)">{{ t('c_assistants.room_remove_yes') }}</Btn>
                        <Btn variant="secondary" size="sm" @click="asking = ''">{{ t('c_assistants.room_remove_no') }}</Btn>
                    </div>
                </div>
                <form v-if="view.can_set" class="room-ast-limit" @submit.prevent="send('PATCH', `/${s.id}`, { limit: Number(limits[s.id]) })">
                    <Field :label="t('c_assistants.room_limit')" :hint="s.mine ? '' : t('c_assistants.room_limit_lower')"><template #control="{ id, describedBy }"><input :id="id" v-model="limits[s.id]" type="number" min="1" :max="s.mine ? 200 : s.limit" required class="field-input" :aria-describedby="describedBy"></template></Field>
                    <Btn variant="secondary" size="sm" type="submit" :disabled="busy || Number(limits[s.id]) === s.limit">{{ t('c_assistants.room_limit_save') }}</Btn>
                </form>
            </li>
        </ul>
        <p v-if="view.seats.length" class="muted">{{ t('c_assistants.room_how') }} {{ t('c_assistants.room_no_note') }}</p>
        <p v-if="problem" role="alert" class="field-error">{{ problem }}</p>
        <p v-else-if="notice" role="status" class="muted">{{ notice }}</p>

        <template v-if="view.can_set">
            <div class="room-ast-rule">
                <p class="field-label">{{ t('c_assistants.room_consent') }}</p>
                <RadioGroup :model-value="view.consent" :label="t('c_assistants.room_consent')" :options="[{ value: 'admins', label: t('c_assistants.room_consent_admins'), disabled: busy }, { value: 'everyone', label: t('c_assistants.room_consent_everyone'), disabled: busy }]" @update:model-value="send('POST', '/rule', { consent: $event })" />
            </div>
            <p v-if="view.full" class="muted">{{ t('c_assistants.room_add_full') }}</p>
            <Btn v-else variant="secondary" size="sm" icon="plus" :aria-expanded="adding ? 'true' : 'false'" @click="adding = !adding">{{ t('c_assistants.room_add') }}</Btn>
            <div v-if="adding && !view.full">
                <p v-if="!view.mine_to_add.length">{{ t('c_assistants.room_add_none') }} <Link href="/workspace/jarvis?new=1">{{ t('c_assistants.room_add_make') }}</Link></p>
                <p v-else-if="!view.models.length">{{ t('c_assistants.room_add_no_model') }} <Link href="/assistant-keys">{{ t('c_assistants.room_add_connect') }}</Link></p>
                <form v-else class="me-form" @submit.prevent="add">
                    <Field :label="t('c_assistants.room_add_which')" required><template #control="{ id }">
                        <select :id="id" v-model="form.assistant_id" required class="select">
                            <option v-for="a in view.mine_to_add" :key="a.id" :value="a.id">{{ a.owner ? `${a.name} (${a.owner})` : a.name }}</option>
                        </select>
                    </template></Field>
                    <Field :label="t('c_assistants.room_add_name')" :hint="t('c_assistants.room_add_name_hint')"><template #control="{ id, describedBy }"><input :id="id" v-model="form.name" maxlength="60" class="field-input" :aria-describedby="describedBy" autocomplete="off"></template></Field>
                    <Field :label="t('c_assistants.room_add_model')" :hint="t('c_assistants.room_add_model_hint')" required><template #control="{ id, describedBy }">
                        <select :id="id" v-model="form.model" required class="select" :aria-describedby="describedBy">
                            <option v-for="m in view.models" :key="m.key" :value="m.key">{{ modelChoice(m, t) }}</option>
                        </select>
                    </template></Field>
                    <Field :label="t('c_assistants.room_limit')"><template #control="{ id }"><input :id="id" v-model="form.limit" type="number" min="1" max="200" class="field-input"></template></Field>
                    <p v-if="picked" class="muted">{{ picked.tools.length ? t('c_assistants.room_tools', { tools: listText(picked.tools) }) : t('c_assistants.room_tools_none') }}</p>
                    <div><Btn variant="primary" type="submit" :disabled="busy || !form.assistant_id || !form.model">{{ t('c_assistants.room_add_do') }}</Btn></div>
                </form>
            </div>
        </template>
    </section>
</template>

<style scoped>
.room-ast { display: grid; gap: var(--space-3); }
.room-ast-list { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--space-3); }
.room-ast-one { border-block-start: 1px solid var(--gov-border); padding-block-start: var(--space-3); display: grid; gap: var(--space-2); max-inline-size: 60rem; }
.room-ast-one p { margin: 0; overflow-wrap: anywhere; }
.room-ast-head { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); }
.room-ast-head .frame-chip { white-space: normal; }
.room-ast-limit { display: flex; flex-wrap: wrap; align-items: end; gap: var(--space-2); }
.room-ast-limit input { max-inline-size: 7rem; }
</style>
