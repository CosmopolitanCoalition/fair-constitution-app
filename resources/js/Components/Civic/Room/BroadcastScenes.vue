<script setup>
/**
 * Scenes for a room broadcast. A scene is a layout, a title strip, a name strip and the choice to
 * show the person's own picture. The person sets scenes up before going live and switches between
 * them while live. Every change goes on air at once and is saved to the person's account.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { Clapperboard } from 'lucide-vue-next';
import Btn from '@/Components/Ui/Btn.vue';
import { applyScene, broadcast } from '@/lib/roomBroadcast.js';
import { CORNERS, defaultScenes, LAYOUTS, LIMITS, MAX_SCENES, newSceneId, normalizeScene, normalizeScenes, SIZES } from '@/lib/broadcastScenes.js';

const { t } = useI18n();
const tx = (k, p) => t('c_personal.bsc_' + k, p ?? {});

const open = ref(false);
const loaded = ref(false);
const scenes = ref([]);
const activeId = ref(null);
const picture = ref(null); // { url, width, height, bytes } or null
const limits = ref({ scenes: MAX_SCENES, picture_kb: 2048, picture_types: ['image/png', 'image/jpeg', 'image/webp'] });
const saveState = ref(''); // '' | saving | saved | failed
const pictureError = ref('');
const busy = ref(false);
let saveTimer = null;

const active = computed(() => scenes.value.find((s) => s.id === activeId.value) ?? null);
const isLive = computed(() => broadcast.phase === 'live' || broadcast.phase === 'starting');

function csrf() {
    return document.querySelector('meta[name="csrf-token"]')?.content ?? '';
}
function call(method, url, body) {
    const form = body instanceof FormData;
    return fetch(url, {
        method, credentials: 'same-origin', body: body === undefined ? undefined : form ? body : JSON.stringify(body),
        headers: { 'X-CSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json', ...(form || body === undefined ? {} : { 'Content-Type': 'application/json' }) },
    });
}

/** Put the scene that is on into the broadcast picture. */
function show() {
    applyScene(active.value, picture.value?.url ?? null);
}

async function load() {
    try {
        const r = await call('GET', '/broadcasts/scenes');
        if (!r.ok) return;
        const d = await r.json();
        limits.value = d.limits ?? limits.value;
        picture.value = d.picture ?? null;
        const saved = normalizeScenes(d.scenes);
        // A person with no saved scenes starts with three, one for each layout.
        scenes.value = saved.length ? saved : defaultScenes({ speaker: tx('default_speaker'), grid: tx('default_grid'), screen: tx('default_screen') });
        // A scene that is already on air stays on when the page changes.
        const onAir = broadcast.scene?.id;
        activeId.value = [onAir, d.active].find((id) => scenes.value.some((s) => s.id === id)) ?? scenes.value[0].id;
        show();
        // The watcher below runs for this first fill before the flag is set, so reading the scenes saves nothing.
        await nextTick();
        loaded.value = true;
    } catch { /* the scenes are an extra; the broadcast works without them */ }
}

async function send() {
    clearTimeout(saveTimer);
    saveTimer = null;
    try {
        // The list is sent inside the limits: a scene with an empty name is saved under its id.
        const r = await call('PUT', '/broadcasts/scenes', { scenes: normalizeScenes(scenes.value), active: activeId.value });
        saveState.value = r.ok ? 'saved' : 'failed';
    } catch { saveState.value = 'failed'; }
}
function save() {
    clearTimeout(saveTimer);
    saveState.value = 'saving';
    saveTimer = setTimeout(send, 800);
}

// Every change is shown in the broadcast at once and saved a moment later.
watch([scenes, activeId], () => { if (loaded.value) { show(); save(); } }, { deep: true });
// The picture choice in the live controls changes the layout of the scene that is on.
watch(() => broadcast.layout, (l) => { if (loaded.value && active.value && LAYOUTS.includes(l) && active.value.layout !== l) active.value.layout = l; });

function add() {
    if (scenes.value.length >= limits.value.scenes) return;
    const id = newSceneId(scenes.value.map((s) => s.id));
    scenes.value.push(normalizeScene({ id, name: tx('new_name', { n: scenes.value.length + 1 }), layout: 'grid' }));
    activeId.value = id;
}
function remove() {
    if (scenes.value.length <= 1 || !active.value) return;
    const i = scenes.value.findIndex((s) => s.id === activeId.value);
    scenes.value.splice(i, 1);
    activeId.value = scenes.value[Math.max(0, i - 1)].id;
}

async function upload(e) {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (!file) return;
    pictureError.value = '';
    if (!limits.value.picture_types.includes(file.type) || file.size > limits.value.picture_kb * 1024) {
        pictureError.value = tx('picture_refused', { mb: Math.round(limits.value.picture_kb / 1024) });
        return;
    }
    busy.value = true;
    try {
        const body = new FormData();
        body.append('picture', file);
        const r = await call('POST', '/broadcasts/scenes/picture', body);
        if (!r.ok) throw new Error(String(r.status));
        picture.value = (await r.json()).picture;
        if (active.value) active.value.picture = true;
        show();
    } catch {
        pictureError.value = tx('picture_refused', { mb: Math.round(limits.value.picture_kb / 1024) });
    } finally { busy.value = false; }
}
async function removePicture() {
    busy.value = true;
    try {
        const r = await call('DELETE', '/broadcasts/scenes/picture');
        if (r.ok) { picture.value = null; show(); }
    } catch { /* the picture stays; the person can try again */ } finally { busy.value = false; }
}

onMounted(load);
// A change made in the last moment before the page changes is still saved.
onBeforeUnmount(() => { if (saveTimer) send(); });
</script>

<template>
    <section v-if="loaded" class="space-y-2" :aria-label="tx('heading')">
        <!-- The scenes as buttons: one press puts a scene on. -->
        <div class="flex flex-wrap items-center gap-2">
            <span class="inline-flex items-center gap-1.5 text-xs font-medium"><Clapperboard :size="14" aria-hidden="true" />{{ tx('heading') }}</span>
            <Btn v-for="s in scenes" :key="s.id" size="sm" :variant="s.id === activeId ? 'primary' : 'secondary'" :pressed="s.id === activeId" @click="activeId = s.id">{{ s.name }}</Btn>
            <Btn size="sm" variant="ghost" :pressed="open" @click="open = !open">{{ open ? tx('close') : tx('edit') }}</Btn>
            <span class="text-xs text-gov-fg-muted" role="status">{{ saveState === 'saved' ? tx('saved') : saveState === 'failed' ? tx('save_failed') : '' }}</span>
        </div>
        <p class="text-xs text-gov-fg-muted">{{ isLive ? tx('hint_live') : tx('hint_idle') }}</p>

        <div v-if="open && active" class="space-y-3 rounded-lg border border-black/10 p-3 text-xs dark:border-white/10">
            <div class="grid gap-3 sm:grid-cols-2">
                <label class="block space-y-1"><span class="font-medium">{{ tx('name') }}</span>
                    <input v-model="active.name" type="text" :maxlength="LIMITS.name" class="form-input w-full rounded border-black/10 bg-transparent py-1 text-xs dark:border-white/10" />
                </label>
                <label class="block space-y-1"><span class="font-medium">{{ tx('layout') }}</span>
                    <select v-model="active.layout" class="form-select w-full rounded border-black/10 bg-transparent py-1 text-xs dark:border-white/10">
                        <option v-for="l in LAYOUTS" :key="l" :value="l">{{ tx('layout_' + l) }}</option>
                    </select>
                </label>
                <label class="block space-y-1 sm:col-span-2"><span class="font-medium">{{ tx('title') }}</span>
                    <input v-model="active.title" type="text" :maxlength="LIMITS.title" :placeholder="tx('title_hint')" class="form-input w-full rounded border-black/10 bg-transparent py-1 text-xs dark:border-white/10" />
                </label>
                <label class="block space-y-1"><span class="font-medium">{{ tx('lower_name') }}</span>
                    <input v-model="active.lower_name" type="text" :maxlength="LIMITS.lower_name" :placeholder="tx('lower_name_hint')" class="form-input w-full rounded border-black/10 bg-transparent py-1 text-xs dark:border-white/10" />
                </label>
                <label class="block space-y-1"><span class="font-medium">{{ tx('lower_note') }}</span>
                    <input v-model="active.lower_note" type="text" :maxlength="LIMITS.lower_note" :placeholder="tx('lower_note_hint')" class="form-input w-full rounded border-black/10 bg-transparent py-1 text-xs dark:border-white/10" />
                </label>
            </div>
            <p v-if="active.layout === 'screen'" class="text-gov-fg-muted">{{ tx('screen_note') }}</p>

            <!-- The person's own picture, for example a logo. One picture serves every scene. -->
            <fieldset class="space-y-2">
                <legend class="font-medium">{{ tx('picture') }}</legend>
                <div class="flex flex-wrap items-center gap-3">
                    <img v-if="picture" :src="picture.url" :alt="tx('picture_alt')" class="h-12 max-w-32 rounded border border-black/10 object-contain dark:border-white/10" />
                    <label class="inline-flex items-center gap-1.5"><span>{{ picture ? tx('picture_replace') : tx('picture_choose') }}</span>
                        <input type="file" :accept="limits.picture_types.join(',')" :disabled="busy" class="text-xs" @change="upload" />
                    </label>
                    <button v-if="picture" type="button" class="underline" :disabled="busy" @click="removePicture">{{ tx('picture_remove') }}</button>
                </div>
                <p class="text-gov-fg-muted">{{ tx('picture_rules', { mb: Math.round(limits.picture_kb / 1024) }) }}</p>
                <p v-if="pictureError" class="text-status-warning" role="alert">{{ pictureError }}</p>
                <div v-if="picture" class="flex flex-wrap items-center gap-3">
                    <label class="inline-flex items-center gap-1.5"><input v-model="active.picture" type="checkbox" class="rounded" /> {{ tx('picture_show') }}</label>
                    <label class="inline-flex items-center gap-1.5">{{ tx('picture_corner') }}
                        <select v-model="active.picture_corner" :disabled="!active.picture" class="form-select rounded border-black/10 bg-transparent py-1 text-xs dark:border-white/10">
                            <option v-for="c in CORNERS" :key="c" :value="c">{{ tx('corner_' + c) }}</option>
                        </select>
                    </label>
                    <label class="inline-flex items-center gap-1.5">{{ tx('picture_size') }}
                        <select v-model="active.picture_size" :disabled="!active.picture" class="form-select rounded border-black/10 bg-transparent py-1 text-xs dark:border-white/10">
                            <option v-for="z in SIZES" :key="z" :value="z">{{ tx('size_' + z) }}</option>
                        </select>
                    </label>
                </div>
            </fieldset>

            <div class="flex flex-wrap items-center gap-2">
                <Btn size="sm" variant="secondary" :disabled="scenes.length >= limits.scenes" @click="add">{{ tx('add') }}</Btn>
                <Btn size="sm" variant="ghost" :disabled="scenes.length <= 1" @click="remove">{{ tx('remove') }}</Btn>
            </div>
        </div>
    </section>
</template>
