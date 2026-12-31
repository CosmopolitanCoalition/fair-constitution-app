/**
 * Remote login and sound of this box, for the first start and the page /node/controls
 * (App\Http\Controllers\Node\BoxControlController). The box applies a choice some seconds later, so
 * the state is read again: every 2 seconds while a choice waits, else every 10 seconds.
 *
 *   state     what the box said last, or null while nothing came yet
 *   refused   true when this device may not use the controls
 *   login, sound, voice   the value that shows: the choice that waits, else what the box has now
 *   ask(path, data)   sends a choice; resolves to the answer, or to null when it was refused (error has the words)
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { csrfFetch } from '@/lib/csrf.js'

const URL = '/api/box-control'

/** The login password and the private login key that show now. Only the memory of the page has them. They live from one step of the first
 *  start to the next, and the page clears them when the person leaves (forgetPassword). */
export const shownPassword = ref('')
export const shownKey = ref('')
export const forgetPassword = () => { shownPassword.value = ''; shownKey.value = '' }

export function useBoxControl({ initial = null, failed = () => '' } = {}) {
    const state = ref(initial)
    const refused = ref(false)
    const busy = ref(false)
    const error = ref('')
    let timer = null, gone = false, listens = false

    async function load() {
        try {
            const r = await fetch(URL, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            // 401, 403, 423: this device may not. Any other failure is a moment without an answer.
            if ([401, 403, 423].includes(r.status)) { refused.value = true; return }
            if (!r.ok) return
            const j = await r.json()
            // Only an answer of the box controls counts.
            if (typeof j?.helper !== 'string') return
            if (!busy.value) { state.value = j; refused.value = false }
        } catch { /* the last state stays; the next look asks again */ }
    }
    async function look() {
        if (!busy.value) await load()
        if (gone || refused.value) return
        timer = setTimeout(look, state.value?.asked || listens ? 2000 : 10000)
        // In a test under Node the pause never holds the process open. A browser has no unref.
        timer?.unref?.()
    }
    /* The open login panel tells the box that a computer at home may ask now. While it is open the page looks often. */
    async function listen(open) {
        listens = open
        try { await csrfFetch(URL + '/listen', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ open }), keepalive: !open }) } catch { /* the next minute says it again */ }
        if (open && !gone) { clearTimeout(timer); timer = setTimeout(look, 1000); timer?.unref?.() }
    }
    async function ask(path, data) {
        if (busy.value) return null
        busy.value = true; error.value = ''
        try {
            const r = await csrfFetch(URL + '/' + path, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(data) })
            const j = await r.json().catch(() => ({}))
            if (!r.ok) throw new Error((j.errors && Object.values(j.errors)[0]?.[0]) || j.message || failed())
            // The password and the key of the answer go to the caller only. They are never part of the state.
            const { password = null, private_key: key = null, ...rest } = j
            state.value = rest
            clearTimeout(timer)
            timer = setTimeout(look, 2000)
            timer?.unref?.()
            return { password, key }
        } catch (e) { error.value = e.message || failed(); return null } finally { busy.value = false }
    }
    onMounted(look)
    onBeforeUnmount(() => { gone = true; clearTimeout(timer) })

    const login = computed(() => ({ ...(state.value?.remote_login || {}), ...(state.value?.asked ? state.value.wanted?.remote_login : {}) }))
    const sound = computed(() => {
        const s = state.value?.sound || {}
        const w = (state.value?.asked && state.value.wanted?.sound) || {}
        return { available: s.available === true, sinks: s.sinks || [], sink: w.sink ?? (s.sinks || []).find((x) => x.default)?.name ?? null, volume: w.volume ?? s.volume ?? null, mute: w.mute ?? s.mute ?? false }
    })
    const voice = computed(() => ({ ...(state.value?.voice || {}), ...(state.value?.asked ? state.value.wanted?.voice : {}) }))
    return { state, refused, busy, error, login, sound, voice, ask, listen }
}
