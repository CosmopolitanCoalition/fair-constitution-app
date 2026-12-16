/* Setup flow wave V1 (W-0768): the save helper of a setup step page, as a composable.
 *
 * PROP CONTRACT of every setup step page:
 *   - all data arrives through defineProps, with the prop `setup` (App\Support\SetupRun::props);
 *   - the page reads no shared Inertia page value, no secure context flag of the window, no
 *     local storage and no navigator value for a fact that is in props.setup.context;
 *   - every save goes through this composable.
 * The rehearsal mounts the same page with sample props, so a page that keeps the contract
 * shows the same way in the real flow and in the rehearsal, and saves nothing in the rehearsal.
 *
 *   const { busy, error, errors, send } = useSetupSubmit(() => props.setup, t);
 *   await send({ name }, { reload: true });
 */
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { csrfFetch } from '@/lib/csrf';
import { afterSave, firstError, redactAnswers, submitStep } from '@/lib/setupSubmit';

export function useSetupSubmit(getSetup, t = null) {
    const busy = ref(false);
    const error = ref(null);
    const errors = ref({});

    /**
     * Sends the answers. `reload` asks for a full page load after a real save (a new session).
     * `to` replaces the address to go to after a real save. In the rehearsal both are ignored:
     * the page always goes on to setup.next_url (afterSave). Gives the result of submitStep.
     */
    async function send(body, { reload = false, to = null } = {}) {
        const setup = getSetup();
        busy.value = true;
        error.value = null;
        errors.value = {};
        try {
            const result = await submitStep({
                setup,
                body,
                fetcher: (url, options) => csrfFetch(url, options, t),
            });
            if (!result.ok) {
                errors.value = result.errors ?? {};
                error.value = firstError(result);
                return result;
            }
            if (setup?.mode === 'rehearsal') {
                window.dispatchEvent(new CustomEvent('setup:answered', { detail: { step: setup.step, body: redactAnswers(body) } }));
            }
            // afterSave keeps the rehearsal on setup.next_url whatever `to` and `reload` say.
            const go = afterSave(setup, result, { reload, to });
            if (go.how === 'assign') window.location.assign(go.url);
            else if (go.how === 'reload') window.location.reload();
            else if (go.how === 'visit') router.visit(go.url);
            return result;
        } catch (e) {
            error.value = e?.message ?? String(e);
            return { ok: false, status: 0, error: error.value, errors: {} };
        } finally {
            busy.value = false;
        }
    }

    return { busy, error, errors, send };
}
