<script setup>
/**
 * Work row W-1020 (ruling transcript-outside-service). The transcription service and the
 * translation service each level chose: the person, a household the person heads, and the
 * accounts the person offers to a community.
 *
 * The choice of a community is a decision of the community: a motion of its legislature names the
 * offered accounts. This card only makes or takes back an offer. Every rule is on the server
 * (App\Services\Transcripts\ServiceChoices). No secret is shown or sent.
 */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';

const { t } = useI18n();
const w = (key, values) => t('c_transcript.' + key, values);
const data = ref(null);
const busy = ref(false);
const error = ref('');
const notice = ref('');

async function call(path, body) {
    const response = await csrfFetch('/transcript-services' + path, {
        method: body ? 'POST' : 'GET',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
        body: body ? JSON.stringify(body) : undefined,
    });
    const json = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(json.message || w('svc_failed'));
    return json;
}
async function save(path, body) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        data.value = await call(path, body);
        notice.value = w('svc_saved');
    } catch (e) {
        error.value = e.message;
        // A refused change reads the saved state again, so a switch never shows a state that was not saved.
        try { data.value = await call(''); } catch { /* the first error stays on the page */ }
    } finally {
        busy.value = false;
    }
}
const means = (on) => (on ? 'provider' : 'built_in');
const person = (body) => save('/person', body);
const household = (id, body) => save('/household/' + encodeURIComponent(id), body);
const offer = (id, kind, on) => save('/offer', { jurisdiction_id: id, kind, on });

onMounted(async () => {
    try { data.value = await call(''); } catch (e) { error.value = e.message; }
});
</script>

<template>
    <section id="cns-transcript-services" class="app-setting-card" aria-labelledby="cns-ts-title">
        <h2 id="cns-ts-title">{{ w('svc_title') }}</h2>
        <p>{{ w('svc_body') }}</p>
        <p v-if="error" role="alert">{{ error }}</p>
        <p v-if="notice" role="status">{{ notice }}</p>

        <template v-if="data">
            <fieldset>
                <legend>{{ w('svc_person') }}</legend>
                <CheckboxField :model-value="data.person.speech_means === 'provider'" :disabled="busy" @update:model-value="on => person({ speech_means: means(on) })">{{ w('svc_speech_mine') }}</CheckboxField>
                <CheckboxField :model-value="data.person.translation_means === 'provider'" :disabled="busy" @update:model-value="on => person({ translation_means: means(on) })">{{ w('svc_translation_mine') }}</CheckboxField>
                <CheckboxField :model-value="data.person.private_rooms_outside" :disabled="busy" @update:model-value="on => person({ private_rooms_outside: on })">{{ w('svc_private_outside') }}</CheckboxField>
                <p class="muted">{{ w('svc_private_outside_note') }}</p>
                <CheckboxField :model-value="data.person.translate_incoming" :disabled="busy" @update:model-value="on => person({ translate_incoming: on })">{{ w('svc_incoming') }}</CheckboxField>
                <p class="muted">{{ w('svc_incoming_note') }}</p>
            </fieldset>

            <fieldset v-for="h in data.households" :key="h.id">
                <legend>{{ w('svc_household', { name: h.name }) }}</legend>
                <CheckboxField :model-value="h.speech_means === 'provider'" :disabled="busy" @update:model-value="on => household(h.id, { speech_means: means(on) })">{{ w('svc_speech_mine') }}</CheckboxField>
                <CheckboxField :model-value="h.translation_means === 'provider'" :disabled="busy" @update:model-value="on => household(h.id, { translation_means: means(on) })">{{ w('svc_translation_mine') }}</CheckboxField>
                <CheckboxField :model-value="h.private_rooms_outside" :disabled="busy" @update:model-value="on => household(h.id, { private_rooms_outside: on })">{{ w('svc_private_outside') }}</CheckboxField>
                <p class="muted">{{ w('svc_household_note') }}</p>
            </fieldset>

            <fieldset v-for="c in data.communities" :key="c.id">
                <legend>{{ w('svc_community', { name: c.name }) }}</legend>
                <CheckboxField :model-value="c.speech" :disabled="busy" @update:model-value="on => offer(c.id, 'speech_to_text', on)">{{ w('svc_offer_speech') }}</CheckboxField>
                <CheckboxField :model-value="c.translation" :disabled="busy" @update:model-value="on => offer(c.id, 'translation', on)">{{ w('svc_offer_translation') }}</CheckboxField>
                <p class="muted">{{ w('svc_community_note') }}</p>
            </fieldset>
        </template>
    </section>
</template>
