<script setup>
/**
 * W-1114: the connected accounts whose own new posts come into the archive. Each account is off until
 * its owner switches it on. A service that gives no posts to other apps says so, and the export file
 * is the way for it.
 */
import { onMounted, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import PageSays from '@/Components/Social/PageSays.vue';
import { ask, withQuery } from '@/lib/socialPages.js';
import { useSocialPage } from '@/composables/useSocialPage.js';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({ owner: { type: String, required: true } });
const emit = defineEmits(['changed']);
const { t } = useI18n();
const fmt = useLocaleFormat();
const { busy, error, notice, problems, run } = useSocialPage();
const rows = ref([]), loaded = ref(false), days = ref({});
const CHIP = { off: 'muted', ok: 'ok', waiting: 'info', reading: 'info' };
const load = async () => { rows.value = (await ask(withQuery('/posts/archive/accounts', { owner: props.owner }))).data || []; loaded.value = true; };
onMounted(() => run(load));
watch(() => props.owner, () => { loaded.value = false; run(load); });

const change = (a, on) => run(async () => {
    await ask(`/posts/archive/accounts/${a.id}`, 'PUT', { owner: props.owner, on, ...(on && days.value[a.id] !== undefined ? { days: Number(days.value[a.id]) } : {}) });
    await load();
    emit('changed');
}, on ? t('c_outsocial.acc_is_on', { name: a.platform_name }) : t('c_outsocial.acc_is_off', { name: a.platform_name }));
const now = (a) => run(async () => { await ask(`/posts/archive/accounts/${a.id}/now`, 'POST', { owner: props.owner }); await load(); }, t('c_outsocial.acc_asked'));
const safe = (u) => typeof u === 'string' && (/^https:\/\//.test(u) || (u.startsWith('/') && !u.startsWith('//')));
</script>

<template>
    <section class="frame-card" aria-labelledby="so-acc">
        <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="refresh-cw" size="sm" /></span><h2 id="so-acc">{{ t('c_outsocial.acc_title') }}</h2></div>
        <p class="muted">{{ t('c_outsocial.acc_intro') }}</p>
        <PageSays :notice="notice" :error="error" :problems="problems" />
        <EmptyState v-if="loaded && !rows.length" icon="refresh-cw" :title="t('c_outsocial.acc_none')" :body="t('c_outsocial.acc_none_body')">
            <Link href="/connections/services" class="btn btn--ghost btn--sm">{{ t('c_outsocial.connect') }}</Link>
        </EmptyState>
        <ul v-else class="frame-list">
            <li v-for="a in rows" :key="a.id" class="frame-row so-acc">
                <div class="frame-row-main">
                    <span class="frame-row-t">{{ a.platform_name }}<template v-if="a.name"> · {{ a.name }}</template></span>
                    <span v-if="a.note" class="frame-row-s">{{ a.note }}</span>
                    <span v-if="!a.connected" class="frame-row-s">{{ t('c_outsocial.acc_not_connected') }}</span>
                    <span v-else-if="!a.allowed" class="frame-row-s">{{ t('c_outsocial.acc_not_allowed') }}</span>
                    <span v-if="a.way === 'export'" class="frame-row-s">{{ t('c_outsocial.acc_export') }} <a href="#so-get">{{ t('c_outsocial.get_title') }}</a></span>
                    <template v-if="a.on">
                        <span class="frame-row-s">{{ t('c_outsocial.acc_brought', { n: fmt.number(a.brought) }) }}<template v-if="a.read_at"> {{ t('c_outsocial.read_at', { when: fmt.dateTime(a.read_at) }) }}</template></span>
                        <span v-if="a.message" class="frame-row-s">{{ a.message }}</span>
                        <span v-if="a.permission" class="frame-row-s">{{ a.permission.how }}
                            <a v-if="safe(a.permission.link)" :href="a.permission.link" target="_blank" rel="noopener">{{ t('c_outsocial.at_service', { name: a.platform_name }) }}</a>
                            <a v-if="safe(a.permission.sign_in)" :href="a.permission.sign_in">{{ t('c_outsocial.sign_in_again') }}</a></span>
                    </template>
                    <Field v-else-if="a.way === 'connection' && a.connected && a.allowed" :label="t('c_outsocial.acc_days')" class="so-days">
                        <template #control="{ id }"><select :id="id" v-model="days[a.id]" class="select">
                            <option :value="undefined">{{ t('c_outsocial.acc_days_usual') }}</option>
                            <option v-for="d in [0, 7, 90, 365]" :key="d" :value="d">{{ t(`c_outsocial.acc_days_${d}`) }}</option>
                        </select></template>
                    </Field>
                </div>
                <span class="frame-row-end">
                    <span class="frame-chip" :class="`frame-chip--${CHIP[a.state] || 'warn'}`">{{ t(`c_outsocial.acc_state_${a.state}`) }}</span>
                    <template v-if="a.on">
                        <Btn variant="secondary" size="sm" :disabled="busy" :aria-label="t('c_outsocial.acc_now_one', { name: a.platform_name })" @click="now(a)">{{ t('c_outsocial.acc_now') }}</Btn>
                        <Btn variant="ghost" size="sm" :disabled="busy" :aria-label="t('c_outsocial.off_one', { name: a.platform_name })" @click="change(a, false)">{{ t('c_outsocial.off') }}</Btn>
                    </template>
                    <Btn v-else-if="a.way === 'connection' && a.connected && a.allowed" variant="secondary" size="sm" :disabled="busy" :aria-label="t('c_outsocial.on_one', { name: a.platform_name })" @click="change(a, true)">{{ t('c_outsocial.on') }}</Btn>
                </span>
            </li>
        </ul>
    </section>
</template>

<style scoped>
.so-acc { flex-wrap: wrap; align-items: flex-start; }
.so-acc .frame-row-main { flex: 1 1 16rem; gap: var(--space-1); }
.so-days { max-inline-size: 20rem; }
</style>
