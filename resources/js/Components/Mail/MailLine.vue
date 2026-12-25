<script setup>
/**
 * Mail/MailLine (W-0501): the mail line of this box, on the page Mail on this box. Only the node operator
 * gets it. It tests port 25 out and in and says the result in plain words. When the line is closed, the
 * mail takes another way: a linked box that carries it on another port, or a relay service. A box with an
 * open line can carry the mail of another box.
 *
 * The parent sends each act (`act`) and gives the new state back. No key or password is in this part.
 */
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';
import FlowStart from '@/Components/Flows/FlowStart.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { pageHref } from '@/registry/surfaces.js';
import { listText } from '@/lib/listText.js';

const props = defineProps({ line: { type: Object, required: true }, busy: Boolean });
const emit = defineEmits(['act']);
const { t } = useI18n();
const lf = useLocaleFormat();

const LINKS = pageHref('node-sharing');
const fill = l => ({ box: l.boxes?.[0]?.id || '', way: l.boxes?.[0]?.tunnel ? 'tunnel' : 'tls', host: l.host || '', permit: l.boxes?.[0]?.id || '', mx: l.service?.mx || '', spf: l.service?.spf || '' });
const form = ref(fill(props.line));
watch(() => props.line, l => { form.value = { ...fill(l), box: form.value.box || fill(l).box, way: form.value.way, permit: form.value.permit || fill(l).permit }; });

const KIND = { own: 'c_personal.mln_kind_own', box: 'c_personal.mln_kind_box', service: 'c_personal.mln_kind_service' };
const STATUS = { active: ['check', 'ok', 'c_personal.mln_path_active'], asked: ['clock', 'warn', 'c_personal.mln_path_asked'], offered: ['clock', 'info', 'c_personal.mln_path_offered'] };
const status = p => STATUS[p.status] || STATUS.asked;
const client = computed(() => (props.line.paths || []).find(p => p.role === 'client') || null);
const carries = computed(() => (props.line.paths || []).filter(p => p.role === 'carrier'));
const ways = computed(() => [{ value: 'tunnel', label: t('c_personal.mln_way_tunnel') }, { value: 'tls', label: t('c_personal.mln_way_tls') }]);
const act = (action, data, done) => emit('act', { action, ...data }, done);
</script>

<template>
    <section class="frame-card" aria-labelledby="mln-title" data-mail-line>
        <div class="frame-card-head"><span class="frame-mk sp-box" aria-hidden="true"><Icon name="mail" size="sm" /></span><h2 id="mln-title">{{ t('c_personal.mln_title') }}</h2></div>
        <p>{{ t('c_personal.mln_intro') }}</p>
        <FlowStart surface="settings.mail" flow="own-mail" :label="t('c_personal.mln_start')" />
        <p v-if="!line.ready" role="status" class="settings-notice">{{ t('c_personal.mln_not_ready') }}</p>
        <template v-else>
            <h3>{{ t('c_personal.mln_test_title') }}</h3>
            <div role="status" :data-advice="line.advice">
                <template v-if="line.test">
                    <p class="mln-chips">
                        <span class="frame-chip" :class="line.test.out ? 'frame-chip--ok' : 'frame-chip--warn'"><Icon :name="line.test.out ? 'check' : 'alert-triangle'" size="sm" />{{ t(line.test.out ? 'c_personal.mln_out_ok' : 'c_personal.mln_out_no') }}</span>
                        <span class="frame-chip" :class="line.test.in ? 'frame-chip--ok' : 'frame-chip--warn'"><Icon :name="line.test.in ? 'check' : 'alert-triangle'" size="sm" />{{ t(line.test.in ? 'c_personal.mln_in_ok' : 'c_personal.mln_in_no') }}</span>
                        <span class="frame-row-s">{{ lf.dateTime(line.test.at) }}</span>
                    </p>
                    <p v-for="(w, i) in line.test.words" :key="i">{{ w }}</p>
                </template>
                <p v-else>{{ t('c_personal.mln_untested') }}</p>
            </div>
            <div class="frame-card-foot"><Btn variant="secondary" :disabled="busy" @click="act('test', {}, t('c_personal.mln_tested'))"><Icon name="refresh-cw" size="sm" />{{ t('c_personal.mln_test') }}</Btn></div>

            <h3>{{ t('c_personal.mln_way_title') }}</h3>
            <p>{{ t(KIND[line.kind] || KIND.own, { box: client?.box || '' }) }}</p>

            <template v-if="client">
                <div class="frame-row" data-path="client">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ client.box }}</span>
                        <span v-if="client.domains.length" class="frame-row-s mln-value">{{ listText(client.domains) }}</span>
                        <span v-if="client.note" class="frame-row-s">{{ client.note }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span class="frame-chip" :class="`frame-chip--${status(client)[1]}`"><Icon :name="status(client)[0]" size="sm" />{{ t(status(client)[2]) }}</span>
                        <Btn v-if="client.status !== 'active'" variant="secondary" size="sm" :disabled="busy" @click="act('again', {}, t('c_personal.mln_asked'))">{{ t('c_personal.mln_again') }}</Btn>
                        <Btn variant="ghost" size="sm" :disabled="busy" :aria-label="t('c_personal.mln_end_name', { name: client.box })" @click="act('end', { id: client.id }, t('c_personal.mln_ended'))">{{ t('c_personal.mln_end') }}</Btn>
                    </span>
                </div>
            </template>
            <details v-else-if="!carries.length" :open="line.advice === 'path' && line.kind === 'own'" data-way="box">
                <summary>{{ t('c_personal.mln_box_title') }}</summary>
                <p>{{ t('c_personal.mln_box_note') }}</p>
                <p v-if="!line.boxes.length">{{ t('c_personal.mln_no_boxes') }} <a :href="LINKS">{{ t('c_personal.mln_link_box') }}</a></p>
                <form v-else class="me-form" @submit.prevent="act('ask', { box: form.box, way: form.way, host: form.way === 'tls' ? form.host : '' }, t('c_personal.mln_asked'))">
                    <Field :label="t('c_personal.mln_box_pick')"><template #control="{ id }">
                        <select :id="id" v-model="form.box" class="select"><option v-for="b in line.boxes" :key="b.id" :value="b.id">{{ b.name }}</option></select>
                    </template></Field>
                    <RadioGroup v-model="form.way" name="mln-way" :label="t('c_personal.mln_way_label')" :options="ways" />
                    <Field v-if="form.way === 'tls'" :label="t('c_personal.mln_host')" :hint="t('c_personal.mln_host_note', { port: line.ports.path })"><template #control="{ id, describedBy }">
                        <input :id="id" v-model="form.host" type="text" maxlength="300" class="field-input" autocomplete="off" spellcheck="false" :aria-describedby="describedBy">
                    </template></Field>
                    <div><Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.mln_ask') }}</Btn></div>
                </form>
            </details>

            <details v-if="!client" :open="line.kind === 'service'" data-way="service">
                <summary>{{ t('c_personal.mln_service_title') }}</summary>
                <p>{{ t('c_personal.mln_service_note', { port: line.ports.service }) }}</p>
                <form class="me-form" @submit.prevent="act('service', { mx: form.mx, spf: form.spf }, t('c_personal.mln_service_saved'))">
                    <Field :label="t('c_personal.mln_service_mx')" :hint="t('c_personal.mln_service_mx_note')"><template #control="{ id, describedBy }">
                        <input :id="id" v-model="form.mx" type="text" maxlength="1300" class="field-input" autocomplete="off" spellcheck="false" :aria-describedby="describedBy">
                    </template></Field>
                    <Field :label="t('c_personal.mln_service_spf')"><template #control="{ id }">
                        <input :id="id" v-model="form.spf" type="text" maxlength="253" class="field-input" autocomplete="off" spellcheck="false">
                    </template></Field>
                    <p class="frame-row-s">{{ t('c_personal.mln_service_out') }}</p>
                    <div><Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.mln_service_save') }}</Btn></div>
                </form>
            </details>

            <details v-if="!client" :open="carries.length > 0" data-way="carry">
                <summary>{{ t('c_personal.mln_carry_title') }}</summary>
                <p>{{ t('c_personal.mln_carry_note', { port: line.ports.path }) }}</p>
                <ul v-if="carries.length" class="frame-list">
                    <li v-for="p in carries" :key="p.id" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ p.box }}</span><span v-if="p.domains.length" class="frame-row-s mln-value">{{ listText(p.domains) }}</span></span>
                        <span class="frame-row-end">
                            <span class="frame-chip" :class="`frame-chip--${status(p)[1]}`"><Icon :name="status(p)[0]" size="sm" />{{ t(status(p)[2]) }}</span>
                            <Btn variant="ghost" size="sm" :disabled="busy" :aria-label="t('c_personal.mln_end_name', { name: p.box })" @click="act('end', { id: p.id }, t('c_personal.mln_ended'))">{{ t('c_personal.mln_end') }}</Btn>
                        </span>
                    </li>
                </ul>
                <form v-if="line.boxes.length" class="me-form" @submit.prevent="act('offer', { box: form.permit }, t('c_personal.mln_permitted'))">
                    <Field :label="t('c_personal.mln_carry_pick')"><template #control="{ id }">
                        <select :id="id" v-model="form.permit" class="select"><option v-for="b in line.boxes" :key="b.id" :value="b.id">{{ b.name }}</option></select>
                    </template></Field>
                    <div><Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.mln_permit') }}</Btn></div>
                </form>
                <p v-else>{{ t('c_personal.mln_no_boxes') }}</p>
            </details>
        </template>
    </section>
</template>

<style scoped>
.mln-chips { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2) var(--space-3); }
.mln-value { overflow-wrap: anywhere; }
summary { min-block-size: 2.75rem; display: flex; align-items: center; cursor: pointer; }
</style>
