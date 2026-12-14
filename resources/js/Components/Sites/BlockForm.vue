<script setup>
/**
 * Lane sites (W-0748): the form of one block in the site editor. It shows the fields of the
 * block's kind and changes the block in place. The node checks every value when the page is saved.
 * A lane that adds a kind adds one section here and one entry in blockKinds.js.
 * Lane long-posts (W-0749) added the sections "quote" and "blog" at the end.
 */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';

const block = defineModel('block', { type: Object, required: true });
const props = defineProps({ files: { type: Array, default: () => [] }, pages: { type: Array, default: () => [] }, uid: { type: String, required: true } });
const { t } = useI18n();
const d = computed(() => block.value.data);
const id = (part) => `sit-${props.uid}-${part}`;

/* A button links to a page of the site (page:<name>) or to a web or email address. */
const linkTarget = computed({
    get: () => (String(d.value.href || '').startsWith('page:') ? d.value.href : 'address'),
    set: (v) => { d.value.href = v === 'address' ? '' : v; },
});

/* The pictures of a picture set, as a list of chosen file ids. */
const inSet = (fileId) => (d.value.items || []).some((i) => i.file === fileId);
function toggleSet(fileId, on) {
    const items = (d.value.items || []).filter((i) => i.file !== fileId);
    if (on) items.push({ file: fileId, alt: '' });
    d.value.items = items;
}
const fileName = (fileId) => props.files.find((f) => f.id === fileId)?.name || '';
</script>

<template>
    <div class="sit-block-form">
        <template v-if="block.kind === 'heading'">
            <Field :id="id('text')" :label="t('c_personal.sit_f_heading')"><template #control="{ id: fid }"><input :id="fid" v-model="d.text" type="text" maxlength="160" class="field-input"></template></Field>
            <Field :id="id('level')" :label="t('c_personal.sit_f_level')"><template #control="{ id: fid }"><select :id="fid" v-model.number="d.level" class="select">
                <option :value="2">{{ t('c_personal.sit_level_large') }}</option>
                <option :value="3">{{ t('c_personal.sit_level_small') }}</option>
            </select></template></Field>
        </template>

        <template v-else-if="block.kind === 'text'">
            <Field :id="id('source')" :label="t('c_personal.sit_f_text')" :hint="t('c_personal.sit_marks_hint')"><template #control="{ id: fid }"><textarea :id="fid" v-model="d.source" rows="6" maxlength="5000" class="field-input"></textarea></template></Field>
        </template>

        <template v-else-if="block.kind === 'picture'">
            <p v-if="files.length === 0" class="muted">{{ t('c_personal.sit_no_pictures_yet') }}</p>
            <Field :id="id('file')" :label="t('c_personal.sit_f_picture')"><template #control="{ id: fid }"><select :id="fid" v-model="d.file" class="select">
                <option value="">{{ t('c_personal.sit_choose') }}</option>
                <option v-for="f in files" :key="f.id" :value="f.id">{{ f.name }}</option>
            </select></template></Field>
            <Field :id="id('alt')" :label="t('c_personal.sit_f_alt')" :hint="t('c_personal.sit_alt_hint')"><template #control="{ id: fid }"><input :id="fid" v-model="d.alt" type="text" maxlength="200" class="field-input"></template></Field>
            <Field :id="id('caption')" :label="t('c_personal.sit_f_caption')"><template #control="{ id: fid }"><input :id="fid" v-model="d.caption" type="text" maxlength="200" class="field-input"></template></Field>
        </template>

        <template v-else-if="block.kind === 'pictures'">
            <p v-if="files.length === 0" class="muted">{{ t('c_personal.sit_no_pictures_yet') }}</p>
            <fieldset v-else>
                <legend>{{ t('c_personal.sit_f_pictures') }}</legend>
                <CheckboxField v-for="f in files" :key="f.id" :model-value="inSet(f.id)" @update:model-value="toggleSet(f.id, $event)">{{ f.name }}</CheckboxField>
            </fieldset>
            <Field v-for="(item, i) in d.items || []" :id="id(`alt-${i}`)" :key="item.file" :label="t('c_personal.sit_f_alt_of', { name: fileName(item.file) })"><template #control="{ id: fid }"><input :id="fid" v-model="item.alt" type="text" maxlength="200" class="field-input"></template></Field>
        </template>

        <template v-else-if="block.kind === 'button'">
            <Field :id="id('label')" :label="t('c_personal.sit_f_button_words')"><template #control="{ id: fid }"><input :id="fid" v-model="d.label" type="text" maxlength="60" class="field-input"></template></Field>
            <Field :id="id('target')" :label="t('c_personal.sit_f_link_to')"><template #control="{ id: fid }"><select :id="fid" v-model="linkTarget" class="select">
                <option value="address">{{ t('c_personal.sit_link_address') }}</option>
                <option v-for="p in pages" :key="p.id" :value="`page:${p.slug}`">{{ t('c_personal.sit_link_page', { title: p.title }) }}</option>
            </select></template></Field>
            <Field v-if="linkTarget === 'address'" :id="id('href')" :label="t('c_personal.sit_f_address')" :hint="t('c_personal.sit_address_hint')"><template #control="{ id: fid }"><input :id="fid" v-model="d.href" type="text" inputmode="url" maxlength="500" spellcheck="false" class="field-input"></template></Field>
        </template>

        <template v-else-if="block.kind === 'columns'">
            <div v-for="side in ['left', 'right']" :key="side">
                <h5>{{ t(`c_personal.sit_column_${side}`) }}</h5>
                <Field :id="id(`${side}-heading`)" :label="t('c_personal.sit_f_heading')"><template #control="{ id: fid }"><input :id="fid" v-model="d[side].heading" type="text" maxlength="160" class="field-input"></template></Field>
                <Field :id="id(`${side}-source`)" :label="t('c_personal.sit_f_text')" :hint="t('c_personal.sit_marks_hint')"><template #control="{ id: fid }"><textarea :id="fid" v-model="d[side].source" rows="4" maxlength="3000" class="field-input"></textarea></template></Field>
            </div>
        </template>

        <template v-else-if="block.kind === 'posts'">
            <p class="muted">{{ t('c_personal.sit_posts_note') }}</p>
            <Field :id="id('title')" :label="t('c_personal.sit_f_block_title')"><template #control="{ id: fid }"><input :id="fid" v-model="d.title" type="text" maxlength="120" class="field-input"></template></Field>
            <Field :id="id('count')" :label="t('c_personal.sit_f_count')"><template #control="{ id: fid }"><input :id="fid" v-model.number="d.count" type="number" min="1" max="20" class="field-input"></template></Field>
        </template>

        <template v-else-if="block.kind === 'media'">
            <p class="muted">{{ t('c_personal.sit_media_note') }}</p>
            <Field :id="id('title')" :label="t('c_personal.sit_f_block_title')"><template #control="{ id: fid }"><input :id="fid" v-model="d.title" type="text" maxlength="120" class="field-input"></template></Field>
        </template>

        <template v-else-if="block.kind === 'profile'">
            <Field :id="id('name')" :label="t('c_personal.sit_f_name')"><template #control="{ id: fid }"><input :id="fid" v-model="d.name" type="text" maxlength="120" class="field-input"></template></Field>
            <Field :id="id('about')" :label="t('c_personal.sit_f_about')"><template #control="{ id: fid }"><textarea :id="fid" v-model="d.text" rows="3" maxlength="600" class="field-input"></textarea></template></Field>
            <Field :id="id('file')" :label="t('c_personal.sit_f_picture')"><template #control="{ id: fid }"><select :id="fid" v-model="d.file" class="select">
                <option value="">{{ t('c_personal.sit_no_picture') }}</option>
                <option v-for="f in files" :key="f.id" :value="f.id">{{ f.name }}</option>
            </select></template></Field>
        </template>

        <template v-else-if="block.kind === 'contact'">
            <Field :id="id('type')" :label="t('c_personal.sit_f_contact_kind')"><template #control="{ id: fid }"><select :id="fid" v-model="d.type" class="select">
                <option v-for="k in ['email', 'phone', 'web', 'text']" :key="k" :value="k">{{ t(`c_personal.sit_contact_${k}`) }}</option>
            </select></template></Field>
            <Field :id="id('label')" :label="t('c_personal.sit_f_contact_label')"><template #control="{ id: fid }"><input :id="fid" v-model="d.label" type="text" maxlength="60" class="field-input"></template></Field>
            <Field :id="id('value')" :label="t('c_personal.sit_f_contact_value')"><template #control="{ id: fid }"><input :id="fid" v-model="d.value" type="text" maxlength="200" spellcheck="false" class="field-input"></template></Field>
        </template>

        <p v-else-if="block.kind === 'divider'" class="muted">{{ t('c_personal.sit_divider_note') }}</p>

        <template v-else-if="block.kind === 'quote'">
            <Field :id="id('quote')" :label="t('c_personal.lpo_f_quote')"><template #control="{ id: fid }"><textarea :id="fid" v-model="d.text" rows="3" maxlength="1000" class="field-input"></textarea></template></Field>
            <Field :id="id('quote-source')" :label="t('c_personal.lpo_f_quote_source')"><template #control="{ id: fid }"><input :id="fid" v-model="d.source" type="text" maxlength="160" class="field-input"></template></Field>
        </template>

        <template v-else-if="block.kind === 'blog'">
            <p class="muted">{{ t('c_personal.lpo_blog_note') }}</p>
            <Field :id="id('blog-title')" :label="t('c_personal.sit_f_block_title')"><template #control="{ id: fid }"><input :id="fid" v-model="d.title" type="text" maxlength="120" class="field-input"></template></Field>
            <Field :id="id('blog-count')" :label="t('c_personal.lpo_f_per_page')"><template #control="{ id: fid }"><input :id="fid" v-model.number="d.count" type="number" min="1" max="20" class="field-input"></template></Field>
        </template>
    </div>
</template>
