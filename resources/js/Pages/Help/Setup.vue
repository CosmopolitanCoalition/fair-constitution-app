<script setup>
/**
 * The help document of one outside service (W-0527, GET /help/setup/<service>): what a person needs, the steps
 * at the service, and what to do when it does not work. The words are in the catalogue c_setuphelp and the
 * shape in lib/setupHelp.json; docs/guides/setup/<service>.md holds the same text. The sign-in page of the
 * service shows as a QR code, so a person at a TV opens it on a phone. A step shows its picture when the
 * picture is on this box, and the video shows only when an address is set.
 */
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import QrCode from '@/Components/Sharing/QrCode.vue';
import Icon from '@/Components/Ui/Icon.vue';
import '../../../css/cga/box-space.css';

const props = defineProps({
    service: { type: String, required: true },
    help: { type: Object, required: true },
    pictures: { type: Object, default: () => ({}) },
});
const { t } = useI18n();
const w = (k, a) => t('c_setuphelp.' + k, a || {});
const own = k => w(props.service + '_' + k);
</script>

<template>
    <MePage settings :title="own('title')">
        <template #intro>{{ own('intro') }}</template>
        <article class="wz-card" :data-help="service">
            <div class="wz-links">
                <a class="btn btn--primary" :href="help.setup">{{ w('ui_setup') }}</a>
                <a v-if="help.console" class="btn btn--secondary" :href="help.console" target="_blank" rel="noopener noreferrer"><Icon name="external-link" size="sm" />{{ w('ui_open', { name: help.name }) }}</a>
                <a v-if="help.video" class="btn btn--secondary" :href="help.video" target="_blank" rel="noopener noreferrer" data-setup-video><Icon name="play" size="sm" />{{ w('ui_video') }}</a>
            </div>
            <h2>{{ w('ui_need') }}</h2>
            <ul><li v-for="n in help.need" :key="n">{{ own('need' + n) }}</li></ul>
            <h2>{{ w('ui_steps') }}</h2>
            <ol class="help-steps">
                <li v-for="n in help.steps" :key="n">
                    {{ own('step' + n) }}
                    <img v-if="pictures[n]" :src="pictures[n]" :alt="w('ui_picture', { n })" loading="lazy">
                </li>
            </ol>
            <p class="frame-row-s">{{ w('ui_changes') }}</p>
            <h2>{{ w('ui_after') }}</h2>
            <p>{{ own('after') }}</p>
            <h2>{{ w('ui_wrong') }}</h2>
            <ul><li v-for="n in help.wrong" :key="n">{{ own('wrong' + n) }}</li></ul>
            <template v-if="help.console">
                <p>{{ w('ui_scan', { name: help.name }) }}</p>
                <QrCode :value="help.console" :label="w('ui_scan', { name: help.name })" />
            </template>
        </article>
    </MePage>
</template>

<style scoped>
.help-steps { list-style: decimal; padding-inline-start: 1.75rem; }
.help-steps li { margin-block: var(--space-3); }
.help-steps img { display: block; max-inline-size: 100%; block-size: auto; margin-block-start: var(--space-2); border-radius: var(--radius-md, .5rem); }
</style>
