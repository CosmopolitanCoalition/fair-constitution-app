<?php

namespace App\Services\Display;

use Illuminate\Support\Facades\Http;

/**
 * The drive and Bluetooth calls to the device control service on the display box (W-0741, lane
 * display-box). It is the same service and the same token as the room speaker, microphone and camera
 * (RoomDevices, device-control/device_control.py). The service checks the token, the display and the
 * caller's level again, and runs only fixed commands.
 */
class BoxHelper
{
    /**
     * The sentence of a refusal of the box, in the language of the reader. The box writes English. A sentence
     * of the list has a translation; any other one is shown as it is.
     *
     * @param  array<string, mixed>  $out
     */
    public static function sentence(array $out): string
    {
        $said = trim((string) ($out['error'] ?? ''));

        return $said === '' ? __('The box could not do that.') : (string) __($said);
    }

    /** @return list<string> the sentences the box says (device-control/removable.py and drive_files.py; a test holds the two equal) */
    public static function sentences(): array
    {
        return [
            __('That is not a drive this display knows.'),
            __('That is not a Bluetooth device address.'),
            __('That drive is not plugged in.'),
            __('This drive is locked with a password. Unlock it on a computer first.'),
            __('Another program on this box has the drive open. Close it there, then open the drive again.'),
            __('This box does not let the display open drives. Run the install of the screen again on the box.'),
            __('The drive did not open. It may use a file system this box cannot read.'),
            __('The drive is still in use. Close its files and try again.'),
            __('Open the drive first.'),
            __('Only the display\'s owner or a household officer opens the files of a drive.'),
            __('This box has no Bluetooth, or its Bluetooth service does not run.'),
            __('The Bluetooth of this box is off and did not turn on.'),
            __('The device did not answer. Put it in pairing mode and try again.'),
            __('The device did not answer.'),
            __('That pairing has ended. Start it again.'),
            __('That answer does not fit the question.'),
            __('Drives and Bluetooth are not set up on this box.'),
            __('Only this box\'s own display can do that.'),
            __('You cannot manage this display.'),
            __('Unknown action.'),
            __('Only the display\'s owner or a household officer opens a drive.'),
            __('The household has not allowed guests to pair new devices.'),
            __('Only the display\'s owner or a household officer forgets a device.'),
            __('A guest can connect a paired speaker or headset only.'),
            __('The box took too long to answer.'),
            __('This box does not have the programs for drives and Bluetooth yet. Run the install of the screen again on the box.'),
            __('That name is too long.'),
            __('That is not on the drive.'),
            __('That folder is not on the drive.'),
            __('The display does not open that kind of file.'),
            __('That folder holds too many files to copy at once. Copy a smaller folder.'),
            __('That range is not valid.'),
            __('That range is past the end of the file.'),
            __('That file is not on the drive.'),
            __('The box could not do that.'),
        ];
    }

    public function available(): bool
    {
        return (bool) config('services.device.url') && (bool) config('services.device.token');
    }

    /**
     * W-0741: tells the box which display is its own. A display that pairs in its own browser carries the box code
     * of its box in the pair address. The node hands the code back with the id of the display's key. The box writes
     * the id only when the code is its own, so a display on another machine cannot claim this box. Returns true
     * when the box took the id. Nothing is said to the person: with no answer the drives and Bluetooth stay off.
     */
    public function claim(string $code, string $displayKeyId): bool
    {
        if (! $this->available() || preg_match('/^[a-f0-9]{32}$/', $code) !== 1 || preg_match('/^[A-Za-z0-9\-]{1,60}$/', $displayKeyId) !== 1) {
            return false;
        }
        try {
            return Http::timeout(3)->acceptJson()->withHeaders(['X-Device-Token' => (string) config('services.device.token')])
                ->post(rtrim((string) config('services.device.url'), '/').'/display', ['code' => $code, 'display' => $displayKeyId])->status() === 200;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * One call. $part is "drives" or "bluetooth". Returns the status and the answer of the service.
     * A service that does not answer gives 502 with a plain sentence.
     *
     * @param  array<string, mixed>  $body
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function call(string $part, array $body, int $seconds): array
    {
        if (! $this->available() || ! in_array($part, ['drives', 'bluetooth'], true)) {
            return [503, ['error' => __('This box has no device service.')]];
        }
        try {
            $res = Http::timeout($seconds)->acceptJson()->withHeaders(['X-Device-Token' => (string) config('services.device.token')])
                ->post(rtrim((string) config('services.device.url'), '/').'/'.$part, $body);
            $json = $res->json();

            return [$res->status(), is_array($json) ? $json : []];
        } catch (\Throwable) {
            return [502, ['error' => __('The device service of this box did not answer.')]];
        }
    }
}
