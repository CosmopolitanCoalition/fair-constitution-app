<?php

namespace App\Services\Display;

use App\Services\Assistant\RoomDevices;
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
    /** Words that send, post or spend something. Such an action cannot be taken back. */
    private const MESSAGE = '/^(?:send|text|message|email|mail|reply|post|publish|share|buy|order|purchase|pay|tip)\b/';

    /**
     * Words that change a device, the player or a mode. When the state is not read, the action is marked with no prior state.
     * A step through the calendar or the mail list moves a page only. It is not an action.
     */
    private const ACTION = '/^(?!(?:next|previous|last) (?:week|month|day|message|email|mail)$)(?:turn|switch|set|dim|brighten|mute|unmute|play|pause|resume|stop|next|skip|previous|louder|quieter|fast forward|rewind|volume|lock|unlock|open the|close the|start|use|camera)\b/';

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
        if (preg_match(self::MESSAGE, $t)) {
            return ['kind' => 'message', 'prior' => null, 'inverse' => null];
        }

        return rescue(fn () => $this->mode($userId, $t) ?? $this->room($userId, $t) ?? $this->home($userId, $t), null, false)
            ?? (preg_match(self::ACTION, $t) ? ['kind' => 'device', 'prior' => null, 'inverse' => null] : null);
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
        if (preg_match('/^(short answers|keep it short|be brief|shorter answers|long answers|full answers|longer answers)$/', $t)) {
            $short = ! empty($v['short']);

            return ['kind' => 'mode', 'prior' => ['short' => $short], 'inverse' => $short ? 'short answers' : 'long answers'];
        }
        if (preg_match('/^(read( your)? answers aloud|speak your answers|talk to me|stop reading( your)? answers( aloud)?|do not read( your)? answers( aloud)?|dont read( your)? answers( aloud)?|text only)$/', $t)) {
            $aloud = ! array_key_exists('read_aloud', $v) || (bool) $v['read_aloud'];

            return ['kind' => 'mode', 'prior' => ['read_aloud' => $aloud], 'inverse' => $aloud ? 'read answers aloud' : 'text only'];
        }
        if (preg_match('/^(?:use|switch to) (?:the )?(local model|local|ollama|claude|main model|cloud model)$/', $t)) {
            $local = ($v['brain'] ?? 'main') === 'local';

            return ['kind' => 'mode', 'prior' => ['brain' => $local ? 'local' : 'main'], 'inverse' => $local ? 'use the local model' : 'use the main model'];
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
        $volume = preg_match('/^(?:turn )?(?:the )?volume (up|down)(?: by ([a-z0-9 ]+?))?$/', $t) || preg_match('/^turn (?:it |the volume )?(up|down)$/', $t)
            || preg_match('/^(louder|quieter)$/', $t) || preg_match('/^(?:set )?(?:the )?volume (?:to )?([a-z0-9 ]+?)(?: percent)?$/', $t);
        $mute = preg_match('/^(mute|unmute)( the)?( speaker| sound| volume)?$/', $t);
        $camera = preg_match('/^(?:turn )?(?:the )?camera (on|off)$|^turn (on|off) (?:the )?camera$/', $t);
        if (! $volume && ! $mute && ! $camera) {
            return null;
        }
        $state = $this->room->allowed($userId) ? $this->room->state() : null;
        if ($volume) {
            $now = $state['speaker']['volume'] ?? null;

            return is_numeric($now)
                ? ['kind' => 'media', 'prior' => ['volume' => (int) $now], 'inverse' => 'set the volume to '.max(0, min(100, (int) $now))]
                : ['kind' => 'media', 'prior' => null, 'inverse' => null];
        }
        if ($mute) {
            $now = $state['speaker']['muted'] ?? null;

            return is_bool($now) ? ['kind' => 'media', 'prior' => ['muted' => $now], 'inverse' => $now ? 'mute' : 'unmute'] : ['kind' => 'media', 'prior' => null, 'inverse' => null];
        }
        $now = $state['camera']['on'] ?? null;

        return is_bool($now) ? ['kind' => 'device', 'prior' => ['camera' => $now], 'inverse' => $now ? 'turn the camera on' : 'turn the camera off'] : ['kind' => 'device', 'prior' => null, 'inverse' => null];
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
        if (preg_match('/^(?:turn (on|off) (?:the )?(?:tv|television)|turn (?:the )?(?:tv|television) (on|off))$/', $t)) {
            $tv = 'power';
        } elseif (preg_match('/^(pause|play|resume) (?:the )?(?:tv|television)$/', $t)) {
            $tv = 'play';
        } elseif (preg_match('/^(mute|unmute) (?:the )?(?:tv|television)$/', $t)) {
            $tv = 'mute';
        } elseif (preg_match('/^(?:switch|set) (?:the )?(?:tv|television) to (.+)$/', $t) || preg_match('/^(?:open|launch|put on) (.+) on (?:the )?(?:tv|television)$/', $t)) {
            $tv = 'source';
        } elseif (preg_match('/^(?:turn|switch) (on|off) (?:the |my )?(.+)$/', $t, $m)) {
            [$on, $name] = [$m[1], $m[2]];
        } elseif (preg_match('/^(?:turn|switch) (?:the |my )?(.+) (on|off)$/', $t, $m)) {
            [$on, $name] = [$m[2], $m[1]];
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
                'power' => ['kind' => 'device', 'prior' => ['state' => $state], 'inverse' => $state === 'off' ? 'turn off the tv' : 'turn on the tv'],
                'play' => in_array($state, ['playing', 'paused'], true)
                    ? ['kind' => 'media', 'prior' => ['state' => $state], 'inverse' => $state === 'playing' ? 'play the tv' : 'pause the tv'] : $unknown,
                'mute' => is_bool($s['attributes']['is_volume_muted'] ?? null)
                    ? ['kind' => 'media', 'prior' => ['muted' => $s['attributes']['is_volume_muted']], 'inverse' => $s['attributes']['is_volume_muted'] ? 'mute the tv' : 'unmute the tv'] : $unknown,
                default => is_string($s['attributes']['source'] ?? null) && trim($s['attributes']['source']) !== ''
                    ? ['kind' => 'device', 'prior' => ['source' => $s['attributes']['source']], 'inverse' => 'switch the tv to '.self::words($s['attributes']['source'])] : $unknown,
            };
        }
        // The same match the light command makes: the friendly name, with or without the word "light".
        $want = preg_replace('/ lights?$/', '', (string) $name);
        foreach ($client->get('/api/states')->json() ?? [] as $s) {
            $domain = explode('.', (string) ($s['entity_id'] ?? ''))[0];
            if (! in_array($domain, ['light', 'switch', 'fan', 'scene'], true)) {
                continue;
            }
            $n = strtolower((string) ($s['attributes']['friendly_name'] ?? ''));
            if ($n !== $name && $n !== $want && $n !== $want.' light') {
                continue;
            }
            $state = (string) ($s['state'] ?? '');
            // A scene has no off. A state that is not on or off was not read.
            if ($domain === 'scene' || ! in_array($state, ['on', 'off'], true)) {
                return $unknown;
            }

            return ['kind' => 'device', 'prior' => ['entity' => (string) $s['entity_id'], 'state' => $state], 'inverse' => 'turn '.$state.' the '.$name];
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

    /** Words as a spoken command gives them: lower case, letters, digits and single spaces. */
    private static function words(string $s): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9 ]+/', ' ', strtolower($s))));
    }
}
