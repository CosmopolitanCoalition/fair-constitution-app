<script setup>
/**
 * W-1037: what a moved site did not take with it. Keys and sign-ins are named, never copied; each
 * has the page where the owner sets it again. `links` is false on the old box: the keys are there.
 */
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import { LEFT_HREF } from '@/lib/siteMoves.js';

defineProps({ left: { type: Object, default: () => ({ keys: [], stays: [] }) }, links: Boolean });
const { t } = useI18n({ useScope: 'global' });
</script>

<template>
    <div v-if="(left.keys || []).length" class="mv-left">
        <h4>{{ t('c_zo_sites.mv_keys_title') }}</h4>
        <p class="muted">{{ t('c_zo_sites.mv_keys_note') }}</p>
        <ul class="frame-list">
            <li v-for="k in left.keys" :key="k.code + k.name" class="frame-row mv-row">
                <span class="frame-row-main"><span class="frame-row-t">{{ t(`c_zo_sites.mv_key_${k.code}`, { name: k.name }) }}</span><span class="frame-row-s">{{ t(`c_zo_sites.mv_key_${k.code}_do`) }}</span></span>
                <span v-if="links && LEFT_HREF[k.code]" class="frame-row-end"><Link :href="LEFT_HREF[k.code]" class="btn btn--secondary btn--sm"><Icon name="key" size="sm" />{{ t('c_zo_sites.mv_key_open') }}</Link></span>
            </li>
        </ul>
    </div>
    <div v-if="(left.stays || []).length" class="mv-left">
        <h4>{{ t('c_zo_sites.mv_stays_title') }}</h4>
        <ul><li v-for="s in left.stays" :key="s.code">{{ t(`c_zo_sites.mv_stay_${s.code}`, { n: s.count }) }}</li></ul>
    </div>
</template>

<style scoped>
.muted { color: var(--gov-fg-muted); }
.mv-left { display: grid; gap: var(--space-2); }
.mv-left h4, .mv-left p { margin: 0; }
.mv-row { flex-wrap: wrap; }
.mv-row .frame-row-main { flex: 1 1 14rem; }
</style>
