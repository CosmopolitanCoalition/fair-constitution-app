<script setup>
import { reactive, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import { csrfFetch } from '@/lib/csrf';
import { RECIPES } from '@/lib/setupRecipes';

const props = defineProps({ providers: Array, secrets: Array });
const { t } = useI18n();
const busy = ref(''), error = ref(''), notice = ref(usePage().props.flash?.status || '');
const forms = reactive(Object.fromEntries(props.providers.map(p => [p.id, {
    config: Object.fromEntries(p.fields.map(f => [f.key, p.saved?.config?.[f.key] || ''])),
    secret_id: p.saved?.secret_id || '',
}])));

async function call(path, method, data) {
    const r = await csrfFetch(`/connections/services${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
    if (!r.ok) throw new Error((await r.json().catch(() => ({}))).message || t('c_personal.failed'));
    return r.status === 204 ? null : r.json();
}
async function run(id, action) {
    busy.value = id; error.value = ''; notice.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = ''; }
}
const refresh = () => router.reload({ only: ['providers'] });
const save = p => run(p.id, async () => { await call(`/${p.id}`, 'PUT', { config: forms[p.id].config, secret_id: forms[p.id].secret_id || null }); notice.value = t('c_personal.ws_saved'); refresh(); });
const test = p => run(p.id, async () => { const r = await call(`/${p.id}/test`, 'POST'); notice.value = `${p.name}: ${r.message}`; refresh(); });
const sync = p => run(p.id, async () => { const r = await call(`/${p.id}/sync`, 'POST'); notice.value = `${p.name}: ${r.message}`; refresh(); });
const remove = p => run(p.id, async () => { await call(`/${p.id}`, 'DELETE'); refresh(); });
</script>

<template>
    <PageScaffold>
        <template #intro>{{ t('c_personal.svc_intro') }}</template>

        <section v-for="p in providers" :key="p.id" class="app-setting-card" :aria-labelledby="`svc-${p.id}`">
            <h2 :id="`svc-${p.id}`">{{ p.name }}</h2>
            <p>{{ p.does }}</p>
            <p v-if="RECIPES[p.id]"><a class="btn btn--secondary" :href="`/connections/services/${p.id}/setup`">{{ t('c_personal.rc_start') }}</a></p>
            <p>
                <strong>{{ p.saved ? t('c_personal.svc_saved') : t('c_personal.svc_not_connected') }}</strong>
                <span v-if="p.saved?.last_status" :class="p.saved.last_status === 'ok' ? '' : 'field-error'"> · {{ p.saved.last_message }}</span>
            </p>
            <form @submit.prevent="save(p)">
                <label v-for="f in p.fields" :key="f.key">{{ f.label }}
                    <input v-model="forms[p.id].config[f.key]" :required="f.required" maxlength="300">
                </label>
                <label v-if="p.secret">{{ p.secret }}
                    <select v-model="forms[p.id].secret_id" :required="!p.secret_optional">
                        <option value="">{{ t('c_personal.svc_pick_secret') }}</option>
                        <option v-for="s in secrets" :key="s.id" :value="s.id">{{ s.name }} ({{ s.provider }}{{ s.hint ? ' …' + s.hint : '' }})</option>
                    </select>
                </label>
                <p v-if="p.secret && !secrets.length" class="muted">{{ t('c_personal.svc_no_secrets') }} <a href="/connections">{{ t('c_personal.svc_open_vault') }}</a></p>
                <template v-if="p.oauth">
                    <p class="muted">{{ t('c_personal.svc_oauth_redirect') }} <code>{{ p.redirect_uri }}</code></p>
                    <p v-if="p.saved">
                        <strong>{{ p.saved.account_connected ? t('c_personal.svc_oauth_connected') : t('c_personal.svc_oauth_not_connected') }}</strong>
                        <a class="btn btn--secondary" :href="`/connections/services/${p.id}/oauth/start`">{{ p.saved.account_connected ? t('c_personal.svc_oauth_again') : t('c_personal.svc_oauth_connect') }}</a>
                    </p>
                    <p v-else class="muted">{{ t('c_personal.svc_oauth_save_first') }}</p>
                </template>
                <div class="app-setting-actions">
                    <button class="btn btn--primary" :disabled="busy === p.id">{{ t('c_personal.svc_save') }}</button>
                    <button v-if="p.saved" type="button" class="btn btn--secondary" :disabled="busy === p.id" @click="test(p)">{{ t('c_personal.svc_test') }}</button>
                    <button v-if="p.oauth && p.saved?.account_connected" type="button" class="btn btn--secondary" :disabled="busy === p.id" @click="sync(p)">{{ t('c_personal.svc_oauth_sync') }}</button>
                    <button v-if="p.saved" type="button" class="btn btn--secondary" :disabled="busy === p.id" @click="remove(p)">{{ t('c_personal.svc_remove') }}</button>
                </div>
            </form>
        </section>

        <p v-if="notice" role="status">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </PageScaffold>
</template>
