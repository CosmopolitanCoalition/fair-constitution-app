<script setup>
/**
 * Work row W-1119, lane 3: the page of one recording: the player with the lines of the transcript as captions, the
 * download, and the acts of the host: publish by hand, put it into a content project, delete it (a private room only).
 * A recording with several parts plays them one after the other. The rules are on the server
 * (App\Services\Recordings\MeetingRecordings).
 */
import { computed, nextTick, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import Btn from '@/Components/Ui/Btn.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { csrfFetch } from '@/lib/csrf';
import { clockTime, findLength } from '@/lib/recordingPlayer.js';

const props = defineProps({
    recording: { type: Object, required: true },
    can: { type: Object, default: () => ({}) },
    /** The content project this person put the recording into, or null. */
    project: { type: String, default: null },
});
const { t } = useI18n();
const lf = useLocaleFormat();
const base = '/recordings/' + props.recording.id;
const files = computed(() => props.recording.files ?? []);
const at = ref(0);
const file = computed(() => files.value[at.value] ?? null);
const player = ref(null);
const broken = ref(false);

async function play(i, go = true) {
    if (!files.value[i]) return;
    at.value = i;
    broken.value = false;
    await nextTick();
    player.value?.load();
    if (go) player.value?.play?.()?.catch?.(() => {});
}
const audience = computed(() => {
    const r = props.recording;
    if (r.private) return t('c_recording.page_private');
    if (!r.published) return t('c_recording.page_waiting');
    return r.in_public_record ? t('c_recording.page_public') : t('c_recording.page_open');
});
const ending = computed(() => ({ device: t('c_recording.end_device'), disk: t('c_recording.end_disk') }[props.recording.end_reason] ?? null));

const busy = ref(false);
const error = ref('');
const notice = ref('');
const asked = ref(false);
async function act(url, method, done) {
    if (busy.value) return;
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        const response = await csrfFetch(url, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: '{}' }, t);
        const json = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(json.error || json.message || t('c_recording.error'));
        done(json);
    } catch (e) { error.value = e.message || t('c_recording.error'); } finally { busy.value = false; }
}
const publish = () => act(base + '/publish', 'POST', () => { notice.value = t('c_recording.publish_done'); router.reload({ preserveScroll: true }); });
const toProject = () => act(base + '/project', 'POST', (json) => router.visit(json.page));
const remove = () => act(base, 'DELETE', () => router.visit('/recordings'));
</script>

<template>
    <PageScaffold :title="recording.title">
        <template #intro>{{ t('c_recording.page_when', { when: lf.dateTime(recording.started_at) }) }}</template>

        <p class="rec-who" :class="{ 'rec-who--closed': recording.private || !recording.published }">{{ audience }}</p>
        <p class="muted">
            <span v-if="recording.by">{{ t('c_recording.page_by', { name: recording.by }) }} · </span>{{ t('c_recording.length', { time: clockTime(recording.seconds) }) }}
        </p>
        <p v-if="ending" class="muted">{{ ending }}</p>
        <p v-if="recording.saving" role="status">{{ t('c_recording.saving') }}</p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <template v-if="file">
            <video ref="player" class="rec-video" controls playsinline preload="metadata" :aria-label="t('c_recording.player', { title: recording.title })"
                @loadedmetadata="findLength(player)" @ended="play(at + 1)" @error="broken = true">
                <source :src="file.url" :type="file.type" @error="broken = true" />
                <track v-if="recording.transcripts.length" :key="file.captions" kind="captions" :src="file.captions" :label="t('c_recording.captions')" />
            </video>
            <p v-if="broken" role="alert">{{ t('c_recording.no_file') }}</p>
            <template v-if="files.length > 1">
                <p class="muted">{{ t('c_recording.parts_note', { count: files.length }) }}</p>
                <p class="rec-links">
                    <Btn v-for="(f, i) in files" :key="f.n" size="sm" :variant="i === at ? 'primary' : 'secondary'" :pressed="i === at" @click="play(i)">{{ t('c_recording.part', { n: i + 1, all: files.length }) }}</Btn>
                </p>
            </template>
        </template>
        <p v-else>{{ t('c_recording.no_file') }}</p>

        <p class="rec-links">
            <a v-for="(f, i) in files" :key="'d' + f.n" :href="f.url + '?download=1'" download>{{ t('c_recording.download') }}<template v-if="files.length > 1"> · {{ t('c_recording.part', { n: i + 1, all: files.length }) }}</template></a>
            <Link v-for="path in recording.transcripts" :key="path" :href="path">{{ t('c_recording.transcript') }}</Link>
            <Link v-if="recording.room" :href="recording.room">{{ t('c_recording.to_room') }}</Link>
            <Link href="/recordings">{{ t('c_recording.all') }}</Link>
        </p>

        <section v-if="can.publish" class="app-setting-card" aria-labelledby="rec-publish">
            <h2 id="rec-publish">{{ t('c_recording.publish_title') }}</h2>
            <p class="muted">{{ t('c_recording.publish_note') }}</p>
            <Btn variant="primary" :disabled="busy" @click="publish">{{ t('c_recording.publish_go') }}</Btn>
        </section>
        <section v-if="can.project || project" class="app-setting-card" aria-labelledby="rec-project">
            <h2 id="rec-project">{{ t('c_recording.project_title') }}</h2>
            <p v-if="project"><Link :href="project">{{ t('c_recording.project_open') }}</Link></p>
            <template v-else>
                <p class="muted">{{ t('c_recording.project_note') }}</p>
                <Btn variant="secondary" :disabled="busy" @click="toProject">{{ t('c_recording.project_go') }}</Btn>
            </template>
        </section>
        <section v-if="can.delete" class="app-setting-card" aria-labelledby="rec-delete">
            <h2 id="rec-delete">{{ t('c_recording.delete_title') }}</h2>
            <p class="muted" :role="asked ? 'alert' : undefined">{{ t('c_recording.delete_note') }}</p>
            <p class="rec-links">
                <template v-if="asked">
                    <Btn variant="danger" :disabled="busy" @click="remove">{{ t('c_recording.delete_yes') }}</Btn>
                    <Btn variant="ghost" @click="asked = false">{{ t('c_recording.cancel') }}</Btn>
                </template>
                <Btn v-else variant="secondary" @click="asked = true">{{ t('c_recording.delete_go') }}</Btn>
            </p>
        </section>
    </PageScaffold>
</template>

<style scoped>
.rec-who { border-inline-start: .25rem solid var(--gov-border); padding: .5rem .75rem; margin: 0 0 .5rem; }
.rec-who--closed { border-inline-start-color: var(--status-warning); }
.rec-video { display: block; inline-size: 100%; max-block-size: 75vh; background: #000; border-radius: .5rem; }
.rec-links { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem 1.25rem; }
.rec-links a { display: inline-flex; align-items: center; min-block-size: 2.75rem; }
:global([data-screen="tv"] .rec-who), :global([data-screen="tv"] .rec-links) { font-size: 1.4rem; }
</style>
