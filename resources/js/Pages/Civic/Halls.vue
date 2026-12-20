<script setup>
/**
 * Civic/Halls — Phase K-1 (the civic record plane, halls of governance), in the one frame.
 *
 * Deliberation tied to live governance objects. Posting (F-SOC-001) and filing your own post as
 * testimony (F-SOC-002 → the append-only public_records seal, Art. II §2) are residency-only and
 * engine-routed. Halls are append-only; a thread sealed as testimony shows a sealed chip.
 */
import { computed, ref } from 'vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import Field from '@/Components/Ui/Field.vue';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    threads: { type: Array, default: () => [] },
    jurisdictions: { type: Array, default: () => [] },
    isAssociated: { type: Boolean, default: false },
    selectedPlace: { type: Object, default: null },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);
const formMeta = (id) => props.surface.forms?.find((f) => f.id === id);
const canPost = computed(() => props.isAssociated && Boolean(formMeta('F-SOC-001')));

const create = useForm({
    jurisdiction_id: props.jurisdictions[0]?.id ?? null,
    title: '',
    body: '',
});

function submitCreate() {
    create
        .transform((d) => ({ ...d, form_id: 'F-SOC-001' }))
        .post('/civic/halls', { preserveScroll: true, onSuccess: () => create.reset('title', 'body') });
}

const filing = ref(null);
function fileTestimony(thread, post) {
    filing.value = post.id;
    router.post('/civic/halls/testimony', {
        form_id: 'F-SOC-002',
        jurisdiction_id: thread.jurisdiction_id,
        thread_id: thread.id,
        post_id: post.id,
    }, { preserveScroll: true, onFinish: () => { filing.value = null; } });
}

const sealedCount = computed(() => props.threads.filter((th) => th.sealed).length);
const scope = computed(() => props.selectedPlace?.id || '');
const scoped = (path) => (scope.value ? `${path}?jurisdiction=${encodeURIComponent(scope.value)}` : path);
</script>

<template>
    <CivicPage :surface="surface" :title="selectedPlace ? $t('places.halls_in', { name: selectedPlace.name }) : undefined" :area="t('c_civic_frame.area_square')">
        <template #intro>
            {{ t('c_civic.halls.intro_before', 'The halls are where residents deliberate on bills, referendums, petitions, and committees. Filing your own post as') }}
            <em>{{ t('c_civic.halls.intro_testimony', 'testimony') }}</em>
            {{ t('c_civic.halls.intro_after', 'seals it into the append-only public record (Art. II §2). The post stays in the conversation; the civic act lands immutably on the chain.') }}
        </template>
        <template #actions>
            <a v-if="canPost" href="#halls-post" class="btn btn--primary">{{ t('c_civic_frame.rb_sq_new_thread') }}</a>
            <Link :href="scoped('/civic/square')" class="btn btn--ghost">{{ t('c_community.public', 'Public discussions') }}</Link>
            <Link :href="scoped('/rooms')" class="btn btn--ghost">{{ t('c_civic_frame.area_rooms') }}</Link>
        </template>

        <p v-if="flashStatus" class="civ-actions" role="status"><CivicChip tone="ok">{{ flashStatus }}</CivicChip></p>
        <p v-if="constitutionError" class="civ-actions" role="alert"><CivicChip tone="bad">{{ t('c_civic_frame.rb_not_filed') }}</CivicChip><span>{{ constitutionError }}</span></p>

        <FlowLaunchCards surface="civic.halls.speak" :subject="selectedPlace?.id ? 'jurisdiction:' + selectedPlace.id : ''" :level="3" />

        <FrameCard :title="t('c_civic.halls.deliberation', 'Deliberation')">
            <dl class="civ-stats">
                <div><dt>{{ $t('places.threads_in_view') }}</dt><dd>{{ threads.length }}</dd></div>
                <div><dt>{{ t('c_civic_frame.rb_halls_sealed_n') }}</dt><dd>{{ sealedCount }}</dd></div>
            </dl>
            <p class="civ-actions halls-meta">
                <CivicChip tone="info" icon="lock">{{ t('c_civic.halls.append_only_record', 'append-only record') }}</CivicChip>
                <span class="civ-note">{{ selectedPlace ? $t('places.viewing', { name: selectedPlace.name }) : $t('places.association_view') }}</span>
            </p>
            <ul v-if="threads.length" class="frame-list">
                <li v-for="thread in threads" :key="thread.id">
                    <article class="halls-thread">
                        <h3 class="frame-row-t halls-title">
                            <span>{{ thread.title }}</span>
                            <CivicChip v-if="thread.sealed" tone="ok" icon="check">{{ t('c_civic.halls.sealed_as_testimony', 'sealed as testimony') }}</CivicChip>
                        </h3>
                        <p class="frame-row-s">{{ t('c_civic.halls.opened_by', { name: thread.author_display }) }}</p>
                        <ul class="halls-posts">
                            <li v-for="post in thread.posts" :key="post.id" class="halls-post">
                                <p class="halls-body">{{ post.body }}</p>
                                <div class="civ-actions">
                                    <span class="civ-note">{{ post.author_display }} · {{ post.at }}</span>
                                    <button v-if="post.mine" type="button" class="btn btn--secondary btn--sm" :disabled="filing === post.id" @click="fileTestimony(thread, post)">
                                        {{ t('c_civic.halls.file_as_testimony', 'File as testimony') }}
                                    </button>
                                </div>
                            </li>
                        </ul>
                    </article>
                </li>
            </ul>
            <EmptyState v-else icon="message-square" :title="$t('places.no_discussions')">
                <a v-if="canPost" href="#halls-post" class="btn btn--secondary btn--sm">{{ t('c_civic_frame.rb_sq_new_thread') }}</a>
                <Link v-else href="/civic/residency" class="btn btn--secondary btn--sm">{{ t('c_civic.halls.declare_residency', 'Declare residency →') }}</Link>
            </EmptyState>
            <p class="civ-note frame-card-foot">{{ t('c_civic_frame.rb_halls_filing_note') }}</p>
        </FrameCard>

        <FrameCard v-if="canPost" id="halls-post" :title="t('c_civic_frame.rb_sq_new_thread')">
            <p v-if="selectedPlace" class="civ-note">{{ $t('places.filing_choices') }}</p>
            <form novalidate class="civ-form" @submit.prevent="submitCreate">
                <input type="hidden" name="form_id" value="F-SOC-001" />
                <Field :label="t('c_civic.halls.jurisdiction', 'Jurisdiction')" :error="create.errors.jurisdiction_id">
                    <template #control="{ id }">
                        <select :id="id" v-model="create.jurisdiction_id" class="select">
                            <option v-for="j in jurisdictions" :key="j.id" :value="j.id">{{ j.name }}</option>
                        </select>
                    </template>
                </Field>
                <Field :label="t('c_civic.halls.title_label', 'Title')" :error="create.errors.title" required>
                    <template #control="{ id, invalid, describedBy }">
                        <input :id="id" v-model="create.title" class="field-input" type="text"
                            :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                    </template>
                </Field>
                <Field :label="t('c_civic.halls.statement_label', 'Your statement')" :error="create.errors.body" required>
                    <template #control="{ id, invalid, describedBy }">
                        <textarea :id="id" v-model="create.body" class="field-input" rows="4"
                            :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                    </template>
                </Field>
                <div class="civ-actions">
                    <button type="submit" class="btn btn--primary" :disabled="create.processing">{{ t('c_civic.halls.post_to_halls', 'Post to the halls') }}</button>
                </div>
            </form>
        </FrameCard>
        <FrameCard v-else :title="t('c_civic_frame.rb_sq_who_title')">
            <p class="civ-note">{{ t('c_civic_frame.rb_halls_who_body') }}</p>
            <div class="civ-actions frame-card-foot">
                <Link href="/civic/residency" class="btn btn--primary btn--sm">{{ t('c_civic.halls.declare_residency', 'Declare residency →') }}</Link>
            </div>
        </FrameCard>

        <template #about>
            <p>
                {{ t('c_civic.halls.about', 'Testimony is your own statement entered into the record. You can seal only your own posts, only in the halls. A sealed record is immutable and appealable; corrections append a new record rather than rewriting the old one.') }}
            </p>
        </template>
    </CivicPage>
</template>

<style scoped>
.halls-meta { margin-block: var(--space-3); }
.halls-thread { padding-block: var(--space-3); border-block-start: 1px solid var(--gov-border); min-inline-size: 0; }
.frame-list > li:first-child > .halls-thread { border-block-start: 0; }
.halls-title { margin: 0; font-size: var(--text-base); display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); }
.halls-posts { list-style: none; margin: var(--space-2) 0 0; padding: 0; display: flex; flex-direction: column; gap: var(--space-3); }
.halls-body { white-space: pre-wrap; overflow-wrap: anywhere; margin: 0 0 var(--space-1); }
</style>
