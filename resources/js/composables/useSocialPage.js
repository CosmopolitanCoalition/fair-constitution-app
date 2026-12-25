/** W-1114: the state every page of the social media manager keeps: busy, one error, its problems and one notice. */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';

export function useSocialPage() {
    const { t } = useI18n();
    const busy = ref(false), error = ref(''), notice = ref(''), problems = ref([]);
    /** Runs one act. Answers what it gave, or null when the box refused; the page then shows why. */
    async function run(act, done = '') {
        busy.value = true; error.value = ''; notice.value = ''; problems.value = [];
        try {
            const out = await act();
            notice.value = done;
            return out ?? true;
        } catch (e) {
            error.value = e.message || t('c_outsocial.failed');
            problems.value = (e.problems || []).filter((p) => p !== error.value);
            return null;
        } finally { busy.value = false; }
    }
    return { busy, error, notice, problems, run };
}
