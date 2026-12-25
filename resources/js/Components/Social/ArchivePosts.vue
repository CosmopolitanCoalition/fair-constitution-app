<script setup>
/**
 * W-1114: the archived posts, newest first, with their files. The owner chooses who reads each one,
 * posts it again, or removes it. A private message and the text of another person stay with the owner.
 */
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import PageSays from '@/Components/Social/PageSays.vue';
import RepostPanel from '@/Components/Social/RepostPanel.vue';
import { ask, platformName, withQuery } from '@/lib/socialPages.js';
import { useSocialPage } from '@/composables/useSocialPage.js';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({ owner: { type: String, required: true }, fresh: { type: Number, default: 0 } });
const { t } = useI18n();
const fmt = useLocaleFormat();
const { busy, error, notice, problems, run } = useSocialPage();
const list = ref(null), filter = ref({ platform: '', kind: '', q: '' }), again = ref(''), clearing = ref(false), gone = ref(0);
const KINDS = ['post', 'video', 'story', 'answer', 'message'];
const have = computed(() => Object.entries(list.value?.have || {}));
const total = computed(() => have.value.reduce((n, [, c]) => n + c, 0));
const filtered = computed(() => Object.values(filter.value).some(Boolean));

const url = (cursor = '') => withQuery('/posts/archive', { owner: props.owner, ...filter.value, cursor });
const load = () => run(async () => { list.value = await ask(url()); again.value = ''; });
const more = () => run(async () => { const j = await ask(url(list.value.next)); list.value = { ...j, data: [...list.value.data, ...j.data] }; });
onMounted(load);
watch(() => [props.owner, props.fresh], load);

const open = (p, visibility) => run(async () => {
    const j = await ask(`/posts/archive/${p.id}`, 'PUT', { visibility });
    list.value.data = list.value.data.map((x) => (x.id === p.id ? j : x));
    return j;
}).then((j) => { if (j) notice.value = j.files_left > 0 ? t('c_outsocial.po_opened_left', { n: j.files_left }) : t('c_outsocial.po_opened'); });
const remove = (p) => run(async () => { await ask(`/posts/archive/${p.id}`, 'DELETE'); list.value = await ask(url()); }, t('c_outsocial.po_removed'));
/** The box removes some at a time and says when more is left. */
async function clear() {
    gone.value = 0;
    const ok = await run(async () => {
        let j;
        do {
            j = await ask('/posts/archive', 'DELETE', { owner: props.owner, platform: filter.value.platform });
            gone.value += j.removed;
        } while (j.more && j.removed > 0);
        list.value = await ask(url());
    });
    clearing.value = false;
    if (ok) notice.value = t('c_outsocial.po_cleared', { n: fmt.number(gone.value) });
}
</script>

<template>
    <section class="frame-card" aria-labelledby="so-posts">
        <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="list-checks" size="sm" /></span><h2 id="so-posts">{{ t('c_outsocial.po_title') }}</h2></div>
        <form class="me-form-pair" role="search" :aria-label="t('c_outsocial.po_find')" @submit.prevent="load">
            <Field :label="t('c_outsocial.po_words')"><template #control="{ id }"><input :id="id" v-model="filter.q" type="search" class="field-input" maxlength="200"></template></Field>
            <Field :label="t('c_outsocial.po_from')"><template #control="{ id }"><select :id="id" v-model="filter.platform" class="select" @change="load">
                <option value="">{{ t('c_outsocial.po_all', { n: fmt.number(total) }) }}</option>
                <option v-for="[p, n] in have" :key="p" :value="p">{{ t('c_outsocial.po_count', { name: platformName(t, p), n: fmt.number(n) }) }}</option>
            </select></template></Field>
            <Field :label="t('c_outsocial.po_kind')"><template #control="{ id }"><select :id="id" v-model="filter.kind" class="select" @change="load">
                <option value="">{{ t('c_outsocial.po_kind_all') }}</option>
                <option v-for="k in KINDS" :key="k" :value="k">{{ t(`c_outsocial.po_kind_${k}`) }}</option>
            </select></template></Field>
            <div class="so-find"><Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_outsocial.find') }}</Btn></div>
        </form>
        <PageSays :notice="notice" :error="error" :problems="problems" />
        <p v-if="!list && busy" role="status" class="muted">{{ t('c_outsocial.loading') }}</p>
        <template v-if="list">
            <EmptyState v-if="!list.data.length" icon="folder" :title="filtered ? t('c_outsocial.po_no_match') : t('c_outsocial.po_none')" :body="filtered ? '' : t('c_outsocial.po_none_body')" />
            <ul v-else class="frame-list">
                <li v-for="p in list.data" :key="p.id" class="frame-row so-post">
                    <article :aria-label="t('c_outsocial.po_one', { name: platformName(t, p.platform), when: fmt.date(p.posted_at) })">
                        <div class="so-line">
                            <span class="frame-row-t">{{ platformName(t, p.platform) }}</span>
                            <span class="frame-chip frame-chip--muted">{{ t(`c_outsocial.po_kind_${p.kind}`) }}</span>
                            <span v-if="list.can_manage" class="frame-chip" :class="p.visibility === 'owner' ? 'frame-chip--muted' : 'frame-chip--info'"><Icon :name="p.visibility === 'public' ? 'globe' : p.visibility === 'members' ? 'users' : 'lock'" size="sm" />{{ t(`c_outsocial.po_see_${p.visibility}`) }}</span>
                            <span class="frame-row-s">{{ fmt.dateTime(p.posted_at) }}<template v-if="p.place"> · {{ p.place }}</template></span>
                        </div>
                        <p v-if="p.by_other" class="frame-row-s">{{ p.author ? t('c_outsocial.po_by', { name: p.author }) : t('c_outsocial.po_by_other') }}</p>
                        <h3 v-if="p.title">{{ p.title }}</h3>
                        <p v-if="p.text" class="me-prose">{{ p.text }}</p>
                        <ul v-if="p.files.length" class="so-files">
                            <li v-for="f in p.files" :key="f.id">
                                <img v-if="f.url && f.kind === 'picture'" :src="f.url" :alt="f.description || t('c_outsocial.po_picture')" loading="lazy">
                                <video v-else-if="f.url && f.kind === 'video'" :src="f.url" controls preload="none" :aria-label="f.description || f.name || t('c_outsocial.po_video')"></video>
                                <audio v-else-if="f.url" :src="f.url" controls preload="none" :aria-label="f.description || f.name || t('c_outsocial.po_sound')"></audio>
                                <span v-else class="frame-row-s">{{ t(['waiting', 'fetch'].includes(f.state) ? 'c_outsocial.po_file_waits' : f.state === 'link' ? 'c_outsocial.po_file_link' : 'c_outsocial.po_file_none', { name: f.name || t('c_outsocial.po_file') }) }}
                                    <a v-if="/^https:/.test(f.link || '')" :href="f.link" target="_blank" rel="noopener">{{ t('c_outsocial.po_file_there') }}</a></span>
                            </li>
                        </ul>
                        <div class="frame-card-foot">
                            <a v-if="/^https:/.test(p.link || '')" :href="p.link" target="_blank" rel="noopener" class="btn btn--ghost btn--sm"><Icon name="external-link" size="sm" />{{ t('c_outsocial.at_service', { name: platformName(t, p.platform) }) }}</a>
                            <template v-if="list.can_manage">
                                <select v-if="p.can_open" class="select so-see" :value="p.visibility" :disabled="busy" :aria-label="t('c_outsocial.po_see')" @change="open(p, $event.target.value)">
                                    <option v-for="v in list.choices" :key="v" :value="v">{{ t(`c_outsocial.po_see_${v}`) }}</option>
                                </select>
                                <Btn v-if="p.can_open" variant="secondary" size="sm" :disabled="busy" :aria-expanded="again === p.id" @click="again = again === p.id ? '' : p.id">{{ t('c_outsocial.rp_title') }}</Btn>
                                <Btn variant="ghost" size="sm" :disabled="busy" @click="remove(p)">{{ t('c_outsocial.remove') }}</Btn>
                            </template>
                        </div>
                        <RepostPanel v-if="again === p.id" source="archive" :post="p.id" @close="again = ''" />
                    </article>
                </li>
            </ul>
            <div class="frame-card-foot">
                <Btn v-if="list.next" variant="secondary" :disabled="busy" @click="more">{{ t('c_outsocial.more') }}</Btn>
                <Btn v-if="list.can_manage && filter.platform && !clearing" variant="ghost" :disabled="busy" @click="clearing = true">{{ t('c_outsocial.po_clear', { name: platformName(t, filter.platform) }) }}</Btn>
            </div>
            <div v-if="clearing" role="group" :aria-label="t('c_outsocial.po_clear', { name: platformName(t, filter.platform) })" class="so-clear">
                <p>{{ t('c_outsocial.po_clear_ask', { name: platformName(t, filter.platform) }) }}</p>
                <div class="frame-card-foot"><Btn variant="danger" :disabled="busy" @click="clear">{{ t('c_outsocial.po_clear_do') }}</Btn><Btn variant="secondary" :disabled="busy" @click="clearing = false">{{ t('c_outsocial.keep') }}</Btn></div>
            </div>
        </template>
    </section>
</template>

<style scoped>
.so-post { display: block; padding-block: var(--space-3); }
.so-post article { display: grid; gap: var(--space-2); min-inline-size: 0; }
.so-post :is(p, h3) { margin: 0; }
.so-post h3 { font-size: var(--text-base); }
.so-line { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; }
.so-files { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--space-2); grid-template-columns: repeat(auto-fill, minmax(min(100%, 12rem), 1fr)); }
.so-files :is(img, video) { inline-size: 100%; block-size: auto; border-radius: var(--radius-sm); }
.so-files audio { inline-size: 100%; }
.so-see { inline-size: auto; max-inline-size: 100%; }
.so-find { align-self: end; }
.so-clear { border-inline-start: 3px solid var(--gov-border); padding-inline-start: var(--space-3); }
</style>
