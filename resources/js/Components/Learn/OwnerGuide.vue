<script setup>
/*
 * W-0616 - the guide for a new node owner, shown on the Learn page at /learn?guide=new-owner.
 * The steps, their pages and the install commands come from lib/ownerGuide.js. Each page link
 * takes its address and its name from the page registry.
 */
import { ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Card from '@/Components/Ui/Card.vue';
import { OWNER_GUIDE_COMMANDS, OWNER_GUIDE_STEPS, stepPages } from '@/lib/ownerGuide.js';
import { jointText } from '@/lib/listText.js';

const { t } = useI18n({ useScope: 'global' });

const steps = OWNER_GUIDE_STEPS.map((step) => ({
    ...step,
    lineKeys: Array.from({ length: step.lines }, (_, i) => `c_personal.ogd_${step.id}_${i + 1}`),
    links: stepPages(step),
}));

// The id of the command that was copied last, so its button can say so.
const copied = ref(null);
async function copy(cmd) {
    try {
        await navigator.clipboard.writeText(cmd.command);
        copied.value = cmd.id;
    } catch (e) {
        copied.value = null;
    }
}
</script>

<template>
    <section class="stack owner-guide" aria-labelledby="ogd-title">
        <h2 id="ogd-title">{{ t('c_personal.ogd_title') }}</h2>
        <p>{{ t('c_personal.ogd_intro') }}</p>

        <ol class="ogd-steps" :aria-label="t('c_personal.ogd_steps_label')">
            <li v-for="(step, n) in steps" :id="`ogd-${step.id}`" :key="step.id">
                <Card>
                    <h3>{{ n + 1 }}. {{ t(`c_personal.ogd_${step.id}_title`) }}</h3>
                    <ol class="ogd-lines">
                        <li v-for="key in step.lineKeys" :key="key">{{ t(key) }}</li>
                    </ol>

                    <div v-if="step.commands" class="ogd-commands">
                        <div v-for="cmd in OWNER_GUIDE_COMMANDS" :key="cmd.id" class="ogd-command">
                            <span class="ogd-command-label">{{ t(`c_personal.ogd_command_${cmd.id}`) }}</span>
                            <code>{{ cmd.command }}</code>
                            <button type="button" class="btn" @click="copy(cmd)">
                                {{ copied === cmd.id ? t('c_personal.ogd_copied') : t('c_personal.ogd_copy') }}
                            </button>
                        </div>
                    </div>

                    <p v-if="step.note" class="gloss">{{ t(`c_personal.ogd_${step.id}_note`) }}</p>

                    <p class="ogd-uses">
                        <span>{{ t('c_personal.ogd_uses') }}</span>
                        <template v-for="(page, i) in step.links" :key="page.id">
                            <span v-if="i > 0">{{ jointText(i, step.links.length) }}</span>
                            <Link :href="page.href">{{ t(page.labelKey, page.label) }}</Link>
                        </template>
                    </p>
                </Card>
            </li>
        </ol>
    </section>
</template>

<style scoped>
.ogd-steps { list-style: none; padding: 0; display: grid; gap: 1rem; }
.ogd-lines { padding-inline-start: 1.5rem; display: grid; gap: .35rem; }
.ogd-lines > li { list-style: decimal; }
.ogd-commands { display: grid; gap: .75rem; margin-top: .75rem; }
.ogd-command { display: grid; gap: .35rem; }
.ogd-command code { display: block; padding: .5rem .75rem; overflow-x: auto; white-space: pre; border-radius: .375rem; background: var(--surface-sunken); }
.ogd-command .btn { justify-self: start; }
.ogd-command-label { font-weight: 600; }
.ogd-uses { margin-top: .75rem; }
.ogd-uses > span:first-child { margin-inline-end: .35rem; }
</style>
