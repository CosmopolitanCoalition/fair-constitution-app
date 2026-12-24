<?php

namespace App\Services\Assistant\Voice;

use App\Services\Assistant\ToolCatalog;
use App\Services\Node\NodeChoices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane voice-sounds (W-0731) - how a spoken answer is confirmed: a short sound, a sentence, or both.
 *
 * The reply to a voice request carries a "confirm" field:
 *   sound                acknowledge, done, error, notice, or null
 *   say                  true when the sentence is said
 *   text                 the sentence to say
 *   sounds               the choice in force: confirmation sounds on or off
 *   speak_confirmations  the choice in force: sentences after an action on or off
 *
 * The rules:
 *   - A device, media or screen action that worked plays the done sound and says nothing.
 *   - An answer that carries information is always said.
 *   - A failure plays the error sound and then one plain sentence.
 *   - A request that waits for approval plays the notice sound and says the question.
 *   - "Speak confirmations" (the person's or the room's) says the sentence after an action too.
 *   - "Sounds off" (the person's or the room's) plays no confirmation sound and says the sentence.
 *
 * The same sounds play on the room box (voice-assistant/sounds) and in the browser of a display.
 */
class VoiceConfirm
{
    /** Every sound. tools/make_sounds.py in voice-assistant makes the files. */
    public const SOUNDS = ['wake', 'acknowledge', 'done', 'error', 'notice', 'dictation_start', 'dictation_end'];

    /** Toolkits whose tools act on a device, a speaker or a screen. Their success is a done sound. */
    public const ACTION_TOOLKITS = ['media', 'home_devices', 'screens'];

    /** More tools whose success is a done sound, for example a tool that switches an assistant mode. */
    public const ACTION_TOOLS = [];

    /** A spoken command that only says it worked. */
    private const DONE_TEXT = '/^(done|okay|ok|sound on|camera on|camera off|volume \d{1,3})\.?$/i';

    /** A spoken command that says it could not act. Each one is a sentence of VoiceCommands or DeviceActions. */
    private const ERROR_TEXT = '/(did not answer|refused that|refused the call|is not connected|not fully set up|cannot do that|did not do that|^I do not know a device|^I cannot control|^Set the TV entity|^The TV has no input)/i';

    private static ?bool $roomColumns = null;

    public function __construct(private readonly NodeChoices $choices) {}

    /**
     * The confirm field of one reply.
     *
     * @param  string  $kind  command (a spoken command with no model), decision (a yes or no), or answer (the assistant)
     * @param  string  $text  the words of the reply
     * @param  array<string, mixed>  $reply  the assistant's reply: tool, denied, mode
     * @param  array{sounds: bool, speak_confirmations: bool}  $prefs
     * @return array{sound: ?string, say: bool, text: string, sounds: bool, speak_confirmations: bool}
     */
    public function decide(string $kind, string $text, array $reply, ?string $fault, array $prefs): array
    {
        $text = trim($text);
        $class = $this->classify($kind, $text, $reply, $fault);
        $sounds = (bool) $prefs['sounds'];
        $speak = (bool) $prefs['speak_confirmations'];
        [$sound, $say] = match ($class) {
            'done', 'acknowledge' => [$sounds ? $class : null, ! $sounds || $speak],
            'error', 'notice' => [$sounds ? $class : null, true],
            default => [null, $text !== ''],
        };
        if ($say && $text === '') {
            // A sentence is owed but the reply has no words (reading aloud off, or a command that said nothing).
            $text = match ($class) {
                'acknowledge' => __('Okay.'),
                'error' => __('That did not work.'),
                'notice' => __('This needs your approval.'),
                default => __('Done.'),
            };
        }

        return ['sound' => $sound, 'say' => $say, 'text' => $text, 'sounds' => $sounds, 'speak_confirmations' => $speak];
    }

    /** done, acknowledge, error, notice or info. */
    public function classify(string $kind, string $text, array $reply, ?string $fault): string
    {
        if ($fault !== null) {
            return 'error';
        }
        if ($kind === 'command') {
            if ($text === '' || preg_match(self::DONE_TEXT, $text) === 1 || self::saysDone($text)) {
                return 'done';
            }

            return preg_match(self::ERROR_TEXT, $text) === 1 ? 'error' : 'info';
        }
        if ($kind === 'decision') {
            return match ($text) {
                // The words of Approvals and VoiceCommands, in the language they were just said in.
                __('Approved.') => 'done',
                __('Rejected.'), __('Not calling.') => 'acknowledge',
                default => 'info',
            };
        }
        if (($reply['mode'] ?? '') === 'error') {
            return 'error';
        }
        $denied = (string) ($reply['denied'] ?? '');
        if ($denied === 'approval-pending') {
            return 'notice';
        }
        if ($denied !== '') {
            return 'error';
        }

        return $this->isAction((string) ($reply['tool'] ?? '')) ? 'done' : 'info';
    }

    /** The same short answers in the language they were just said in. */
    private static function saysDone(string $text): bool
    {
        return in_array($text, [__('Done.'), __('Okay.'), __('Sound on.'), __('Camera on.'), __('Camera off.')], true)
            || preg_match('/^'.str_replace('0000', '\d{1,3}', preg_quote(__('Volume :value.', ['value' => '0000']), '/')).'$/u', $text) === 1;
    }

    /** True for a tool that acts on a device, a speaker or a screen and does not only read. */
    public function isAction(string $toolId): bool
    {
        if ($toolId === '') {
            return false;
        }
        if (in_array($toolId, self::ACTION_TOOLS, true)) {
            return true;
        }
        $tool = ToolCatalog::find($toolId);

        return $tool !== null && in_array($tool['toolkit'] ?? '', self::ACTION_TOOLKITS, true) && ($tool['class'] ?? 'R') !== 'R';
    }

    /**
     * The choices in force for one person in one room. Either one turns sentences on; either one turns sounds off.
     *
     * @return array{sounds: bool, speak_confirmations: bool}
     */
    public function prefs(string $userId, ?object $room): array
    {
        $mine = $this->person($userId);
        $roomSounds = $room !== null && isset($room->confirm_sounds) ? (bool) $room->confirm_sounds : true;
        $roomSpeak = $room !== null && isset($room->speak_confirmations) ? (bool) $room->speak_confirmations : false;

        return ['sounds' => $mine['sounds'] && $roomSounds, 'speak_confirmations' => $mine['speak_confirmations'] || $roomSpeak];
    }

    /** @return array{sounds: bool, speak_confirmations: bool} the person's own choices */
    public function person(string $userId): array
    {
        $v = Schema::hasTable('node_choices') ? ($this->choices->one($userId, 'voice') ?? []) : [];

        return ['sounds' => ! array_key_exists('sounds', $v) || (bool) $v['sounds'], 'speak_confirmations' => ! empty($v['speak_confirmations'])];
    }

    /** Saves the person's own choices beside their other voice choices. */
    public function savePerson(string $userId, bool $sounds, bool $speak): void
    {
        $v = $this->choices->get($userId, 'voice') ?? [];
        $this->choices->put($userId, 'voice', ['sounds' => $sounds, 'speak_confirmations' => $speak] + $v);
    }

    /** True when the rooms carry the two choices (the box ran its database update). */
    public static function roomsReady(): bool
    {
        return (self::$roomColumns ?? false) ?: (self::$roomColumns = Schema::hasTable('home_rooms') && Schema::hasColumn('home_rooms', 'speak_confirmations'));
    }

    /** The room of the paired microphone behind a voice key, or null. Three small reads by index. */
    public function roomOfKey(string $userId, string $apiKeyId): ?object
    {
        if ($apiKeyId === '' || ! self::roomsReady() || ! Schema::hasTable('device_pairings') || ! Schema::hasTable('home_room_devices')) {
            return null;
        }
        $device = DB::table('device_pairings')->where('api_key_id', $apiKeyId)->where('user_id', $userId)->where('status', 'paired')->value('id');
        $roomId = $device ? DB::table('home_room_devices')->where('device_id', $device)->where('kind', 'microphone')->value('room_id') : null;

        return $roomId ? DB::table('home_rooms')->where('id', $roomId)->whereNull('deleted_at')->first() : null;
    }

    /** Forgets the cached column check. Tests call it after they make the rooms table. */
    public static function forget(): void
    {
        self::$roomColumns = null;
        SpeechStyle::forget();   // lane voice-quality: the speech columns of the rooms are cached the same way
    }
}
