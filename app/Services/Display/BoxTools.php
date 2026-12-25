<?php

namespace App\Services\Display;

use App\Services\Assistant\Voice\CommandWords;
use App\Services\Assistant\VoiceCommands;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\Cache;

/**
 * Lane display (W-0741, W-0730): the USB drives and Bluetooth of the display box by voice, by typing and
 * by the model. One reading of the words (words()) and one implementation (run()) for all three.
 *
 *   box_drives     list the drives, open one on the screen, eject one
 *   box_bluetooth  list the devices, connect or disconnect a paired one, open the pairing screen
 *
 * A new device is paired on the screen, never by words alone: the screen shows the devices it found and
 * the PIN or the question of the device. The files of a drive show on the screen too, where the page
 * checks who is at it. Nothing on a drive is opened by these tools.
 */
class BoxTools
{
    public const DRIVES = 'box_drives';

    public const BLUETOOTH = 'box_bluetooth';

    public const TOOLS = [self::DRIVES, self::BLUETOOTH];

    public const ACTIONS = [self::DRIVES => ['list', 'open', 'eject'], self::BLUETOOTH => ['list', 'connect', 'disconnect', 'pair']];

    /** The kinds a person names, as the box names them. */
    public const KINDS = ['speaker', 'headset', 'gamepad', 'keyboard', 'mouse'];

    public const PAGE = '/display/box';

    /** The cache key of a pairing a person asked for in words, kept until the page of that display reads it once. */
    public static function wantKey(string $display): string
    {
        return 'dbx:want:'.$display;
    }

    public function __construct(private readonly BoxDevices $box) {}

    // ── Words ─────────────────────────────────────────────────────────────────────────────────

    /**
     * The tool and its values for words in the plain form, or null when the words are not about a drive
     * or a Bluetooth device. "sure" is false for words that may mean a thing of another service
     * ("connect the kitchen speaker").
     *
     * @return array{0: string, 1: array{action: string, name: string, kind: string, sure: bool}}|null
     */
    public static function words(string $t): ?array
    {
        $lex = CommandWords::current();
        $t = $lex->withoutLead('command_lead', trim($t));
        foreach (self::ACTIONS as $tool => $actions) {
            foreach ($actions as $action) {
                $m = $lex->match(($tool === self::DRIVES ? 'box_drive_' : 'box_bt_').$action, $t, ['kind' => 'box_kinds']);
                if ($m === null) {
                    continue;
                }
                $name = trim((string) ($m['name'] ?? ''));

                return [$tool, ['action' => $action, 'name' => $name, 'kind' => isset($m['kind']) ? (string) $lex->value('box_kinds', $m['kind']) : '',
                    'sure' => $tool === self::DRIVES || $action === 'pair' || $lex->holds('box_sure', $t)]];
            }
        }

        return null;
    }

    /**
     * The spoken command, or null when the words go on to the assistant. "Connect the kitchen speaker" may
     * name a thing of another service: with no paired device of that name the words go on.
     */
    public function handle(string $userId, string $t): ?string
    {
        $call = self::words($t);
        if ($call === null) {
            return null;
        }
        if (! $call[1]['sure'] && $this->paired($userId, $call[1]['name'], $call[1]['kind']) === []) {
            return null;
        }

        return $this->run($userId, $call[0], $call[1])['text'];
    }

    // ── The tools ─────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    public function run(string $userId, string $toolId, array $args): array
    {
        $args = array_map(fn ($v) => is_scalar($v) ? $v : null, $args);
        if (trim((string) ($args['text'] ?? '')) !== '' && ($read = self::words(CommandWords::norm((string) $args['text']))) !== null && $read[0] === $toolId) {
            $args += $read[1];
        }
        $action = (string) ($args['action'] ?? 'list');
        if (! in_array($action, self::ACTIONS[$toolId] ?? [], true)) {
            $action = 'list';
        }
        $name = mb_substr(trim((string) ($args['name'] ?? '')), 0, 80);
        $kind = in_array($args['kind'] ?? null, self::KINDS, true) ? (string) $args['kind'] : '';

        return $toolId === self::DRIVES ? $this->drive($userId, $action, $name) : $this->bluetooth($userId, $action, $name, $kind);
    }

    private function drive(string $uid, string $action, string $name): array
    {
        [$drives, $no] = $this->box->drives($uid);
        if ($no !== null) {
            return self::say($no);
        }
        if ($drives === []) {
            return self::say(__('No USB drive is plugged in.'));
        }
        $names = ReaderLanguage::list(array_map(fn ($d) => BoxDevices::driveName($d), $drives));
        if ($action === 'list') {
            return self::say(trans_choice('{1} One USB drive is plugged in: :names.|[2,*] :count USB drives are plugged in: :names.', count($drives), ['count' => count($drives), 'names' => $names]), ['drives' => $drives]);
        }
        $found = $name === '' ? $drives : array_values(array_filter($drives, fn ($d) => self::same(BoxDevices::driveName($d), $name)));
        if ($found === []) {
            return self::say(__('No drive with the name :name is plugged in. I see: :names.', ['name' => $name, 'names' => $names]));
        }
        // The parts of one drive are one drive to pull out, so two parts are not two answers.
        if (count($found) > 1 && ! ($action === 'eject' && count(array_unique(array_column($found, 'disk'))) === 1)) {
            return self::say(__('More than one drive is plugged in: :names. Say the name of one.', ['names' => $names]));
        }
        $d = $found[0];
        if ($action === 'open') {
            // The page opens a drive for a manager only, so another person hears that here.
            if ($this->box->caller($uid)['level'] !== 'manager') {
                return self::say(__('Only the display\'s owner or a household officer opens a drive.'));
            }
            if (! empty($d['locked'])) {
                return self::say(__('This drive is locked with a password. Unlock it on a computer first.'));
            }
            // The time makes a second "open the drive" a new address, so an open page acts on it again.
            $this->show($uid, self::PAGE.'?open='.rawurlencode((string) $d['id']).'&at='.time());

            return self::say(__('I open the drive :name on the screen. It is read only.', ['name' => BoxDevices::driveName($d)]));
        }
        [, $no] = $this->box->call($uid, 'limited', 'drives', ['action' => 'eject', 'id' => (string) $d['id']]);

        return self::say($no ?? __('It is safe to pull out the drive :name.', ['name' => BoxDevices::driveName($d)]), ['ejected' => $no === null]);
    }

    private function bluetooth(string $uid, string $action, string $name, string $kind): array
    {
        if ($action === 'pair') {
            $c = $this->box->caller($uid);
            if ($c['level'] === null) {
                return self::say((string) $c['why']);
            }
            if ($c['level'] !== 'manager' && ! $c['guest_pair']) {
                return self::say(__('The household has not allowed guests to pair new devices.'));
            }
            Cache::put(self::wantKey($c['display']), ['name' => $name, 'kind' => $kind], 60);
            $this->show($uid, self::PAGE.'?look='.time());

            return self::say(__('Put the device in pairing mode. The screen looks for it now. Pick it on the screen when it shows.'));
        }
        [$all, $no] = $this->box->bluetooth($uid);
        if ($no !== null) {
            return self::say($no);
        }
        $paired = array_values(array_filter($all, fn ($d) => ! empty($d['paired'])));
        if ($action === 'list') {
            if ($paired === []) {
                return self::say(__('No Bluetooth device is paired with this display. Say: pair a Bluetooth speaker.'));
            }
            $list = ReaderLanguage::list(array_map(fn ($d) => ! empty($d['connected']) ? __(':name, connected', ['name' => $d['name']]) : __(':name, not connected', ['name' => $d['name']]), $paired));

            return self::say(__('Paired Bluetooth devices: :list.', ['list' => $list]), ['devices' => $paired]);
        }
        $found = self::pick($paired, $name, $kind);
        // Of two that fit, the one that the act can change is meant: "disconnect the speaker" is the connected one.
        if (count($found) > 1) {
            $found = array_values(array_filter($found, fn ($d) => ! empty($d['connected']) === ($action === 'disconnect'))) ?: $found;
        }
        if ($found === []) {
            return self::say(__('No paired Bluetooth device has that name. Say: pair a Bluetooth speaker.'));
        }
        if (count($found) > 1) {
            return self::say(__('More than one device fits: :names. Say the name of one.', ['names' => ReaderLanguage::list(array_column($found, 'name'))]));
        }
        [$d, $no] = $this->box->act($uid, $action, (string) $found[0]['address']);
        if ($no !== null) {
            return self::say($no);
        }
        $said = (string) $found[0]['name'];
        if ($action === 'disconnect') {
            return self::say(__(':name is disconnected.', ['name' => $said]));
        }

        return self::say(($d['sound'] ?? null) === true ? __(':name is connected. The sound plays on it.', ['name' => $said]) : __(':name is connected.', ['name' => $said]));
    }

    /** @return list<array<string, mixed>> the paired devices these words name; empty with no box or no right */
    private function paired(string $uid, string $name, string $kind): array
    {
        [$all] = $this->box->bluetooth($uid);

        return self::pick(array_values(array_filter($all ?? [], fn ($d) => ! empty($d['paired']))), $name, $kind);
    }

    /**
     * The devices that fit a name and a kind. "The kitchen speaker" is the speaker with "kitchen" in its name.
     *
     * @param  list<array<string, mixed>>  $devices
     * @return list<array<string, mixed>>
     */
    public static function pick(array $devices, string $name, string $kind): array
    {
        return array_values(array_filter($devices, fn ($d) => ($kind === '' || ($d['kind'] ?? '') === $kind) && ($name === '' || self::same((string) ($d['name'] ?? ''), $name))));
    }

    /** True when every word said is a word of the name. */
    private static function same(string $name, string $said): bool
    {
        $words = array_filter(explode(' ', CommandWords::norm($said)));

        return $words !== [] && array_diff($words, explode(' ', CommandWords::norm($name))) === [];
    }

    private function show(string $uid, string $href): void
    {
        VoiceCommands::sendToScreen($uid, 'nav', $href);
    }

    /** @return array{text: string, data: array<string, mixed>} */
    private static function say(string $text, array $data = []): array
    {
        return ['text' => $text, 'data' => $data];
    }
}
