<?php

namespace App\Services\Display;

use App\Services\Assistant\RoomDevices;
use App\Services\Assistant\Voice\CommandWords;
use App\Services\Credentials\CredentialAccess;
use App\Services\Credentials\ServiceUses;
use App\Services\Integrations\DeviceActions;
use App\Services\Integrations\Integrations;
use App\Services\Node\NodeChoices;
use Illuminate\Support\Facades\DB;

/**
 * Lane layouts-undo (W-0735) - the state a spoken device, media or mode command is about to replace.
 *
 * Before a command runs, this class reads the state it will change from the same place the command
 * changes it: Home Assistant for a light or the television, the room device service for the volume,
 * the speaker and the camera, and the person's own choices for the answer style and the model.
 * It returns the words that set that state back. The words go through the same command path when
 * the person says "undo that", so every permission check runs again.
 *
 * A command it cannot read the state for is still marked, with no prior state, so undo says plainly
 * that it cannot undo it and never reaches past it to an older action. A command that sends, posts
 * or buys something is marked as one that cannot be taken back.
 */
class SpokenUndo
{
    /*
     * Wave R: the words are word lists of the person's language (CommandWords, keys spoken_words_* of
     * c_spoken). The commands themselves are read by the lists VoiceCommands reads (style_*, brain_*,
     * sound_*, tv_*, thing_*). The lists of this class:
     *   undo_message_words   first words that send, post or spend something. Such an action cannot be taken back.
     *   undo_action_words    first words that change a device, the player or a mode. When the state is not
     *                        read, the action is marked with no prior state.
     *   undo_page_step       a step through the calendar or the mail list. It moves a page only and is no action.
     *   undo_<list>          the sentence that takes an act back, one entry, read by the command list <list>
     *                        of the same language ("undo_sound_set": "set the volume to {name}").
     */

    public function __construct(
        private readonly Integrations $integrations,
        private readonly RoomDevices $room,
        private readonly NodeChoices $choices,
        private readonly DeviceActions $devices,
    ) {}

    /**
     * What the command will replace, or null when the words are not an action.
     * $t is lower case with no punctuation, as VoiceCommands gives it.
     *
     * @return array{kind: string, prior: ?array<string, mixed>, inverse: ?string}|null
     */
    public function before(string $userId, string $t): ?array
    {
        $lex = CommandWords::current();
        if (preg_match('/^'.$lex->part('undo_message_words').CommandWords::AFTER.'/u', $t)) {
            return ['kind' => 'message', 'prior' => null, 'inverse' => null];
        }

        return rescue(fn () => $this->mode($userId, $t) ?? $this->room($userId, $t) ?? $this->home($userId, $t), null, false)
            ?? (! $lex->is('undo_page_step', $t) && preg_match('/^'.$lex->part('undo_action_words').CommandWords::AFTER.'/u', $t) ? ['kind' => 'device', 'prior' => null, 'inverse' => null] : null);
    }

    /**
     * True when the command's answer says it was done. A refusal or a failure changed nothing,
     * so nothing is recorded for it.
     */
    public static function succeeded(string $t, ?string $said): bool
    {
        if ($said === null) {
            return false;
        }
        if ($said === '' || in_array($said, [__('Done.'), __('Sound on.'), __('Camera on.'), __('Camera off.'), __('Using the local model.'), __('Using the main model.')], true)) {
            return true;
        }

        // The volume answer in the language it was said in, with any number in the place of the value.
        return (bool) preg_match('/^'.str_replace('0000', '\d+', preg_quote(__('Volume :value.', ['value' => '0000']), '/')).'$/u', $said);
    }

    /**
     * The answer style and the model: the person's own choices.
     *
     * @return array{kind: string, prior: ?array<string, mixed>, inverse: ?string}|null
     */
    private function mode(string $userId, string $t): ?array
    {
        $v = $this->choices->get($userId, 'voice') ?? [];
        $lex = CommandWords::current();
        if ($lex->is('style_short', $t) || $lex->is('style_long', $t)) {
            $short = ! empty($v['short']);

            return ['kind' => 'mode', 'prior' => ['short' => $short], 'inverse' => self::sentence($short ? 'style_short' : 'style_long')];
        }
        if ($lex->is('style_aloud', $t) || $lex->is('style_silent', $t)) {
            $aloud = ! array_key_exists('read_aloud', $v) || (bool) $v['read_aloud'];

            return ['kind' => 'mode', 'prior' => ['read_aloud' => $aloud], 'inverse' => self::sentence($aloud ? 'style_aloud' : 'style_silent')];
        }
        if ($lex->is('brain_local', $t) || $lex->is('brain_main', $t)) {
            $local = ($v['brain'] ?? 'main') === 'local';

            return ['kind' => 'mode', 'prior' => ['brain' => $local ? 'local' : 'main'], 'inverse' => self::sentence($local ? 'brain_local' : 'brain_main')];
        }

        return null;
    }

    /**
     * The speaker, the microphone and the camera of the box with the display.
     *
     * @return array{kind: string, prior: ?array<string, mixed>, inverse: ?string}|null
     */
    private function room(string $userId, string $t): ?array
    {
        $lex = CommandWords::current();
        $volume = $lex->is('sound_up', $t) || $lex->is('sound_down', $t) || $lex->name('sound_up_by', $t) !== null || $lex->name('sound_down_by', $t) !== null
            || $lex->is('sound_louder', $t) || $lex->is('sound_quieter', $t) || $lex->name('sound_set', $t) !== null;
        $mute = $lex->is('sound_mute', $t) || $lex->is('sound_unmute', $t);
        $camera = $lex->is('sound_camera_on', $t) || $lex->is('sound_camera_off', $t);
        if (! $volume && ! $mute && ! $camera) {
            return null;
        }
        $state = $this->room->allowed($userId) ? $this->room->state() : null;
        if ($volume) {
            $now = $state['speaker']['volume'] ?? null;

            return is_numeric($now)
                ? ['kind' => 'media', 'prior' => ['volume' => (int) $now], 'inverse' => self::sentence('sound_set', (string) max(0, min(100, (int) $now)))]
                : ['kind' => 'media', 'prior' => null, 'inverse' => null];
        }
        if ($mute) {
            $now = $state['speaker']['muted'] ?? null;

            return is_bool($now) ? ['kind' => 'media', 'prior' => ['muted' => $now], 'inverse' => self::sentence($now ? 'sound_mute' : 'sound_unmute')] : ['kind' => 'media', 'prior' => null, 'inverse' => null];
        }
        $now = $state['camera']['on'] ?? null;

        return is_bool($now) ? ['kind' => 'device', 'prior' => ['camera' => $now], 'inverse' => self::sentence($now ? 'sound_camera_on' : 'sound_camera_off')] : ['kind' => 'device', 'prior' => null, 'inverse' => null];
    }

    /**
     * A light, a switch or a fan by its name, and the television, through Home Assistant.
     * A name that is a device the person connected directly is run by that device's template,
     * which cannot tell its state: such an action is marked with no prior state.
     *
     * @return array{kind: string, prior: ?array<string, mixed>, inverse: ?string}|null
     */
    private function home(string $userId, string $t): ?array
    {
        $tv = null;
        $on = null;
        $name = null;
        $lex = CommandWords::current();
        if ($lex->is('tv_on', $t) || $lex->is('tv_off', $t)) {
            $tv = 'power';
        } elseif ($lex->is('tv_pause', $t) || $lex->is('tv_play', $t)) {
            $tv = 'play';
        } elseif ($lex->is('tv_mute', $t) || $lex->is('tv_unmute', $t)) {
            $tv = 'mute';
        } elseif ($lex->name('tv_source', $t) !== null) {
            $tv = 'source';
        } else {
            // A light or a switch by its name. The lists are tried in the order VoiceCommands tries them.
            foreach (['on' => 'on', 'off' => 'off', 'on_after' => 'on', 'off_after' => 'off'] as $list => $way) {
                if ($name === null && ($name = $lex->name('thing_'.$list, $t)) !== null) {
                    $on = $way;
                }
            }
        }
        if ($tv === null && $name === null) {
            return null;
        }
        $unknown = ['kind' => $tv === 'play' ? 'media' : 'device', 'prior' => null, 'inverse' => null];
        // The spoken commands try a directly connected device first. Its template cannot tell its state.
        if ($this->devices->find($userId, $tv !== null ? 'tv' : (string) $name) !== null) {
            return $unknown;
        }
        $client = $this->quietClient($userId);
        if (! $client) {
            return $unknown;
        }
        if ($tv !== null) {
            $entity = (string) ($this->integrations->load($userId, 'home_assistant')['config']['tv_entity'] ?? '');
            if ($entity === '') {
                return $unknown;
            }
            $s = $client->get('/api/states/'.$entity)->json();
            $state = is_array($s) ? (string) ($s['state'] ?? '') : '';
            if ($state === '' || $state === 'unavailable' || $state === 'unknown') {
                return $unknown;
            }

            return match ($tv) {
                'power' => ['kind' => 'device', 'prior' => ['state' => $state], 'inverse' => self::sentence($state === 'off' ? 'tv_off' : 'tv_on')],
                'play' => in_array($state, ['playing', 'paused'], true)
                    ? ['kind' => 'media', 'prior' => ['state' => $state], 'inverse' => self::sentence($state === 'playing' ? 'tv_play' : 'tv_pause')] : $unknown,
                'mute' => is_bool($s['attributes']['is_volume_muted'] ?? null)
                    ? ['kind' => 'media', 'prior' => ['muted' => $s['attributes']['is_volume_muted']], 'inverse' => self::sentence($s['attributes']['is_volume_muted'] ? 'tv_mute' : 'tv_unmute')] : $unknown,
                default => is_string($s['attributes']['source'] ?? null) && trim($s['attributes']['source']) !== ''
                    ? ['kind' => 'device', 'prior' => ['source' => $s['attributes']['source']], 'inverse' => self::sentence('tv_source', self::words($s['attributes']['source']))] : $unknown,
            };
        }
        // The same match the light command makes: the friendly name, with or without the word "light".
        $want = $lex->withoutTail('home_light', (string) $name);
        $light = $want.' '.($lex->words('home_light')[0] ?? '');
        foreach ($client->get('/api/states')->json() ?? [] as $s) {
            $domain = explode('.', (string) ($s['entity_id'] ?? ''))[0];
            if (! in_array($domain, ['light', 'switch', 'fan', 'scene'], true)) {
                continue;
            }
            $n = mb_strtolower((string) ($s['attributes']['friendly_name'] ?? ''));
            if ($n !== $name && $n !== $want && $n !== $light) {
                continue;
            }
            $state = (string) ($s['state'] ?? '');
            // A scene has no off. A state that is not on or off was not read.
            if ($domain === 'scene' || ! in_array($state, ['on', 'off'], true)) {
                return $unknown;
            }

            return ['kind' => 'device', 'prior' => ['entity' => (string) $s['entity_id'], 'state' => $state], 'inverse' => self::sentence($state === 'on' ? 'thing_on' : 'thing_off', (string) $name)];
        }

        return $unknown;
    }

    /**
     * The Home Assistant client, or null when the use in force may not reach it. The read here comes
     * before the command runs. A use that is not given is not refused here, so no refusal is noted
     * for words that another command answers. The command itself refuses when it is the one that needs it.
     */
    private function quietClient(string $userId): ?\Illuminate\Http\Client\PendingRequest
    {
        $row = DB::table('user_integrations')->where('user_id', $userId)->where('provider', 'home_assistant')->first();
        if (! $row || ! $row->enabled) {
            return null;
        }
        $use = ServiceUses::current();
        if (! ServiceUses::allows(json_decode((string) $row->config, true) ?: [], 'home_assistant', $use)) {
            return null;
        }
        if (! empty($row->secret_id)) {
            $secret = DB::table('user_secrets')->where('id', $row->secret_id)->first();
            if ($secret && ! app(CredentialAccess::class)->mayUse($userId, $secret, $use)) {
                return null;
            }
        }

        return $this->integrations->client($userId, 'home_assistant');
    }

    /**
     * The sentence that takes an act back, in the person's language: the one entry of the list
     * undo_<list>, with the name in the place of {name}. The command list <list> of the same language
     * must read it. A sentence it does not read is not kept, so the action is marked with no way back
     * and undo says so plainly.
     */
    private static function sentence(string $list, ?string $name = null): ?string
    {
        $lex = CommandWords::current();
        $said = $lex->sentence('undo_'.$list, $name === null ? [] : ['name' => $name]);
        if ($said === '') {
            return null;
        }

        return ($name === null ? $lex->is($list, $said) : $lex->name($list, $said) !== null) ? $said : null;
    }

    /** Words as a spoken command gives them: lower case, letters and digits of any language, and single spaces. */
    private static function words(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{M}\p{N} ]+/u', ' ', mb_strtolower($s))));
    }
}
