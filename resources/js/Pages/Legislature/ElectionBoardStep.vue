<script setup>
/**
 * Work row W-1072: the guided step that names the members of the election board of a place.
 * The open seats card of the place leads here. A member of the legislature finds residents by
 * name, names them, and files the act (F-LEG-012). The legislature votes on the act, then on each
 * person named. Every word on this page comes from the server (props.words).
 */
import { ref } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';

defineOptions({ layout: AppShellV2 });
const props = defineProps({
    surface: { type: Object, required: true },
    legislature: { type: Object, required: true },
    state: { type: String, required: true },
    can: { type: Boolean, default: false },
    member: { type: Boolean, default: false },
    board: { type: Object, required: true },
    urls: { type: Object, required: true },
    words: { type: Object, required: true },
});
const page = usePage();
const q = ref('');
const found = ref(null);
const chosen = ref([]);
const busy = ref(false);
const error = ref('');

const taken = () => new Set([...props.board.seated, ...props.board.named, ...props.board.in_act, ...chosen.value].map(p => p.id));
async function search() {
    if (q.value.trim().length < 2) return;
    busy.value = true; error.value = '';
    try {
        const r = await fetch(props.urls.people + '?q=' + encodeURIComponent(q.value.trim()), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const data = await r.json().catch(() => ({}));
        found.value = Array.isArray(data.people) ? data.people : [];
    } catch (e) { found.value = []; } finally { busy.value = false; }
}
function add(person) { if (!taken().has(person.id)) chosen.value.push(person); }
function remove(person) { chosen.value = chosen.value.filter(p => p.id !== person.id); }
function file() {
    if (!props.can || !chosen.value.length || busy.value) return;
    router.post(props.urls.file, { nominees: chosen.value.map(p => p.id) }, { preserveScroll: true,
        onStart: () => { busy.value = true; error.value = ''; },
        onSuccess: () => { chosen.value = []; found.value = null; q.value = ''; },
        onError: errors => { error.value = Object.values(errors).flat().join(' '); },
        onFinish: () => { busy.value = false; },
    });
}
</script>

<template>
    <CivicPage :surface="surface" :title="words.title">
        <template #intro>{{ words.intro }}</template>
        <template #actions>
            <Link :href="legislature.href" class="btn btn--secondary"><Icon name="vote" size="sm" />{{ words.to_chamber }}</Link>
        </template>

        <p v-if="page.props.flash?.status" role="status" class="frame-card-foot">{{ page.props.flash.status }}</p>
        <p v-if="error || page.props.errors?.constitution" role="alert" class="field-error">{{ error || page.props.errors.constitution }}</p>

        <FrameCard :title="words.title" data-test="board-step">
            <ol class="ebs-steps">
                <li v-for="(step, i) in words.steps" :key="i">{{ step }}</li>
            </ol>
            <p class="frame-card-foot"><CivicChip :tone="state === 'active' ? 'ok' : 'info'" :icon="state === 'active' ? 'check' : 'clock'">{{ words.state }}</CivicChip></p>
        </FrameCard>

        <div class="frame-grid">
            <FrameCard :title="words.seated">
                <p class="frame-card-foot">{{ words.open_seats }}: {{ board.open }}</p>
                <ul class="frame-list">
                    <li v-for="p in board.seated" :key="p.id" class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ p.name }}</span></span></li>
                    <li v-if="!board.seated.length" class="frame-row"><span class="frame-row-main"><span class="frame-row-s">{{ words.none }}</span></span></li>
                </ul>
            </FrameCard>
            <FrameCard v-if="board.named.length" :title="words.named">
                <ul class="frame-list">
                    <li v-for="p in board.named" :key="p.id" class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ p.name }}</span></span></li>
                </ul>
            </FrameCard>
            <FrameCard v-if="board.in_act.length" :title="words.in_act">
                <ul class="frame-list">
                    <li v-for="p in board.in_act" :key="p.id" class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ p.name }}</span></span></li>
                </ul>
            </FrameCard>
        </div>

        <FrameCard v-if="state !== 'active'" :title="words.chosen" data-test="board-step-name">
            <p v-if="!member" class="frame-card-foot">{{ words.not_member }}</p>
            <template v-else-if="can">
                <form class="ebs-search" role="search" @submit.prevent="search">
                    <Field :label="words.find">
                        <template #control="{ id }"><input :id="id" v-model="q" class="field-input" type="search" maxlength="80" autocomplete="off"></template>
                    </Field>
                    <Btn type="submit" variant="secondary" :disabled="busy"><Icon name="search" size="sm" />{{ words.search }}</Btn>
                </form>
                <ul v-if="found" class="frame-list">
                    <li v-for="p in found" :key="p.id" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ p.name }}</span></span>
                        <Btn size="sm" variant="secondary" :disabled="taken().has(p.id)" @click="add(p)">{{ words.add }}</Btn>
                    </li>
                    <li v-if="!found.length" class="frame-row"><span class="frame-row-main"><span class="frame-row-s">{{ words.no_match }}</span></span></li>
                </ul>
                <ul class="frame-list">
                    <li v-for="p in chosen" :key="p.id" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ p.name }}</span></span>
                        <Btn size="sm" variant="ghost" @click="remove(p)">{{ words.remove }}</Btn>
                    </li>
                    <li v-if="!chosen.length" class="frame-row"><span class="frame-row-main"><span class="frame-row-s">{{ words.none }}</span></span></li>
                </ul>
                <div class="ebs-actions">
                    <Btn variant="primary" icon="check" :disabled="busy || !chosen.length" @click="file">{{ words.file }}</Btn>
                </div>
            </template>
            <p v-else class="frame-card-foot">{{ words.state }}</p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.ebs-steps { margin: 0; padding-inline-start: var(--space-5); display: grid; gap: var(--space-2); }
.ebs-search { display: flex; align-items: flex-end; gap: var(--space-3); flex-wrap: wrap; }
.ebs-actions { margin-block-start: var(--space-3); }
</style>
