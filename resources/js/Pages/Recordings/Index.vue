<script setup>
/**
 * Work row W-1119, lane 3: the recordings of meetings and calls this person may watch, newest first. With the address of
 * a room (?kind=&id=) only those of that room. The rules are on the server (App\Services\Recordings\MeetingRecordings).
 */
import { ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { clockTime } from '@/lib/recordingPlayer.js';

const props = defineProps({
    list: { type: Object, default: () => ({ rows: [], next: null }) },
    room: { type: Object, default: null },
});
const { t } = useI18n();
const lf = useLocaleFormat();
const rows = ref([...(props.list.rows ?? [])]);
const next = ref(props.list.next ?? null);
const busy = ref(false);
const error = ref(false);
const state = (r) => (r.saving ? t('c_recording.saving') : r.private ? t('c_recording.private') : r.published ? t('c_recording.published') : t('c_recording.waiting'));

async function more() {
    if (busy.value || !next.value) return;
    busy.value = true;
    error.value = false;
    try {
        const q = new URLSearchParams({ before: next.value, ...(props.room ? { kind: props.room.kind, id: props.room.id } : {}) });
        const response = await fetch('/recordings/rows?' + q, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!response.ok) throw new Error('rows');
        const json = await response.json();
        rows.value.push(...json.rows);
        next.value = json.next;
    } catch { error.value = true; } finally { busy.value = false; }
}
</script>

<template>
    <PageScaffold :title="room ? t('c_recording.list_of', { title: room.title }) : t('c_recording.list_title')">
        <template #intro>{{ t('c_recording.list_intro') }}</template>
        <p v-if="room" class="rec-links">
            <Link v-if="room.path" :href="room.path">{{ t('c_recording.to_room') }}</Link>
            <Link href="/recordings">{{ t('c_recording.all') }}</Link>
        </p>
        <template v-if="!rows.length && !next">
            <p>{{ t('c_recording.list_none') }}</p>
            <p class="muted">{{ t('c_recording.list_how') }}</p>
        </template>
        <ul v-else class="rec-rows">
            <li v-for="r in rows" :key="r.id">
                <Link :href="r.page" class="rec-row">
                    <Icon name="film" />
                    <span class="rec-row__main">
                        <strong>{{ r.title }}</strong>
                        <span class="muted">{{ lf.dateTime(r.started_at) }} · {{ t('c_recording.length', { time: clockTime(r.seconds) }) }}</span>
                    </span>
                    <span class="rec-row__state"><Icon v-if="r.private" name="lock" size="sm" />{{ state(r) }}</span>
                </Link>
            </li>
        </ul>
        <p v-if="error" role="alert">{{ t('c_recording.error') }}</p>
        <p v-if="next"><Btn variant="secondary" :disabled="busy" @click="more">{{ busy ? t('c_recording.busy') : t('c_recording.more') }}</Btn></p>
    </PageScaffold>
</template>

<style scoped>
.rec-links { display: flex; flex-wrap: wrap; gap: .5rem 1.25rem; }
.rec-links a { display: inline-flex; align-items: center; min-block-size: 2.75rem; }
.rec-rows { list-style: none; margin: 1rem 0; padding: 0; display: grid; gap: .6rem; }
.rec-row { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem .85rem; min-block-size: 3.25rem; padding: .75rem .9rem; border: 1px solid var(--gov-border); border-radius: .6rem; color: inherit; text-decoration: none; }
.rec-row:hover strong { text-decoration: underline; }
.rec-row:focus-visible { outline: 3px solid var(--accent); outline-offset: 2px; }
.rec-row__main { flex: 1 1 14rem; display: grid; min-inline-size: 0; overflow-wrap: anywhere; }
.rec-row__state { display: inline-flex; align-items: center; gap: .35rem; font-size: .9rem; }
:global([data-screen="tv"] .rec-row) { font-size: 1.5rem; padding: 1.1rem 1.25rem; }
:global([data-screen="tv"] .rec-row .rec-row__state) { font-size: 1.25rem; }
</style>
