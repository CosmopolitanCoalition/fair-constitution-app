<script setup>
/**
 * Civic/PublicSquare — Phase K-1 (the civic record plane, public square), in the one frame.
 *
 * Open resident discourse scoped to the viewer's association chain. Posting (F-SOC-001) is
 * residency-only (Art. I) — the page never 403s an un-associated viewer; it reads (public) and
 * shows the residency step instead of the form. There is NO removal control: the square is
 * uncensorable; the only removals are the four office-gated carve-outs, each logged.
 */
import { computed } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Field from '@/Components/Ui/Field.vue';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    threads: { type: Array, default: () => [] },
    jurisdictions: { type: Array, default: () => [] },
    isAssociated: { type: Boolean, default: false },
    selectedPlace: { type: Object, default: null },
    /** §③ lane 15 educational slice — community standards (own key). */
    standards: { type: Object, default: null },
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
        .post('/civic/square', { preserveScroll: true, onSuccess: () => create.reset('title', 'body') });
}

/* The sibling pages keep the place in view. */
const scope = computed(() => props.selectedPlace?.id || '');
const scoped = (path) => (scope.value ? `${path}?jurisdiction=${encodeURIComponent(scope.value)}` : path);
</script>

<template>
    <CivicPage :surface="surface" :title="selectedPlace ? $t('places.square_in', { name: selectedPlace.name }) : undefined" :area="t('c_civic_frame.area_square')">
        <template #intro>
            {{ t('c_civic.public_square.intro', 'The public square is open to every resident of the jurisdiction. Anyone associated may post; no one — operator, legislator, or judge — may remove a post on viewpoint. The only removals are four narrow, logged carve-outs (Art. I).') }}
        </template>
        <template #actions>
            <a v-if="canPost" href="#sq-post" class="btn btn--primary">{{ t('c_civic_frame.rb_sq_new_thread') }}</a>
            <Link :href="scoped('/civic/halls')" class="btn btn--ghost">{{ t('c_community.governance', 'Governance discussions') }}</Link>
            <Link :href="scoped('/rooms')" class="btn btn--ghost">{{ t('c_civic_frame.area_rooms') }}</Link>
        </template>

        <p v-if="flashStatus" class="civ-actions" role="status"><CivicChip tone="ok">{{ flashStatus }}</CivicChip></p>
        <p v-if="constitutionError" class="civ-actions" role="alert"><CivicChip tone="bad">{{ t('c_civic_frame.rb_not_filed') }}</CivicChip><span>{{ constitutionError }}</span></p>

        <FrameCard :title="t('c_civic.public_square.recent_threads', 'Recent threads')">
            <dl class="civ-stats">
                <div><dt>{{ $t('places.threads_in_view') }}</dt><dd>{{ threads.length }}</dd></div>
            </dl>
            <p class="civ-actions sq-meta">
                <CivicChip tone="info" icon="shield">{{ t('c_civic_frame.rb_sq_uncensorable') }}</CivicChip>
                <span class="civ-note">{{ selectedPlace ? $t('places.viewing', { name: selectedPlace.name }) : $t('places.association_view') }}</span>
            </p>
            <ul v-if="threads.length" class="frame-list">
                <li v-for="thread in threads" :key="thread.id">
                    <article class="sq-thread">
                        <h3 class="frame-row-t">{{ thread.title }}</h3>
                        <p class="frame-row-s">{{ t('c_civic.public_square.opened_by', { name: thread.author_display }) }}</p>
                        <ul class="sq-posts">
                            <li v-for="post in thread.posts" :key="post.id">
                                <p class="sq-body">{{ post.body }}</p>
                                <p class="civ-note">{{ post.author_display }} · {{ post.at }}</p>
                            </li>
                        </ul>
                    </article>
                </li>
            </ul>
            <EmptyState v-else icon="message-square" :title="t('c_civic.public_square.no_threads', 'No threads yet — any associated resident can open one.')">
                <a v-if="canPost" href="#sq-post" class="btn btn--secondary btn--sm">{{ t('c_civic_frame.rb_sq_new_thread') }}</a>
                <Link v-else href="/civic/residency" class="btn btn--secondary btn--sm">{{ t('c_civic.public_square.declare_residency', 'Declare residency →') }}</Link>
            </EmptyState>
        </FrameCard>

        <FrameCard v-if="canPost" id="sq-post" :title="t('c_civic_frame.rb_sq_new_thread')">
            <p v-if="selectedPlace" class="civ-note">{{ $t('places.filing_choices') }}</p>
            <form novalidate class="civ-form" @submit.prevent="submitCreate">
                <input type="hidden" name="form_id" value="F-SOC-001" />
                <Field :label="t('c_civic.public_square.jurisdiction', 'Jurisdiction')" :error="create.errors.jurisdiction_id">
                    <template #control="{ id }">
                        <select :id="id" v-model="create.jurisdiction_id" class="select">
                            <option v-for="j in jurisdictions" :key="j.id" :value="j.id">{{ j.name }}</option>
                        </select>
                    </template>
                </Field>
                <Field :label="t('c_civic.public_square.title_label', 'Title')" :error="create.errors.title" required>
                    <template #control="{ id, invalid, describedBy }">
                        <input :id="id" v-model="create.title" class="field-input" type="text"
                            :placeholder="t('c_civic.public_square.title_placeholder', 'What is this about?')" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                    </template>
                </Field>
                <Field :label="t('c_civic.public_square.post_label', 'Your post')" :error="create.errors.body" required>
                    <template #control="{ id, invalid, describedBy }">
                        <textarea :id="id" v-model="create.body" class="field-input" rows="4"
                            :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                    </template>
                </Field>
                <div class="civ-actions">
                    <button type="submit" class="btn btn--primary" :disabled="create.processing">{{ t('c_civic.public_square.post_to_square', 'Post to the square') }}</button>
                </div>
            </form>
        </FrameCard>
        <FrameCard v-else :title="t('c_civic_frame.rb_sq_who_title')">
            <p class="civ-note">{{ t('c_civic_frame.rb_sq_who_body') }}</p>
            <div class="civ-actions frame-card-foot">
                <Link href="/civic/residency" class="btn btn--primary btn--sm">{{ t('c_civic.public_square.declare_residency', 'Declare residency →') }}</Link>
            </div>
        </FrameCard>

        <!-- ─────────────── community standards (§③ lane 15 educational slice) -->
        <FrameCard v-if="standards" :title="t('c_civic.public_square.standards_title', 'Community standards')">
            <p><strong>{{ standards.headline }}</strong></p>
            <p class="civ-note">{{ standards.lede }}</p>
            <ul class="frame-list">
                <li v-for="c in standards.carve_outs" :key="c.key" class="sq-carve">
                    <p class="frame-row-t">{{ c.label }}</p>
                    <p>{{ c.what }}</p>
                    <details>
                        <summary class="sq-summary">{{ t('c_civic.public_square.why_the_line', 'Why this is the line') }}</summary>
                        <p class="civ-note">{{ c.why }}</p>
                        <p class="citation">{{ c.basis }}</p>
                    </details>
                </li>
            </ul>
            <p class="civ-actions frame-card-foot">
                <CivicChip tone="info" icon="shield">{{ t('c_civic.public_square.no_viewpoint_removal', 'No viewpoint removal exists.') }}</CivicChip>
                <span>{{ standards.no_viewpoint_path }}</span>
            </p>
            <p class="citation">{{ standards.logged }}</p>
        </FrameCard>

        <template #about>
            <p>
                {{ t('c_civic.public_square.about', "Reactions, follows, and per-user blocks stay local to your device and never federate. A post can be removed only under a logged carve-out (a judicial order, or protecting another's rights) — every such removal is itself a public, appealable record.") }}
            </p>
        </template>
    </CivicPage>
</template>

<style scoped>
.sq-meta { margin-block: var(--space-3); }
.sq-thread, .sq-carve { padding-block: var(--space-3); border-block-start: 1px solid var(--gov-border); min-inline-size: 0; }
.frame-list > li:first-child > .sq-thread, .frame-list > li.sq-carve:first-child { border-block-start: 0; }
.sq-thread h3 { margin: 0; font-size: var(--text-base); }
.sq-posts { list-style: none; margin: var(--space-2) 0 0; padding: 0; display: flex; flex-direction: column; gap: var(--space-2); }
.sq-body { white-space: pre-wrap; overflow-wrap: anywhere; margin: 0; }
.sq-carve p { margin: 0 0 var(--space-1); overflow-wrap: anywhere; }
.sq-summary { cursor: pointer; min-block-size: var(--frame-target, 2.75rem); display: flex; align-items: center; }
</style>
