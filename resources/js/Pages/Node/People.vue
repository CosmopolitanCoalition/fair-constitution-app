<script setup>
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import GuestCallsOwnerPanel from '@/Components/Civic/Room/GuestCallsOwnerPanel.vue'; // lane guest (G8, G11): the guest seats of the box

const props = defineProps({ people: Array, total: Number, q: String, page: Number, more: Boolean, registration: String });
const { t } = useI18n();
const search = ref(props.q || '');
const busy = ref(false), error = ref(''), link = ref(null);
const go = (page = 1) => router.get('/node/people', { q: search.value || undefined, page: page > 1 ? page : undefined }, { preserveState: true });

async function resetLink(person, clear) {
    busy.value = true; error.value = ''; link.value = null;
    try {
        const r = await csrfFetch('/connections/security/reset-links', {
            method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ email: person.email, clear_second_factor: clear }),
        });
        const data = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(data.message || t('c_personal.failed'));
        link.value = { email: person.email, url: data.url };
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
</script>

<template>
    <NodeFrame page="node-people" :title="t('c_personal.set_nav_people')">
        <template #intro>{{ t('c_personal.people_intro') }}</template>

        <section class="app-setting-card" aria-labelledby="people-h">
            <h2 id="people-h">{{ t('c_personal.people_title', { n: total }) }}</h2>
            <p class="muted">{{ t('c_personal.people_registration') }}: <strong>{{ registration }}</strong></p>
            <form class="cluster" @submit.prevent="go(1)">
                <Field :label="t('c_personal.people_find')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="search" maxlength="120" type="search"></template>
                </Field>
                <Btn type="submit" variant="secondary">{{ t('c_personal.people_search') }}</Btn>
            </form>
            <div v-if="link" role="status" class="app-setting-card">
                <strong>{{ t('c_personal.sec_reset_made') }}</strong> ({{ link.email }})
                <p><code>{{ link.url }}</code></p>
            </div>
            <p v-if="error" role="alert" class="field-error">{{ error }}</p>
            <div style="overflow-x: auto">
                <table class="table">
                    <thead><tr>
                        <th scope="col">{{ t('c_personal.people_name') }}</th><th scope="col">{{ t('c_personal.people_email') }}</th>
                        <th scope="col">{{ t('c_personal.people_status') }}</th><th scope="col">{{ t('c_personal.people_signin') }}</th>
                        <th scope="col">{{ t('c_personal.people_data') }}</th><th scope="col">{{ t('c_personal.people_seen') }}</th>
                        <th scope="col">{{ t('c_personal.people_actions') }}</th>
                    </tr></thead>
                    <tbody>
                        <tr v-for="p in people" :key="p.id">
                            <th scope="row">{{ p.name }}<span v-if="p.operator" class="muted"> · {{ t('c_personal.people_operator') }}</span></th>
                            <td>{{ p.email }}</td>
                            <td>{{ p.status }}<br><span class="muted">{{ p.joined }}</span></td>
                            <td>{{ p.two_factor ? t('c_personal.people_2fa_on') : t('c_personal.people_2fa_off') }} · {{ t('c_personal.people_passkeys', { n: p.passkeys }) }} · {{ t('c_personal.people_linked', { n: p.linked }) }}</td>
                            <td>{{ t('c_personal.people_secrets', { n: p.secrets }) }} · {{ t('c_personal.people_services', { n: p.services }) }}</td>
                            <td>{{ p.last_seen || t('c_personal.people_never') }}</td>
                            <td>
                                <Btn variant="secondary" :disabled="busy" @click="resetLink(p, false)">{{ t('c_personal.people_reset') }}</Btn>
                                <Btn variant="secondary" v-if="p.two_factor" :disabled="busy" @click="resetLink(p, true)">{{ t('c_personal.people_reset_2fa') }}</Btn>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="cluster">
                <Btn variant="secondary" v-if="page > 1" @click="go(page - 1)">{{ t('c_personal.people_prev') }}</Btn>
                <Btn variant="secondary" v-if="more" @click="go(page + 1)">{{ t('c_personal.people_next') }}</Btn>
            </div>
        </section>
        <GuestCallsOwnerPanel />
    </NodeFrame>
</template>
