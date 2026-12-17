/**
 * The header name of a paired screen.
 *
 * A small box with no node of its own can show the pages of a node as a paired screen. The node
 * shares `pairedScreen` ({ device, room }) only for such a session (App\Services\Devices\PairedScreen).
 * The header then names the screen with the node, for example "Discovery, a screen of Voyager",
 * so a person can tell the screen from the node itself. Every other session shows the node name.
 *
 * This file holds a plain function only, so a test can run it with no browser.
 */

/**
 * The header text for a paired screen, or null when the session is not a paired screen.
 *
 * @param {{device?: string, room?: string|null}|null|undefined} paired  the shared prop pairedScreen
 * @param {string} node  the name of the node
 * @param {(key: string, values: object) => string} t  the translate function of the catalogue
 */
export function pairedScreenTitle(paired, node, t) {
    const device = typeof paired?.device === 'string' ? paired.device.trim() : '';
    if (!device) return null;
    const room = typeof paired.room === 'string' ? paired.room.trim() : '';
    if (room) {
        return t('c_gap_shell_operator.app_shell_v2.paired_screen_room', { device, room, node });
    }
    return t('c_gap_shell_operator.app_shell_v2.paired_screen', { device, node });
}
