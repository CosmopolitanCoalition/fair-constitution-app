<script setup>
import { computed, onMounted, ref } from 'vue';
import { sayToPage, useSpoken } from '@/lib/spokenAct';
import { playItem, player } from '@/lib/player';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';

const { t } = useI18n();
const error = ref('');
const path = ref('');
const items = ref([]);
async function load(p = '') {
    try {
        const r = await fetch(`/workspace/media/browse?path=${encodeURIComponent(p)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!r.ok) throw new Error((await r.json().catch(() => ({}))).message || `Request failed (${r.status})`);
        const out = await r.json();
        path.value = out.path; items.value = out.items; error.value = '';
    } catch (e) { error.value = e.message; }
}
useSpoken('media', a => {
    if (a === 'pause') player.value?.pause();
    else if (a === 'resume') { if (player.value) player.value.play(); else if (siblings.value.length) playing.value = siblings.value[0]; }
    else if (a === 'close') playing.value = null;
    else step(a === 'next' ? 1 : -1);
});
onMounted(() => load());
const crumbs = computed(() => path.value ? path.value.split('/') : []);
const up = () => load(path.value.split('/').slice(0, -1).join('/'));
const pick = it => { if (it.dir) load(it.path); else playItem(it, items.value); };
useSpoken('media', a => {
    if (a === 'resume' && !player.item) {
        const first = items.value.find(i => !i.dir && i.kind !== 'image');
        if (first) playItem(first, items.value);
    } else sayToPage('player', a);
});
onMounted(() => load());
</script>

<template>
    <PageScaffold>
        <template #intro>{{ t('c_personal.md_intro') }}</template>
        <p v-if="error" role="alert" class="field-error">{{ error }} <a href="/connections/services">{{ t('c_personal.svc_goto') }}</a></p>

        <section class="app-setting-card" aria-labelledby="md-list">
            <h2 id="md-list">/{{ crumbs.join('/') }}</h2>
            <button v-if="path" class="btn btn--secondary" @click="up">{{ t('c_personal.md_up') }}</button>
            <p v-if="!items.length && !error" class="muted">{{ t('c_personal.notes_none') }}</p>
            <ul class="ws-list">
                <li v-for="it in items" :key="it.path"><button class="btn btn--secondary" @click="pick(it)">{{ it.dir ? '📁' : it.kind === 'audio' ? '♪' : it.kind === 'image' ? '🖼' : '▶' }} {{ it.name }}</button></li>
            </ul>
        </section>
    </PageScaffold>
</template>

<style scoped>
.ws-list { list-style: none; padding: 0; } .ws-list li { margin-block: 0.3rem; }
</style>
