<script setup>
/**
 * W-1114: the repost of one post of the archive or of the feed. The box shows what each connected
 * account would get: the text after the rules of that place, the files that go along and what is left
 * out. "Make the drafts" only fills the queue of outside posts: each draft still needs its approval.
 */
import { computed, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import PageSays from '@/Components/Social/PageSays.vue';
import { ask, isoFromLocal, withQuery } from '@/lib/socialPages.js';
import { useSocialPage } from '@/composables/useSocialPage.js';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({ source: { type: String, required: true }, post: { type: String, required: true } });
const emit = defineEmits(['close']);
const { t } = useI18n();
const fmt = useLocaleFormat();
const { busy, error, notice, problems, run } = useSocialPage();
const look = ref(null), chosen = ref([]), at = ref(''), repeats = ref([]), made = ref([]), head = ref(null);
const keyOf = (x) => `${x.account_kind}:${x.account_ref}`;
const targets = computed(() => look.value?.targets || []);
const queueHref = computed(() => withQuery('/workspace/posts', { owner: look.value?.source?.owner && look.value.source.owner !== 'me' ? look.value.source.owner : '' }));

async function read() {
    const j = await run(() => ask(withQuery('/posts/repost', { source: props.source, post: props.post, publish_at: isoFromLocal(at.value) })));
    if (j) look.value = j;
}
async function make(again = false) {
    const targetsOut = targets.value.filter((x) => chosen.value.includes(keyOf(x))).map((x) => ({ account_kind: x.account_kind, account_ref: x.account_ref }));
    const said = await run(async () => {
        try {
            return await ask('/posts/repost', 'POST', { source: props.source, post: props.post, publish_at: isoFromLocal(at.value), again, targets: targetsOut });
        } catch (e) {
            if (e.status === 409) repeats.value = (e.data.repeats || []).map((r) => r.message || r);
            throw e;
        }
    });
    if (said) { made.value = said.posts || []; repeats.value = []; notice.value = t('c_outsocial.rp_made', { n: made.value.length }); }
}
onMounted(() => { head.value?.focus?.(); read(); });
</script>

<template>
    <section class="so-repost" :aria-label="t('c_outsocial.rp_title')">
        <div class="so-repost-head"><h3 ref="head" tabindex="-1">{{ t('c_outsocial.rp_title') }}</h3>
            <Btn variant="ghost" size="sm" icon="x" @click="emit('close')">{{ t('c_outsocial.close') }}</Btn></div>
        <p class="muted">{{ t('c_outsocial.rp_intro') }}</p>
        <PageSays :notice="notice" :error="error" :problems="problems" />
        <p v-if="!look && busy" role="status" class="muted">{{ t('c_outsocial.loading') }}</p>
        <div v-if="made.length" class="frame-card-foot"><Link :href="queueHref" class="btn btn--primary">{{ t('c_outsocial.rp_open_queue') }}</Link></div>
        <template v-else-if="look">
            <p v-for="n in look.notes || []" :key="n" class="muted">{{ n }}</p>
            <p v-if="!targets.length">{{ t('c_outsocial.rp_none') }} <Link href="/connections/services">{{ t('c_outsocial.connect') }}</Link></p>
            <form v-else class="so-repost-form" @submit.prevent="make(false)">
                <fieldset>
                    <legend>{{ t('c_outsocial.rp_where') }}</legend>
                    <ul class="frame-list">
                        <li v-for="x in targets" :key="keyOf(x)" class="frame-row so-target">
                            <div class="me-row-check"><label class="checkbox"><input v-model="chosen" type="checkbox" :value="keyOf(x)">
                                <span class="frame-row-main"><span class="frame-row-t">{{ x.label || x.platform_name }}</span><span class="frame-row-s">{{ x.goes_to || x.platform_name }}</span></span></label></div>
                            <div class="so-target-facts">
                                <p v-if="x.repeat" class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ x.repeat.message }}</p>
                                <p v-if="x.text_cut" class="frame-row-s">{{ t('c_outsocial.rp_cut', { from: fmt.number(x.text_cut.from), to: fmt.number(x.text_cut.to) }, x.text_cut.from) }}</p>
                                <p class="frame-row-s">{{ t('c_outsocial.rp_files', { n: (x.files || []).length }) }}</p>
                                <p v-for="f in x.left_out || []" :key="f.id || f.name" class="frame-row-s">{{ t('c_outsocial.rp_left_out', { name: f.name, why: (f.why || []).join(' ') }) }}</p>
                                <p v-if="!x.has_sender" class="frame-row-s">{{ t('c_outsocial.rp_no_sender') }}</p>
                                <ul v-if="(x.problems || []).length" class="so-problems"><li v-for="p in x.problems" :key="p">{{ p }}</li></ul>
                                <details><summary>{{ t('c_outsocial.rp_text') }}</summary><p class="me-prose">{{ x.text || t('c_outsocial.no_text') }}</p></details>
                            </div>
                        </li>
                    </ul>
                </fieldset>
                <Field :label="t('c_outsocial.rp_when')" :hint="t('c_outsocial.rp_when_hint')">
                    <template #control="{ id, describedBy }"><input :id="id" v-model="at" type="datetime-local" class="field-input" :aria-describedby="describedBy" @change="read"></template>
                </Field>
                <div v-if="repeats.length" role="alert">
                    <ul><li v-for="r in repeats" :key="r">{{ r }}</li></ul>
                    <Btn variant="secondary" :disabled="busy" @click="make(true)">{{ t('c_outsocial.rp_again') }}</Btn>
                </div>
                <div><Btn type="submit" variant="primary" :disabled="busy || !chosen.length">{{ t('c_outsocial.rp_make') }}</Btn></div>
            </form>
        </template>
    </section>
</template>

<style scoped>
.so-repost, .so-repost-form { display: grid; gap: var(--space-3); min-inline-size: 0; }
.so-repost { padding: var(--space-3); border-inline-start: 3px solid var(--gov-gold); }
.so-repost-head { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: var(--space-2); }
.so-repost h3 { margin: 0; font-size: var(--text-lg); }
.so-repost p { margin: 0; }
fieldset { border: 0; margin: 0; padding: 0; min-inline-size: 0; }
.so-target { flex-wrap: wrap; align-items: flex-start; }
.so-target-facts { display: grid; gap: var(--space-1); flex: 1 1 16rem; min-inline-size: 0; }
.so-problems { margin: 0; padding-inline-start: var(--space-4); }
summary { min-block-size: 2.75rem; display: flex; align-items: center; cursor: pointer; }
</style>
