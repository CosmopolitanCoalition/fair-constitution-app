<script setup>
/**
 * Work row W-0544: the repeater. A person chooses the box their streams go through: straight from
 * this box, or through a box that lets this one send. The owner of this box lets another box send
 * streams through it, with the most places and streams, and takes that back at any moment.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ repeaters: { type: Object, required: true } });
const emit = defineEmits(['change']);
const { t } = useI18n();
const box = ref('');
const places = ref(5);
const streams = ref(1);
const busy = ref(false);
const error = ref('');
const notice = ref('');

const upTo = n => Array.from({ length: n }, (_, i) => i + 1);
const picked = computed(() => props.repeaters.held.find(h => h.id === props.repeaters.chosen));

async function send(url, method, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(url, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        emit('change', j.repeaters);
        notice.value = done;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const choose = id => send('/broadcasts/repeater', 'PUT', { repeater: id || null }, t('c_personal.rbx_saved'));
async function permit() {
    await send('/broadcasts/repeater/permissions', 'POST', { box: box.value, places: places.value, streams: streams.value }, t('c_personal.rbx_allowed'));
    if (!error.value) box.value = '';
}
const withdraw = g => send(`/broadcasts/repeater/permissions/${g.id}`, 'DELETE', null, t('c_personal.rbx_withdrawn', { box: g.name }));
</script>

<template>
    <FrameCard :title="t('c_personal.rbx_title')">
        <div class="hh-stack">
            <p class="hh-note">{{ t('c_personal.rbx_intro') }}</p>
            <p v-if="notice" role="status" class="hh-msg hh-msg--ok">{{ notice }}</p>
            <p v-if="error" role="alert" class="hh-msg hh-msg--error">{{ error }}</p>

            <Field v-if="repeaters.held.length" :label="t('c_personal.rbx_choose')" :hint="picked && picked.active ? t('c_personal.rbx_places', { n: picked.places }) : null" :error="picked && !picked.active ? t('c_personal.rbx_ended', { box: picked.name }) : null">
                <template #control="{ id, describedBy, invalid }">
                    <select :id="id" class="field-input" :value="repeaters.chosen || ''" :disabled="busy" :aria-describedby="describedBy" :aria-invalid="invalid ? 'true' : undefined" @change="e => choose(e.target.value)">
                        <option value="">{{ t('c_personal.rbx_straight') }}</option>
                        <option v-for="h in repeaters.held" :key="h.id" :value="h.id" :disabled="!h.active">{{ h.name }}</option>
                    </select>
                </template>
            </Field>
            <p v-else class="hh-note">{{ t('c_personal.rbx_none') }}</p>

            <template v-if="repeaters.owner">
                <h3>{{ t('c_personal.rbx_given_title') }}</h3>
                <p class="hh-note">{{ t('c_personal.rbx_given_body') }}</p>
                <ul v-if="repeaters.given.length" class="frame-list">
                    <li v-for="g in repeaters.given" :key="g.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ g.name }}</span>
                            <span class="frame-row-s">{{ t('c_personal.rbx_limits', { places: g.places, count: g.places, streams: g.streams }) }}<template v-if="!g.told"> · {{ t('c_personal.rbx_not_told') }}</template></span>
                        </span>
                        <span class="frame-row-end"><Btn variant="danger" :disabled="busy" @click="withdraw(g)"><Icon name="stop" />{{ t('c_personal.rbx_withdraw', { box: g.name }) }}</Btn></span>
                    </li>
                </ul>
                <form v-if="repeaters.boxes.length" class="hh-stack" @submit.prevent="permit">
                    <Field :label="t('c_personal.rbx_box')">
                        <template #control="{ id }">
                            <select :id="id" v-model="box" class="field-input" required>
                                <option value="" disabled>{{ t('c_personal.rbx_box_pick') }}</option>
                                <option v-for="b in repeaters.boxes" :key="b.id" :value="b.id">{{ b.name }}</option>
                            </select>
                        </template>
                    </Field>
                    <Field :label="t('c_personal.rbx_max_places')">
                        <template #control="{ id }"><select :id="id" v-model.number="places" class="field-input"><option v-for="n in upTo(repeaters.max_places)" :key="n" :value="n">{{ n }}</option></select></template>
                    </Field>
                    <Field :label="t('c_personal.rbx_max_streams')">
                        <template #control="{ id }"><select :id="id" v-model.number="streams" class="field-input"><option v-for="n in upTo(repeaters.max_streams)" :key="n" :value="n">{{ n }}</option></select></template>
                    </Field>
                    <div class="hh-actions"><Btn type="submit" variant="secondary" :disabled="busy || !box"><Icon name="check" />{{ t('c_personal.rbx_allow') }}</Btn></div>
                </form>
                <p v-else-if="!repeaters.given.length" class="hh-note">{{ t('c_personal.rbx_no_boxes') }}</p>
            </template>
        </div>
    </FrameCard>
</template>
