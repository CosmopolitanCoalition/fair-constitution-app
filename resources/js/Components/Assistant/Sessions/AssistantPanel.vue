<script setup>
/**
 * W-1113: the side panel of the open assistant: how it is set, what it remembers, how long the
 * conversation is, its summaries, and its people. A person who does not manage the assistant reads
 * all of it and changes nothing. The box decides every right again on each request.
 */
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import ToolPicker from '@/Components/Assistant/Sessions/ToolPicker.vue';
import AssistantMemories from '@/Components/Assistant/Sessions/AssistantMemories.vue';
import AssistantPeople from '@/Components/Assistant/Sessions/AssistantPeople.vue';
import AssistantSize from '@/Components/Assistant/Sessions/AssistantSize.vue';
import { brainChoices } from '@/lib/savedChat';
import { groupLabel, setupChanges, setupForm, sharedBrainChoices } from '@/lib/assistants.js';
import { wapi } from '@/lib/workspaceApi';

const props = defineProps({
    thread: { type: Object, required: true },
    shelf: { type: Object, required: true },
});
/* changed: read the open conversation again. gone: the assistant or the conversation was deleted. */
const emit = defineEmits(['changed', 'gone', 'open']);
const { t } = useI18n();
const busy = ref(false), error = ref(''), notice = ref(''), asking = ref('');

const a = computed(() => props.thread.assistant);
const c = computed(() => props.thread.conversation);
const personal = computed(() => !a.value || a.value.owner.kind === 'person');
const manages = computed(() => !a.value || a.value.can_manage);
const brainNow = computed(() => (personal.value ? props.thread.brain : a.value.brain || ''));
const blank = () => (a.value ? setupForm(a.value, brainNow.value) : { directive: props.thread.directive, brain: props.thread.brain });
const form = ref(blank());
const title = ref(c.value?.title || '');
// A new assistant or a new answer of the box fills the form again.
watch(() => props.thread, () => { form.value = blank(); title.value = c.value?.title || ''; asking.value = ''; });

const brains = computed(() => (personal.value ? brainChoices(props.shelf.brains || [], form.value.brain, t) : sharedBrainChoices(props.shelf.shared_brains, t)));
const groups = computed(() => props.shelf.groups?.[a.value?.owner.kind] || { may_read: [], may_talk: [] });

async function run(action, said = '') {
    busy.value = true; error.value = ''; notice.value = '';
    try { await action(); notice.value = said; } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const save = () => run(async () => {
    if (props.thread.main) {
        const body = { role_text: form.value.directive || null };
        // The model is sent only when it changed, so a chat whose connection is gone can still get a new role.
        if (form.value.brain !== props.thread.brain) body.brain = form.value.brain || null;
        await wapi(`/conversations/${c.value.id}`, 'PATCH', body);
    } else {
        const body = setupChanges(a.value, form.value, brainNow.value);
        if (Object.keys(body).length) await wapi(`/assistants/${a.value.id}`, 'PATCH', body);
    }
    emit('changed');
}, t('c_assistants.saved'));
const saveTitle = () => run(async () => {
    await wapi(props.thread.main ? `/conversations/${c.value.id}` : `/assistant-conversations/${c.value.id}`, 'PATCH', { title: title.value.trim() });
    emit('changed');
}, t('c_assistants.saved'));
const removeChat = () => run(async () => {
    await wapi(props.thread.main ? `/conversations/${c.value.id}` : `/assistant-conversations/${c.value.id}`, 'DELETE');
    emit('gone', 'conversation');
});
const remove = () => run(async () => { await wapi(`/assistants/${a.value.id}`, 'DELETE'); emit('gone', 'assistant'); });
</script>

<template>
    <section class="frame-card ast-panel" aria-labelledby="ast-panel-h">
        <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="sliders" size="sm" /></span><h2 id="ast-panel-h" tabindex="-1">{{ t('c_assistants.panel_open') }}</h2></div>

        <details open class="ast-part">
            <summary>{{ t('c_assistants.setup') }}</summary>
            <form class="me-form" @submit.prevent="save">
                <template v-if="a">
                    <Field :label="t('c_assistants.name')"><template #control="{ id }"><input :id="id" v-model="form.name" maxlength="120" class="field-input" :disabled="!manages" autocomplete="off"></template></Field>
                    <Field :label="t('c_assistants.subject')" :hint="t('c_assistants.subject_hint')"><template #control="{ id, describedBy }"><input :id="id" v-model="form.subject" maxlength="200" class="field-input" :aria-describedby="describedBy" :disabled="!manages" autocomplete="off"></template></Field>
                </template>
                <Field :label="t('c_assistants.directive')" :hint="t('c_assistants.directive_hint')"><template #control="{ id, describedBy }"><textarea :id="id" v-model="form.directive" rows="5" maxlength="2000" class="field-input" :aria-describedby="describedBy" :disabled="!manages"></textarea></template></Field>
                <ToolPicker v-if="a" v-model:every="form.every" v-model:tools="form.tools" :toolkits="shelf.toolkits || []" :shared="!personal" :disabled="!manages" />
                <Field :label="t('c_assistants.model')"><template #control="{ id }">
                    <select :id="id" v-model="form.brain" class="select" :disabled="!manages">
                        <option value="">{{ personal ? t('c_personal.jarvis_brain_follow') : t('c_assistants.model_follow') }}</option>
                        <option v-for="b in brains" :key="b.key" :value="b.key">{{ b.label }}</option>
                    </select>
                </template></Field>
                <template v-if="!personal">
                    <Field v-for="right in ['may_read', 'may_talk']" :key="right" :label="t(`c_assistants.${right}`)"><template #control="{ id }">
                        <select :id="id" v-model="form[right]" class="select" :disabled="!manages || groups[right].length < 2">
                            <option v-for="g in groups[right].length ? groups[right] : [form[right]]" :key="g" :value="g">{{ groupLabel(g, t) }}</option>
                        </select>
                    </template></Field>
                </template>
                <div v-if="manages"><Btn variant="primary" type="submit" :disabled="busy">{{ t('c_assistants.save') }}</Btn></div>
            </form>
            <div v-if="a && a.can_manage" class="ast-danger">
                <Btn v-if="asking !== 'assistant'" variant="ghost" size="sm" icon="trash" :disabled="busy" @click="asking = 'assistant'">{{ t('c_assistants.delete') }}</Btn>
                <div v-else role="group" aria-labelledby="ast-del-q" @keydown.esc="asking = ''">
                    <p id="ast-del-q">{{ t('c_assistants.delete_ask', { name: a.name || c?.title || t('c_assistants.assistant') }) }}</p>
                    <div class="me-seg">
                        <Btn variant="danger" size="sm" :disabled="busy" @click="remove">{{ t('c_assistants.delete_yes') }}</Btn>
                        <Btn variant="secondary" size="sm" @click="asking = ''">{{ t('c_assistants.delete_no') }}</Btn>
                    </div>
                </div>
            </div>
        </details>

        <details v-if="a" class="ast-part">
            <summary>{{ t('c_assistants.memories') }}</summary>
            <p v-if="a.keep === 'throwaway'" class="muted">{{ t('c_assistants.memories_throwaway') }}</p>
            <p v-else-if="personal && !a.name" class="muted">{{ t('c_assistants.memories_unnamed') }}</p>
            <AssistantMemories v-else :key="a.id" :assistant="a" />
        </details>

        <details v-if="thread.meter && thread.meter.ready" class="ast-part">
            <summary>{{ t('c_assistants.size') }}</summary>
            <AssistantSize :thread="thread" :may-delete="personal" @changed="emit('changed')" />
        </details>

        <details v-if="c" class="ast-part">
            <summary>{{ t('c_assistants.this_chat') }}</summary>
            <form v-if="c.can_manage || (c.started_by_me && c.can_talk)" class="me-form" @submit.prevent="saveTitle">
                <Field :label="t('c_assistants.chat_title')"><template #control="{ id }"><input :id="id" v-model="title" required maxlength="120" class="field-input" autocomplete="off"></template></Field>
                <div><Btn variant="secondary" size="sm" type="submit" :disabled="busy || !title.trim()">{{ t('c_assistants.save') }}</Btn></div>
            </form>
            <div v-if="c.can_manage && !(a && a.public_record)" class="ast-danger">
                <Btn v-if="asking !== 'chat'" variant="ghost" size="sm" icon="trash" :disabled="busy" @click="asking = 'chat'">{{ t('c_assistants.chat_delete') }}</Btn>
                <div v-else role="group" aria-labelledby="ast-delc-q" @keydown.esc="asking = ''">
                    <p id="ast-delc-q">{{ t('c_assistants.chat_delete_ask') }}</p>
                    <div class="me-seg">
                        <Btn variant="danger" size="sm" :disabled="busy" @click="removeChat">{{ t('c_assistants.delete_yes') }}</Btn>
                        <Btn variant="secondary" size="sm" @click="asking = ''">{{ t('c_assistants.delete_no') }}</Btn>
                    </div>
                </div>
            </div>
        </details>

        <details v-if="!personal" class="ast-part">
            <summary>{{ t('c_assistants.people') }}</summary>
            <AssistantPeople :key="a.id" :thread="thread" @changed="emit('changed')" @open="emit('open', $event)" />
        </details>

        <p v-if="notice" class="muted" role="status">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </section>
</template>

<style>
.ast-part { border-block-start: 1px solid var(--gov-border); padding-block: var(--space-2); }
.ast-part > summary { cursor: pointer; font-weight: 600; min-block-size: var(--frame-target, 2.75rem); display: flex; align-items: center; gap: var(--space-2); }
.ast-part > summary::before { content: '+'; inline-size: 1em; text-align: center; }
.ast-part[open] > summary::before { content: '-'; }
.ast-danger { margin-block-start: var(--space-3); }
</style>
