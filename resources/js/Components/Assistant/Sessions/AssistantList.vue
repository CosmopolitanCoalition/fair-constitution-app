<script setup>
/**
 * W-1113: the list on the Assistants page. Pinned ones first, a search on the box, and the archive.
 * A row opens an assistant. The two small buttons of a row are the person's own marks.
 */
import { ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { ownerLine, rowIcon } from '@/lib/assistants.js';

const props = defineProps({
    /** The answer of GET /assistants/shelf. */
    shelf: { type: Object, required: true },
    /** The id of the open assistant, or 'main'. */
    current: { type: String, default: '' },
    find: { type: String, default: '' },
    archive: { type: Boolean, default: false },
    /** The household, organization or community whose assistants show. Empty for the person's own list. */
    heading: { type: String, default: '' },
    owned: { type: Boolean, default: false },
    busy: { type: Boolean, default: false },
});
const emit = defineEmits(['open', 'search', 'archive', 'mark']);
const { t } = useI18n();
const words = ref(props.find);
watch(() => props.find, (v) => { words.value = v; });
const icon = (a) => rowIcon(a, props.shelf.templates);
</script>

<template>
    <section class="frame-card ast-list" aria-labelledby="ast-list-h">
        <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="sparkles" size="sm" /></span><h2 id="ast-list-h" tabindex="-1">{{ heading || t(owned ? 'c_assistants.title' : 'c_assistants.list') }}</h2></div>
        <form class="ast-find" role="search" @submit.prevent="emit('search', words.trim())">
            <Field :label="t('c_assistants.search')"><template #control="{ id }"><input :id="id" v-model="words" type="search" maxlength="120" class="field-input" autocomplete="off"></template></Field>
            <div class="me-seg">
                <Btn variant="secondary" size="sm" type="submit" icon="search" :disabled="busy">{{ t('c_assistants.search_do') }}</Btn>
                <Btn v-if="find" variant="ghost" size="sm" :disabled="busy" @click="emit('search', '')">{{ t('c_assistants.search_clear') }}</Btn>
            </div>
        </form>

        <ul v-if="shelf.main && !archive && !find" class="frame-list">
            <li class="frame-row" :class="{ on: current === 'main' }">
                <Btn variant="row" class="ast-pick" :aria-current="current === 'main' ? 'true' : undefined" @click="emit('open', null)">
                    <Icon name="message-circle" size="sm" aria-hidden="true" />
                    <span class="frame-row-main"><span class="frame-row-t">{{ t('c_assistants.main') }}</span><span class="frame-row-s">{{ t('c_assistants.main_note') }}</span></span>
                </Btn>
            </li>
        </ul>
        <ul v-if="shelf.data.length" class="frame-list">
            <li v-for="a in shelf.data" :key="a.id" class="frame-row" :class="{ on: current === a.id }">
                <Btn variant="row" class="ast-pick" :aria-current="current === a.id ? 'true' : undefined" @click="emit('open', a)">
                    <Icon :name="icon(a)" size="sm" aria-hidden="true" />
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ a.title || a.name }}</span>
                        <span v-if="ownerLine(a.owner, t) || a.subject" class="frame-row-s">{{ ownerLine(a.owner, t) || a.subject }}</span>
                        <span v-if="a.pinned || a.keep === 'throwaway' || !a.can_talk" class="ast-tags">
                            <span v-if="a.pinned" class="frame-chip">{{ t('c_assistants.tag_pinned') }}</span>
                            <span v-if="a.keep === 'throwaway'" class="frame-chip">{{ t('c_assistants.tag_throwaway') }}</span>
                            <span v-if="!a.can_talk" class="frame-chip">{{ t(a.may_talk === 'nobody' ? 'c_assistants.tag_closed' : 'c_assistants.tag_read') }}</span>
                        </span>
                    </span>
                </Btn>
                <Btn v-if="!archive" variant="ghost" size="sm" class="car-hide" :disabled="busy" :pressed="!!a.pinned" @click="emit('mark', a, { pinned: !a.pinned })">
                    <Icon name="flag" size="sm" /><span class="visually-hidden">{{ t(a.pinned ? 'c_assistants.unpin' : 'c_assistants.pin', { name: a.title || a.name }) }}</span>
                </Btn>
                <Btn variant="ghost" size="sm" class="car-hide" :disabled="busy" @click="emit('mark', a, { archived: !archive })">
                    <Icon :name="archive ? 'undo' : 'folder'" size="sm" /><span class="visually-hidden">{{ t(archive ? 'c_assistants.restore' : 'c_assistants.archive', { name: a.title || a.name }) }}</span>
                </Btn>
            </li>
        </ul>
        <p v-if="!shelf.data.length && find" class="muted" role="status">{{ t('c_assistants.none_found') }}</p>
        <p v-else-if="!shelf.data.length && archive" class="muted">{{ t('c_assistants.none_archived') }}</p>
        <p v-else-if="!shelf.data.length && owned" class="muted">{{ t('c_assistants.none_owner') }}</p>
        <EmptyState v-else-if="!shelf.data.length" icon="sparkles" :title="t('c_assistants.none')" :body="t('c_assistants.none_body')" />
        <p v-if="shelf.more" class="muted">{{ t('c_assistants.more') }}</p>
        <Btn v-if="archive || shelf.archived" variant="ghost" size="sm" class="ast-archive" icon="folder" :disabled="busy" @click="emit('archive', !archive)">
            {{ archive ? t('c_assistants.archive_hide') : t('c_assistants.archive_show', { n: shelf.archived }) }}
        </Btn>
    </section>
</template>

<style scoped>
.ast-find { display: grid; gap: var(--space-2); margin-block-end: var(--space-3); }
.ast-list .frame-row { gap: var(--space-1); }
.ast-list .frame-row.on { box-shadow: inset 3px 0 0 var(--gov-gold); background: color-mix(in oklch, var(--gov-primary) 18%, var(--gov-surface)); border-radius: var(--radius-md); }
[dir="rtl"] .ast-list .frame-row.on { box-shadow: inset -3px 0 0 var(--gov-gold); }
[data-theme="hc"] .ast-list .frame-row.on { outline: 2px solid var(--gov-fg); }
.ast-pick { flex: 1; min-inline-size: 0; display: flex; align-items: center; gap: var(--space-2); text-align: start; background: none; border: 0; padding: var(--space-1) var(--space-2); color: inherit; font: inherit; cursor: pointer; min-block-size: var(--frame-target, 2.75rem); }
.ast-tags { display: flex; flex-wrap: wrap; gap: var(--space-1); }
.ast-archive { margin-block-start: var(--space-2); }
</style>
