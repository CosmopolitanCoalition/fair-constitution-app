<script setup>
/** The rules every assistant of the person reads first, and the decisions they made. Both live in the notes. */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { wapi } from '@/lib/workspaceApi';

const { t } = useI18n();
const guide = ref([]), decision = ref([]), add = ref(''), busy = ref(false), error = ref('');
async function run(action) {
    busy.value = true; error.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
async function load() {
    guide.value = (await wapi('/notes?section=guide')).data;
    decision.value = (await wapi('/notes?section=decision&limit=20')).data;
}
onMounted(() => run(load));
const save = () => run(async () => { await wapi('/notes', 'POST', { section: 'guide', body: add.value }); add.value = ''; await load(); });
</script>

<template>
    <section class="frame-card" aria-labelledby="ast-rules-h">
        <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="book-open" size="sm" /></span><h2 id="ast-rules-h">{{ t('c_assistants.rules') }}</h2></div>
        <p class="muted">{{ t('c_personal.jarvis_memory_body') }}</p>
        <div class="frame-grid">
            <div>
                <h3 class="ast-h3">{{ t('c_personal.jarvis_guide') }}</h3>
                <p v-if="!guide.length" class="muted">{{ t('c_personal.notes_none') }}</p>
                <ul v-else class="frame-list"><li v-for="g in guide" :key="g.id" class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ g.body }}</span></span></li></ul>
                <form class="me-form" @submit.prevent="save">
                    <Field :label="t('c_personal.jarvis_guide_add')"><template #control="{ id }"><input :id="id" v-model="add" required maxlength="500" class="field-input"></template></Field>
                    <div><Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.notes_save') }}</Btn></div>
                </form>
            </div>
            <div>
                <h3 class="ast-h3">{{ t('c_personal.notes_s_decision') }}</h3>
                <p v-if="!decision.length" class="muted">{{ t('c_personal.notes_none') }}</p>
                <ul v-else class="frame-list"><li v-for="d in decision" :key="d.id" class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ d.title || d.body }}</span><span v-if="d.title" class="frame-row-s">{{ d.body }}</span></span></li></ul>
            </div>
        </div>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </section>
</template>

<style scoped>
.ast-h3 { font-size: var(--text-base); margin: 0 0 var(--space-2); }
</style>
