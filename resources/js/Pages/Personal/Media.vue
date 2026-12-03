<script setup>
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';

const { t } = useI18n();
const error = ref('');
const path = ref('');
const items = ref([]);
const playing = ref(null);

async function load(p = '') {
    try {
        const r = await fetch(`/workspace/media/browse?path=${encodeURIComponent(p)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!r.ok) throw new Error((await r.json().catch(() => ({}))).message || `Request failed (${r.status})`);
        const out = await r.json();
        path.value = out.path; items.value = out.items; error.value = '';
    } catch (e) { error.value = e.message; }
}
onMounted(() => load());
const crumbs = computed(() => path.value ? path.value.split('/') : []);
const up = () => load(path.value.split('/').slice(0, -1).join('/'));
const src = it => `/workspace/media/stream?path=${encodeURIComponent(it.path)}`;
const pick = it => { if (it.dir) load(it.path); else playing.value = it; };
const siblings = computed(() => items.value.filter(i => !i.dir && i.kind !== 'image'));
const step = n => {
    const list = siblings.value; const i = list.findIndex(x => x.path === playing.value?.path);
    if (i >= 0 && list[i + n]) playing.value = list[i + n];
};
</script>

<template>
    <PageScaffold>
        <template #intro>{{ t('c_personal.md_intro') }}</template>
        <p v-if="error" role="alert" class="field-error">{{ error }} <a href="/connections/services">{{ t('c_personal.svc_goto') }}</a></p>

        <section v-if="playing" class="app-setting-card" aria-labelledby="md-now">
            <h2 id="md-now">{{ playing.name }}</h2>
            <video v-if="playing.kind === 'video'" :src="src(playing)" controls autoplay playsinline @ended="step(1)"></video>
            <audio v-else-if="playing.kind === 'audio'" :src="src(playing)" controls autoplay @ended="step(1)"></audio>
            <img v-else :src="src(playing)" :alt="playing.name">
            <div class="app-setting-actions">
                <button class="btn btn--secondary" @click="step(-1)">{{ t('c_personal.ws_prev') }}</button>
                <button class="btn btn--secondary" @click="step(1)">{{ t('c_personal.ws_next') }}</button>
                <button class="btn btn--secondary" @click="playing = null">{{ t('c_personal.md_close') }}</button>
            </div>
        </section>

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
video, img { max-width: 100%; max-height: 60vh; } audio { width: 100%; }
</style>
