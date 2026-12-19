<script setup>
/**
 * Ui/HardenedChip — marks a hardened (constitutionally protected) value.
 * Fixed title per the styleguide; lock glyph in gold.
 */
import Icon from '@/Components/Ui/Icon.vue';
import ReferenceText from './ReferenceText.vue';
import { useI18n } from 'vue-i18n';
import Hint from '@/Components/Ui/Hint.vue'; // lane F29-W3: the hint shows on hover, focus and tap

const { t } = useI18n();
</script>

<template>
    <Hint :text="t('c_references.rule_hint', 'Checked against the governing rules')" :label="t('c_references.constitutional_rule', 'Constitutional rule')">
        <span class="hardened">
            <Icon name="lock" size="sm" />
            <ReferenceText><slot>{{ t('c_references.constitutional_rule', 'Constitutional rule') }}</slot></ReferenceText>
        </span>
    </Hint>
</template>
