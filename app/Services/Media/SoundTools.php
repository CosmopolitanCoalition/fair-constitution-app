<?php

namespace App\Services\Media;

use App\Services\Assistant\Voice\CommandWords;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\RoomDevices;
use App\Services\Assistant\VoiceCommands;

/**
 * W-0554 - what the assistant's media tools do: play, pause, next and volume.
 *
 * Each tool takes a place to play ("where"): the name of a speaker or a speaker group, or this
 * screen. With no place given, the place the person chose under Sound settings is used. A speaker
 * is reached through the speaker output interface (SpeakerOutput) and never by brand. This screen
 * is reached by a screen act that the player of the display follows.
 *
 * run() is called by AssistantTools after the permission check gave a permit. phrase() takes
 * spoken words, and it asks the same permission check before it runs a tool.
 */
class SoundTools
{
    public const TOOLS = ['play', 'pause', 'next', 'volume'];

    /** Words that mean the display the person is at. */
    private const SCREEN_WORDS = 'media_here';

    /** The most files one "play" sends to a speaker. */
    private const QUEUE_FILES = 25;

    private const MIX_FILES = 100;

    public function __construct(
        private readonly SpeakerOutput $output,
        private readonly PersonalMediaFolder $folder,
        private readonly SoundChoices $choices,
    ) {}

    /**
     * Runs one media tool for a person. The caller holds a permit for it.
     *
     * @param  array<string, mixed>  $args  what (a title), where (a speaker name), level (0 to 100), direction (up, down, previous), stop (bool)
     * @return array{text: string, data: array<string, mixed>}
     */
    public function run(string $userId, string $toolId, array $args = []): array
    {
        $where = trim((string) ($args['where'] ?? ''));
        $target = $this->target($userId, $where);
        if ($target === null) {
            $hint = $this->output->connected($userId) ? '' : ' '.__('No speaker is connected. Connect Home Assistant or a speaker under Connected services.');

            return $this->say(__('I do not know a speaker called :where.:hint', ['where' => $where, 'hint' => $hint]));
        }
        $speaker = $target['speaker'];

        return match ($toolId) {
            'play' => $this->play($userId, $speaker, trim((string) ($args['what'] ?? ''))),
            'pause' => $this->transport($userId, $speaker, ! empty($args['stop']) ? 'stop' : 'pause'),
            'next' => ($args['direction'] ?? '') === 'previous'
                ? $this->transport($userId, $speaker, 'previous')
                : $this->transport($userId, $speaker, 'next'),
            'volume' => $this->volume($userId, $speaker, $args),
            default => $this->say(__('That tool is not built yet.')),
        };
    }

    /**
     * Spoken words that mean a media tool, run after the permission check. Null when the words are
     * not such a command, so another command can take them. $t is lower case with no marks.
     */
    public function phrase(string $userId, string $t): ?string
    {
        $call = $this->parse($userId, $t);
        if ($call === null) {
            return null;
        }
        [$toolId, $args] = $call;
        // The one permission check decides, and it records a refusal.
        $d = app(AssistantAccess::class)->call($userId, $toolId, 'voice');
        if (! $d['allowed']) {
            return (string) $d['text'];
        }

        $r = app(AssistantTools::class)->run($d['permit'], $args);

        // A spoken pause, skip or volume that worked needs no answer. A title that starts is named.
        return isset($r['data']['where']) && ! isset($r['data']['item']) ? '' : $r['text'];
    }

    /**
     * "Play some music": the songs of the person's library in a new order. Null when there are none, so
     * the words go on. The permission is the one of the play tool.
     */
    public function mix(string $userId): ?string
    {
        $items = $this->folder->mix($userId, self::MIX_FILES);
        if ($items === []) {
            return null;
        }
        $d = app(AssistantAccess::class)->call($userId, 'play', 'voice');
        if (! $d['allowed']) {
            return (string) $d['text'];
        }
        $speaker = $this->target($userId, '')['speaker'] ?? null;
        if ($speaker === null) {
            VoiceCommands::sendToScreen($userId, 'media', 'mix:'.json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return __('Playing your music on this screen.');
        }

        return $this->queue($userId, $speaker, $items)['text'];
    }

    /**
     * The tool and its arguments for spoken words, or null. Words that name a place are a command
     * only when the place is a speaker the person has, or this screen.
     *
     * @return array{0: string, 1: array<string, mixed>}|null
     */
    public function parse(string $userId, string $t): ?array
    {
        $lex = CommandWords::current();
        if (($m = $lex->match('media_play_in', $t, greedy: true)) !== null && $this->isPlace($userId, $m['place'])) {
            return ['play', ['what' => $lex->is('media_it', $m['name']) ? '' : $m['name'], 'where' => $m['place']]];
        }
        if (($m = $lex->match('media_skip_in', $t, ['act' => 'media_steps'])) !== null && $this->isSpeaker($userId, $m['place'])) {
            return ['next', ['where' => $m['place'], 'direction' => (string) $lex->value('media_steps', $m['act'])]];
        }
        if (($m = $lex->match('media_volume_set', $t, ['level' => [null, '\d{1,3}']])) !== null && $this->isSpeaker($userId, $m['place'])) {
            return ['volume', ['where' => $m['place'], 'level' => (int) $m['level']]];
        }
        if (($m = $lex->match('media_volume_step', $t, ['way' => 'media_ways'])) !== null && $this->isSpeaker($userId, $m['place'])) {
            return ['volume', ['where' => $m['place'], 'direction' => (string) $lex->value('media_ways', $m['way'])]];
        }
        if (($m = $lex->match('media_volume_step_in', $t, ['way' => 'media_ways'])) !== null && $this->isSpeaker($userId, $m['place'])) {
            return ['volume', ['where' => $m['place'], 'direction' => (string) $lex->value('media_ways', $m['way'])]];
        }
        if (($m = $lex->match('media_act', $t, ['act' => 'media_acts'])) !== null && $this->isSpeaker($userId, $m['place'])) {
            $act = $lex->value('media_acts', $m['act']);

            return $act === 'play' ? ['play', ['what' => '', 'where' => $m['place']]] : ['pause', ['where' => $m['place'], 'stop' => $act === 'stop']];
        }
        // "Play the playlist Party" and "play the album Blue": the word of the list is no part of the name of the folder or the file.
        if (($m = $lex->match('media_list', $t)) !== null && $this->folder->find($userId, $m['name']) !== []) {
            return ['play', ['what' => $m['name'], 'where' => '']];
        }
        // "Play a title" with no place: only when the person's media folder holds that title.
        if (($name = $lex->name('media_play', $t)) !== null && $this->folder->find($userId, $name) !== []) {
            return ['play', ['what' => $name, 'where' => '']];
        }

        return null;
    }

    /**
     * The place a call means. Null when a speaker was named and the person has none of that name.
     *
     * @return array{speaker: array<string, mixed>|null}|null  speaker is null for this screen
     */
    private function target(string $userId, string $where): ?array
    {
        if ($where !== '' && ! CommandWords::current()->isEither(self::SCREEN_WORDS, ConnectorSpeakerOutput::clean($where)) && ! CommandWords::current()->isEither(self::SCREEN_WORDS, mb_strtolower($where))) {
            $speaker = $this->output->find($userId, $where);

            return $speaker === null ? null : ['speaker' => $speaker];
        }
        if ($where === '') {
            $chosen = $this->choices->get($userId)['output'];
            if ($chosen !== SoundChoices::SCREEN) {
                // A chosen speaker that is gone falls back to this screen.
                return ['speaker' => $this->output->byId($userId, $chosen)];
            }
        }

        return ['speaker' => null];
    }

    private function isSpeaker(string $userId, string $name): bool
    {
        return $this->output->find($userId, $name) !== null;
    }

    private function isPlace(string $userId, string $name): bool
    {
        return CommandWords::current()->isEither(self::SCREEN_WORDS, $name) || $this->isSpeaker($userId, $name);
    }

    /**
     * Play a title, or go on with what was playing when no title is given.
     *
     * @param  array<string, mixed>|null  $speaker
     * @return array{text: string, data: array<string, mixed>}
     */
    private function play(string $userId, ?array $speaker, string $what): array
    {
        if ($what === '') {
            return $this->transport($userId, $speaker, 'play', __('Playing'));
        }
        if ($this->folder->root($userId) === null) {
            return $this->say(__('Your media folder is not connected. Connect it under Connected services.'));
        }
        // A speaker plays sound files. This screen plays sound and video.
        $items = $this->folder->find($userId, $what, $speaker === null ? ['audio', 'video'] : ['audio']);
        if ($items === []) {
            return $this->say(__('I found nothing called ":what" in your media folder.', ['what' => $what]));
        }
        $first = $items[0];
        if ($speaker === null) {
            // The whole folder or playlist goes to the screen. One title goes with its folder, so that "next" works.
            $list = count($items) > 1 ? $items : $this->folder->around($userId, $first['path']);
            VoiceCommands::sendToScreen($userId, 'media', 'mix:'.json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return $this->say(__('Playing :name on this screen.', ['name' => $first['name']]), ['item' => $first, 'where' => SoundChoices::SCREEN]);
        }

        return $this->queue($userId, $speaker, $items);
    }

    /**
     * Plays the files on a speaker, one after the other.
     *
     * @param  array<string, mixed>  $speaker
     * @param  list<array{path: string, name: string, kind: string}>  $items
     * @return array{text: string, data: array<string, mixed>}
     */
    private function queue(string $userId, array $speaker, array $items): array
    {
        $first = $items[0];
        $said = $this->output->playMedia($userId, (string) $speaker['id'], $this->folder->outAddress($userId, $first['path']), $first['name']);
        if ($said !== '') {
            return $this->say($said);
        }
        // The other files of a folder follow in order. A speaker that takes no queue plays the first file only.
        foreach (array_slice($items, 1, self::QUEUE_FILES - 1) as $item) {
            if ($this->output->playMedia($userId, (string) $speaker['id'], $this->folder->outAddress($userId, $item['path']), $item['name'], true) !== '') {
                break;
            }
        }

        return $this->say(__('Playing :name on :name_2.', ['name' => $first['name'], 'name_2' => $speaker['name']]), ['item' => $first, 'where' => $speaker['id']]);
    }

    /**
     * Play, pause, stop, next or previous, on a speaker or on this screen.
     *
     * @param  array<string, mixed>|null  $speaker
     * @return array{text: string, data: array<string, mixed>}
     */
    private function transport(string $userId, ?array $speaker, string $action): array
    {
        if ($speaker === null) {
            VoiceCommands::sendToScreen($userId, 'media', ['play' => 'resume', 'pause' => 'pause', 'stop' => 'close', 'next' => 'next', 'previous' => 'prev'][$action]);

            return $this->say(match ($action) {
                'stop' => __('Stopped on this screen.'), 'pause' => __('Paused on this screen.'),
                'previous' => __('Went back one on this screen.'), 'next' => __('Skipped on this screen.'), default => __('Playing on this screen.'),
            }, ['where' => SoundChoices::SCREEN]);
        }
        $said = $this->output->act($userId, (string) $speaker['id'], $action);

        if ($said !== '') {
            return $this->say($said);
        }
        $on = ['name' => $speaker['name']];

        return $this->say(match ($action) {
            'stop' => __('Stopped on :name.', $on), 'pause' => __('Paused on :name.', $on),
            'previous' => __('Went back one on :name.', $on), 'next' => __('Skipped on :name.', $on), default => __('Playing on :name.', $on),
        }, ['where' => $speaker['id']]);
    }

    /**
     * Set the volume to a level, or step it up or down.
     *
     * @param  array<string, mixed>|null  $speaker
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    private function volume(string $userId, ?array $speaker, array $args): array
    {
        $level = is_numeric($args['level'] ?? null) ? max(0, min(100, (int) $args['level'])) : null;
        $direction = in_array($args['direction'] ?? null, ['up', 'down'], true) ? (string) $args['direction'] : null;
        if ($level === null && $direction === null) {
            return $this->say(__('Say a volume from 0 to 100, or say up or down.'));
        }
        if ($speaker !== null) {
            $said = $level !== null
                ? $this->output->act($userId, (string) $speaker['id'], 'volume', $level)
                : $this->output->act($userId, (string) $speaker['id'], 'volume_'.$direction);
            if ($said !== '') {
                return $this->say($said);
            }

            return $this->say(match (true) {
                $level !== null => __('Volume :level on :name.', ['level' => $level, 'name' => $speaker['name']]),
                $direction === 'up' => __('Volume up on :name.', ['name' => $speaker['name']]),
                default => __('Volume down on :name.', ['name' => $speaker['name']]),
            }, ['where' => $speaker['id']]);
        }
        // The speaker of the box with the display. Only the person the box names may change it.
        $room = app(RoomDevices::class);
        if (! $room->allowed($userId)) {
            return $this->say(__('I cannot change the volume of this screen for this account. Use the volume control of the player, or name a speaker.'));
        }
        if ($level === null) {
            $now = $room->state();
            $level = max(0, min(100, (int) ($now['speaker']['volume'] ?? 50) + ($direction === 'up' ? 10 : -10)));
        }

        return $room->act('volume', $level) === null ? $this->say(__('The room devices did not answer.')) : $this->say(__('Volume :level.', ['level' => $level]), ['where' => SoundChoices::SCREEN]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{text: string, data: array<string, mixed>}
     */
    private function say(string $text, array $data = []): array
    {
        return ['text' => $text, 'data' => $data];
    }
}
