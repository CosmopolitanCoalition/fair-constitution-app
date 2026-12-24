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
const props = defineProps({
    files: { type: Array, default: () => [] }, pages: { type: Array, default: () => [] }, uid: { type: String, required: true },
    // Wave V, lane 10: the calendars of the owner (W-1048) and the subjects of the owner's video library (W-1051).
    calendars: { type: Array, default: () => [] }, subjects: { type: Array, default: () => [] },
    // W-1046: the donation buttons of the owner.
    gifts: { type: Array, default: () => [] },
    // Lane follower-counts: the accounts of the owner a site may show.
    followers: { type: Array, default: () => [] },
});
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

/* W-1049: the fields of a form. A choice keeps its answers as lines of text while the owner writes. */
const FIELD_TYPES = ['text', 'email', 'phone', 'long', 'choice', 'place']; // 'place' (W-1050): one of the places of this box
/* W-1050: the parts of a parcel address a field can be, and the fields a toolkit request usually has. */
const PARTS = ['name', 'company', 'address', 'city', 'region', 'postcode', 'email'];
function starterFields() {
    const field = (label, type, part, required) => ({ label: t(`c_zo_sites.${label}`), type, required, options: [], ...(part ? { part } : {}) });
    d.value.toolkit = true;
    d.value.fields = [field('tk_c_name', 'text', 'name', true), field('tk_c_email', 'email', 'email', false), field('tk_c_address', 'text', 'address', true), field('tk_c_city', 'text', 'city', true),
        field('tk_c_region', 'text', 'region', false), field('tk_c_postcode', 'text', 'postcode', false), field('tk_c_country', 'place', '', true)];
}
const addField = () => { (d.value.fields ||= []).push({ label: '', type: 'text', required: false, options: [] }); };
const removeField = (i) => { d.value.fields.splice(i, 1); };
const optionLines = (f) => (f.options || []).join('\n');
const setOptions = (f, text) => { f.options = String(text).split('\n').map((v) => v.trim()).filter((v) => v !== ''); };

/* W-1051: the chosen subjects of the video block. None chosen means every subject. */
const hasSubject = (sid) => (d.value.subjects || []).includes(sid);
function toggleSubject(sid, on) {
    const list = (d.value.subjects || []).filter((v) => v !== sid);
    if (on) list.push(sid);
    d.value.subjects = list;
}

/* Lane follower-counts: the chosen accounts of the followers block. */
const hasAccount = (aid) => (d.value.accounts || []).includes(aid);
function toggleAccount(aid, on) {
    const list = (d.value.accounts || []).filter((v) => v !== aid);
    if (on) list.push(aid);
    d.value.accounts = list;
}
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

        <template v-else-if="block.kind === 'events'">
            <p class="muted">{{ t('c_personal.sit5_events_note') }}</p>
            <p v-if="calendars.length === 0" class="muted">{{ t('c_personal.sit5_no_calendar') }}</p>
            <Field :id="id('events-title')" :label="t('c_personal.sit_f_block_title')"><template #control="{ id: fid }"><input :id="fid" v-model="d.title" type="text" maxlength="120" class="field-input"></template></Field>
            <Field :id="id('events-calendar')" :label="t('c_personal.sit5_f_calendar')"><template #control="{ id: fid }"><select :id="fid" v-model="d.calendar" class="select">
                <option value="">{{ t('c_personal.sit_choose') }}</option>
                <option v-for="c in calendars" :key="c.id" :value="c.id">{{ c.name }}</option>
            </select></template></Field>
            <Field :id="id('events-count')" :label="t('c_personal.sit5_f_event_count')"><template #control="{ id: fid }"><input :id="fid" v-model.number="d.count" type="number" min="1" max="20" class="field-input"></template></Field>
        </template>

        <template v-else-if="block.kind === 'form'">
            <p class="muted">{{ t('c_personal.sit5_form_note') }}</p>
            <Field :id="id('form-title')" :label="t('c_personal.sit5_f_form_title')"><template #control="{ id: fid }"><input :id="fid" v-model="d.title" type="text" maxlength="120" class="field-input"></template></Field>
            <Field :id="id('form-intro')" :label="t('c_personal.sit5_f_form_intro')"><template #control="{ id: fid }"><input :id="fid" v-model="d.intro" type="text" maxlength="300" class="field-input"></template></Field>
            <fieldset v-for="(f, i) in d.fields || []" :key="i">
                <legend>{{ t('c_personal.sit5_field_n', { n: i + 1 }) }}</legend>
                <Field :id="id(`form-label-${i}`)" :label="t('c_personal.sit5_f_field_label')"><template #control="{ id: fid }"><input :id="fid" v-model="f.label" type="text" maxlength="80" class="field-input"></template></Field>
                <Field :id="id(`form-type-${i}`)" :label="t('c_personal.sit5_f_field_type')"><template #control="{ id: fid }"><select :id="fid" v-model="f.type" class="select">
                    <option v-for="k in FIELD_TYPES" :key="k" :value="k">{{ t(`c_personal.sit5_type_${k}`) }}</option>
                </select></template></Field>
                <Field v-if="f.type === 'choice'" :id="id(`form-options-${i}`)" :label="t('c_personal.sit5_f_field_options')" :hint="t('c_personal.sit5_options_hint')"><template #control="{ id: fid }"><textarea :id="fid" :value="optionLines(f)" rows="3" class="field-input" @change="setOptions(f, $event.target.value)"></textarea></template></Field>
                <Field v-if="d.toolkit && f.type !== 'place'" :id="id(`form-part-${i}`)" :label="t('c_zo_sites.tk_f_part')" :hint="t('c_zo_sites.tk_part_hint')"><template #control="{ id: fid, describedBy }"><select :id="fid" v-model="f.part" class="select" :aria-describedby="describedBy">
                    <option :value="undefined">{{ t('c_zo_sites.tk_part_none') }}</option>
                    <option v-for="k in PARTS" :key="k" :value="k">{{ t(`c_zo_sites.tk_c_${k}`) }}</option>
                </select></template></Field>
                <CheckboxField v-model="f.required">{{ t('c_personal.sit5_field_required') }}</CheckboxField>
                <div><button type="button" class="btn btn--ghost btn--sm" @click="removeField(i)">{{ t('c_personal.sit5_field_remove') }}</button></div>
            </fieldset>
            <div><button type="button" class="btn btn--ghost btn--sm" :disabled="(d.fields || []).length >= 12" @click="addField">{{ t('c_personal.sit5_field_add') }}</button></div>
            <CheckboxField v-model="d.toolkit">{{ t('c_zo_sites.tk_form_is_request') }}</CheckboxField>
            <p class="muted">{{ t('c_zo_sites.tk_form_hint') }}</p>
            <div v-if="d.toolkit"><button type="button" class="btn btn--ghost btn--sm" @click="starterFields">{{ t('c_zo_sites.tk_form_starter') }}</button></div>
            <Field :id="id('form-button')" :label="t('c_personal.sit5_f_form_button')"><template #control="{ id: fid }"><input :id="fid" v-model="d.button" type="text" maxlength="40" class="field-input"></template></Field>
            <Field :id="id('form-thanks')" :label="t('c_personal.sit5_f_form_thanks')"><template #control="{ id: fid }"><input :id="fid" v-model="d.thanks" type="text" maxlength="200" class="field-input"></template></Field>
        </template>

        <template v-else-if="block.kind === 'toolkitmap'">
            <p class="muted">{{ t('c_zo_sites.tk_map_note') }}</p>
            <Field :id="id('toolkitmap-title')" :label="t('c_personal.sit_f_block_title')"><template #control="{ id: fid }"><input :id="fid" v-model="d.title" type="text" maxlength="120" class="field-input"></template></Field>
            <Field :id="id('toolkitmap-intro')" :label="t('c_personal.sit5_f_form_intro')"><template #control="{ id: fid }"><input :id="fid" v-model="d.intro" type="text" maxlength="300" class="field-input"></template></Field>
        </template>

        <template v-else-if="block.kind === 'videos'">
            <p class="muted">{{ t('c_personal.sit5_videos_note') }}</p>
            <Field :id="id('videos-title')" :label="t('c_personal.sit_f_block_title')"><template #control="{ id: fid }"><input :id="fid" v-model="d.title" type="text" maxlength="120" class="field-input"></template></Field>
            <p v-if="subjects.length === 0" class="muted">{{ t('c_personal.sit5_no_subjects') }}</p>
            <fieldset v-else>
                <legend>{{ t('c_personal.sit5_f_subjects') }}</legend>
                <CheckboxField v-for="s in subjects" :key="s.id" :model-value="hasSubject(s.id)" @update:model-value="toggleSubject(s.id, $event)">{{ s.name }}</CheckboxField>
            </fieldset>
        </template>

        <template v-else-if="block.kind === 'followers'">
            <p class="muted">{{ t('c_followers.block_note') }}</p>
            <Field :id="id('followers-title')" :label="t('c_personal.sit_f_block_title')"><template #control="{ id: fid }"><input :id="fid" v-model="d.title" type="text" maxlength="120" class="field-input"></template></Field>
            <p v-if="followers.length === 0" class="muted">{{ t('c_followers.block_none') }}</p>
            <fieldset v-else>
                <legend>{{ t('c_followers.block_accounts') }}</legend>
                <div class="cluster"><CheckboxField v-for="a in followers" :key="a.id" :model-value="hasAccount(a.id)" @update:model-value="toggleAccount(a.id, $event)">{{ a.name ? `${a.service_name}, ${a.name}` : a.service_name }}</CheckboxField></div>
            </fieldset>
        </template>

        <template v-else-if="block.kind === 'support'">
            <p class="muted">{{ t('c_personal.sit6_support_note') }}</p>
            <Field :id="id('support-title')" :label="t('c_personal.sit_f_block_title')"><template #control="{ id: fid }"><input :id="fid" v-model="d.title" type="text" maxlength="120" class="field-input"></template></Field>
            <Field :id="id('support-text')" :label="t('c_personal.sit6_f_text')"><template #control="{ id: fid }"><input :id="fid" v-model="d.text" type="text" maxlength="300" class="field-input"></template></Field>
        </template>

        <template v-else-if="block.kind === 'donate'">
            <p class="muted">{{ t('c_personal.sit6_donate_note') }}</p>
            <p v-if="gifts.length === 0" class="muted">{{ t('c_personal.sit6_no_gift_button') }} <a href="/connections/payments">{{ t('c_personal.pay_title') }}</a></p>
            <Field :id="id('donate-button')" :label="t('c_personal.sit6_f_gift_button')"><template #control="{ id: fid }"><select :id="fid" v-model="d.button" class="select">
                <option value="">{{ t('c_personal.sit_choose') }}</option>
                <option v-for="g in gifts" :key="g.id" :value="g.id">{{ g.name }} ({{ g.currency }})</option>
            </select></template></Field>
            <Field :id="id('donate-title')" :label="t('c_personal.sit_f_block_title')"><template #control="{ id: fid }"><input :id="fid" v-model="d.title" type="text" maxlength="120" class="field-input"></template></Field>
            <Field :id="id('donate-text')" :label="t('c_personal.sit6_f_text')"><template #control="{ id: fid }"><input :id="fid" v-model="d.text" type="text" maxlength="300" class="field-input"></template></Field>
            <Field :id="id('donate-goal')" :label="t('c_personal.sit6_f_goal')" :hint="t('c_personal.sit6_goal_hint')"><template #control="{ id: fid }"><input :id="fid" v-model="d.goal" type="text" inputmode="decimal" maxlength="12" class="field-input"></template></Field>
            <Field :id="id('donate-from')" :label="t('c_personal.sit6_f_from')" :hint="t('c_personal.sit6_from_hint')"><template #control="{ id: fid }"><input :id="fid" v-model="d.from" type="date" class="field-input"></template></Field>
            <Field :id="id('donate-until')" :label="t('c_personal.sit6_f_until')" :hint="t('c_personal.sit6_until_hint')"><template #control="{ id: fid }"><input :id="fid" v-model="d.until" type="date" class="field-input"></template></Field>
            <CheckboxField v-model="d.chart">{{ t('c_personal.sit6_f_chart') }}</CheckboxField>
        </template>
    </div>
</template>
