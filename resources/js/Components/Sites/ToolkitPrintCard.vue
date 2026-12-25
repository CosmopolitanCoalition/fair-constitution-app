<script setup>
/**
 * W-1050: how the toolkits of a site are made and sent: a print service through the connection of a
 * person, a list as a file, or the same list by email to a print shop.
 *
 * The key is never on this page. It is entered on the guide page of the service and stays in the vault of
 * the person. A new setting is in test mode: a test order is never made and never billed. The switch to
 * real orders says that they cost money, and each real order is confirmed again in the list of requests.
 */
import { computed, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Icon from '@/Components/Ui/Icon.vue';
import FlowStart from '@/Components/Flows/FlowStart.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ siteId: { type: String, required: true }, print: { type: Object, required: true } });
const emit = defineEmits(['worked']);
const { t } = useI18n();
const busy = ref(false), error = ref(''), notice = ref('');

const formOf = (p) => ({ way: p.way, integration_id: p.integration_id || '', mail: p.mail, mode: p.mode, notify: !!p.notify, email: p.email || '',
    products: (p.products?.length ? p.products : [{ id: '', quantity: 1 }]).map((x) => ({ ...x })) });
const f = ref(formOf(props.print));
watch(() => props.print, (p) => { f.value = formOf(p); });
const setupPage = '/connections/services/trepstar/setup';
const kept = computed(() => f.value.way === 'trepstar' && props.print.other_person && f.value.integration_id === props.print.integration_id);

async function call(path, method, body = null) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/settings/sites/${props.siteId}/toolkit-print${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        emit('worked', j);
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}
async function save() {
    if (await call('', 'PUT', { ...f.value, integration_id: f.value.integration_id || null })) notice.value = t('c_zo_sites.tk_saved');
}
async function check() {
    const j = await call('/check', 'POST');
    if (j) notice.value = t('c_zo_sites.tp_checked', { asked: j.checked.asked, count: j.checked.asked, changed: j.checked.changed }) + (j.checked.message ? ' ' + j.checked.message : '');
}
async function list(byMail) {
    const j = await call('/list', 'POST', { by_mail: byMail });
    if (!j) return;
    if (j.list.csv) {
        const url = URL.createObjectURL(new Blob([j.list.csv], { type: 'text/csv;charset=utf-8' }));
        const a = document.createElement('a');
        a.href = url; a.download = j.list.name;
        document.body.appendChild(a); a.click(); a.remove();
        setTimeout(() => URL.revokeObjectURL(url), 10000);
    }
    notice.value = j.list.message + ' ' + t('c_zo_sites.tp_list_sums', { n: j.list.count, left: j.list.left });
}
</script>

<template>
    <section class="frame-card" aria-labelledby="tk-print">
        <div class="frame-card-head">
            <span class="frame-mk sp-me" aria-hidden="true"><Icon name="mail" size="sm" /></span>
            <h2 id="tk-print">{{ t('c_zo_sites.tp_title') }}</h2>
            <span v-if="print.service" class="frame-chip" :class="print.mode === 'prod' ? 'frame-chip--warn' : 'frame-chip--ok'">{{ print.mode === 'prod' ? t('c_zo_sites.tp_chip_real') : t('c_zo_sites.tp_chip_test') }}</span>
        </div>
        <p class="muted">{{ t('c_zo_sites.tp_note') }}</p>
        <FlowStart surface="sites.toolkits" flow="toolkit-printing" variant="secondary" :label="t('c_flow_keys.tk_launch')" />
        <p v-if="print.attention" class="frame-chip frame-chip--warn tp-line"><Icon name="alert-triangle" size="sm" />{{ t('c_zo_sites.tp_attention', { n: print.attention }) }}</p>

        <form class="me-form" @submit.prevent="save">
            <Field id="tp-way" :label="t('c_zo_sites.tp_f_way')"><template #control="{ id }">
                <select :id="id" v-model="f.way" class="select"><option v-for="w in print.ways" :key="w" :value="w">{{ t(`c_zo_sites.tp_way_${w}`) }}</option></select>
            </template></Field>
            <p class="muted">{{ t(`c_zo_sites.tp_way_${f.way}_note`) }}</p>

            <template v-if="f.way === 'trepstar'">
                <p v-if="!print.choices.length && !kept" class="muted">{{ t('c_zo_sites.tp_no_connection') }}</p>
                <Field v-else id="tp-connection" :label="t('c_zo_sites.tp_f_connection')" :hint="t('c_zo_sites.tp_connection_hint')"><template #control="{ id, describedBy }">
                    <select :id="id" v-model="f.integration_id" class="select" :aria-describedby="describedBy">
                        <option value="">{{ t('c_personal.sit_choose') }}</option>
                        <option v-if="print.other_person" :value="print.integration_id">{{ t('c_zo_sites.tp_other_person') }}</option>
                        <option v-for="c in print.choices" :key="c.id" :value="c.id" :disabled="!c.valid">{{ c.valid ? c.label : t('c_zo_sites.tp_invalid', { label: c.label }) }}</option>
                    </select>
                </template></Field>
                <div><Link :href="setupPage" class="btn btn--ghost btn--sm">{{ print.choices.length ? t('c_zq_connect.ss_open_setup') : t('c_zo_sites.tp_connect') }}</Link></div>

                <fieldset v-for="(p, i) in f.products" :key="i" class="tp-product">
                    <legend>{{ t('c_zo_sites.tp_product_n', { n: i + 1 }) }}</legend>
                    <Field :id="`tp-id-${i}`" :label="t('c_zo_sites.tp_f_product')" :hint="t('c_zo_sites.tp_product_hint')"><template #control="{ id, describedBy }">
                        <input :id="id" v-model="p.id" class="field-input" type="text" inputmode="numeric" maxlength="12" autocomplete="off" :aria-describedby="describedBy">
                    </template></Field>
                    <Field :id="`tp-q-${i}`" :label="t('c_zo_sites.tp_f_quantity')"><template #control="{ id }">
                        <input :id="id" v-model.number="p.quantity" class="field-input" type="number" min="1" :max="print.max_pieces">
                    </template></Field>
                    <div v-if="f.products.length > 1"><Btn variant="ghost" size="sm" @click="f.products.splice(i, 1)">{{ t('c_zo_sites.tp_product_remove') }}</Btn></div>
                </fieldset>
                <div v-if="f.products.length < print.max_products"><Btn variant="ghost" size="sm" @click="f.products.push({ id: '', quantity: 1 })">{{ t('c_zo_sites.tp_product_add') }}</Btn></div>

                <Field id="tp-mail" :label="t('c_zo_sites.tp_f_mail')"><template #control="{ id }">
                    <select :id="id" v-model="f.mail" class="select"><option v-for="m in print.mails" :key="m" :value="m">{{ t(`c_zo_sites.tp_mail_${m}`) }}</option></select>
                </template></Field>
                <CheckboxField v-model="f.notify">{{ t('c_zo_sites.tp_notify') }}</CheckboxField>
                <p class="muted">{{ t('c_zo_sites.tp_notify_note') }}</p>
                <Field id="tp-mode" :label="t('c_zo_sites.tp_f_mode')" :hint="f.mode === 'prod' ? t('c_zo_sites.tp_mode_prod_note') : t('c_zo_sites.tp_mode_test_note')"><template #control="{ id, describedBy }">
                    <select :id="id" v-model="f.mode" class="select" :aria-describedby="describedBy">
                        <option value="test">{{ t('c_zo_sites.tp_mode_test') }}</option>
                        <option value="prod">{{ t('c_zo_sites.tp_mode_prod') }}</option>
                    </select>
                </template></Field>
            </template>

            <Field v-if="f.way === 'email'" id="tp-email" :label="t('c_zo_sites.tp_f_email')" :hint="t('c_zo_sites.tp_email_hint')"><template #control="{ id, describedBy }">
                <input :id="id" v-model="f.email" class="field-input" type="email" maxlength="200" autocomplete="off" :aria-describedby="describedBy">
            </template></Field>
            <p v-if="f.way === 'email' && !print.can_mail" class="muted">{{ t('c_zo_sites.tp_no_mail') }}</p>
            <div><Btn variant="primary" type="submit" :disabled="busy">{{ t('c_zo_sites.tp_save') }}</Btn></div>
        </form>

        <div class="tp-buttons">
            <Btn v-if="print.way === 'trepstar'" variant="secondary" :disabled="busy || !print.open" @click="check">{{ t('c_zo_sites.tp_check', { n: print.open }) }}</Btn>
            <Btn v-if="print.way === 'file' || print.way === 'email'" variant="secondary" :disabled="busy" @click="list(false)">{{ t('c_zo_sites.tp_list_file') }}</Btn>
            <Btn v-if="print.way === 'email' && print.can_mail && print.email" variant="secondary" :disabled="busy" @click="list(true)">{{ t('c_zo_sites.tp_list_mail', { email: print.email }) }}</Btn>
        </div>
        <p v-if="print.way === 'file' || print.way === 'email'" class="muted">{{ t('c_zo_sites.tp_list_note', { n: print.list_rows }) }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <p v-if="notice" role="status" class="tp-line">{{ notice }}</p>
    </section>
</template>

<style scoped>
.tp-buttons { display: flex; flex-wrap: wrap; gap: var(--space-2); margin-block-start: var(--space-3); }
.tp-product { display: grid; gap: var(--space-2); min-inline-size: 0; }
.tp-line { justify-self: start; margin-block: var(--space-2); }
</style>
