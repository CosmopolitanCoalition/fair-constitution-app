<?php

namespace App\Services\Assistant\Network;

use App\Models\User;
use App\Services\PrivateNetwork\PersonalDevices;
use App\Support\ReaderLanguage;

/**
 * W-1112: the phones and computers of the household on the private network, by the assistant and by voice.
 *
 *   pvd_list    says which devices of the person are on the network, and the address they open
 *   pvd_remove  takes one device off the network, for example a lost phone
 *   pvd_exit    says whether devices may send all their internet traffic through this box
 *   pvd_let     says whether the devices of a linked box may open this box
 *
 * Each person uses the first two for their own devices. The last two are for the owner of the box. Each act runs
 * after its approval card. A device is added in the guide own-device: its code is secret, so it is never spoken.
 */
class PersonalDeviceTools
{
    public const TOOLS = ['pvd_list', 'pvd_remove', 'pvd_exit', 'pvd_let'];

    public function __construct(private readonly PersonalDevices $devices) {}

    /** What is missing before the card, or null. */
    public function missing(string $userId, string $toolId, array $args): ?string
    {
        $owner = User::query()->whereKey($userId)->where('is_operator', true)->exists();
        if (! $owner && in_array($toolId, ['pvd_exit', 'pvd_let'], true)) {
            return __('Only the owner of this box does that.');
        }
        $s = $this->devices->state($userId, $owner);
        if (! $s['ready']) {
            return __('This box needs a database update first.');
        }
        if (! $s['may']) {
            return __('Only the owner of this box and the grown members of the household have devices here.');
        }

        return match (true) {
            $toolId === 'pvd_remove' && $s['devices'] === [] => __('No phone or computer is on the list.'),
            // A device is never guessed, also when there is only one.
            $toolId === 'pvd_remove' && $this->named($s['devices'], $args) === null => __('Which device? Say one of these: :list.', ['list' => ReaderLanguage::list(array_column($s['devices'], 'name'))]),
            $toolId === 'pvd_exit' && ! isset($args['state']) => __('Shall the internet traffic of the devices go through this box, yes or no?'),
            $toolId === 'pvd_let' && $s['links'] === [] => __('This box is linked with no other box.'),
            $toolId === 'pvd_let' && $this->named($s['links'], $args) === null => __('Which box? Say one of these: :list.', ['list' => ReaderLanguage::list(array_column($s['links'], 'name'))]),
            $toolId === 'pvd_let' && ! isset($args['state']) => __('Shall the devices of that box open this box, yes or no?'),
            default => null,
        };
    }

    /** @return array{text: string, data: array<string, mixed>} */
    public function run(string $userId, string $toolId, array $args): array
    {
        if (($no = $this->missing($userId, $toolId, $args)) !== null) {
            return ['text' => $no, 'data' => []];
        }
        $s = $this->devices->state($userId, User::query()->whereKey($userId)->where('is_operator', true)->exists());
        $on = ($args['state'] ?? null) === 'on';
        $one = $this->named($toolId === 'pvd_let' ? $s['links'] : $s['devices'], $args);
        $no = match ($toolId) {
            'pvd_list' => null,
            'pvd_remove' => $this->devices->remove($userId, $one['id']),
            'pvd_exit' => $this->devices->exit($userId, $on),
            'pvd_let' => $this->devices->letIn($userId, $one['id'], $on),
        };

        return ['text' => $no ?? match ($toolId) {
            'pvd_list' => $this->words($s),
            'pvd_remove' => __(':name is off the private network.', ['name' => $one['name']]),
            'pvd_exit' => $on ? __('The devices can send their internet traffic through this box now. Choose it in the Tailscale app of the device.') : __('This box takes no internet traffic of the devices any more.'),
            'pvd_let' => $on ? __('The devices of :name can open this box now.', ['name' => $one['name']]) : __('The devices of :name do not open this box any more.', ['name' => $one['name']]),
        }, 'data' => []];
    }

    /** The devices in some sentences. */
    public function words(array $s): string
    {
        $of = fn (string $state): string => ReaderLanguage::list(array_column(array_filter($s['devices'], fn ($d) => $d['state'] === $state), 'name'));
        $lines = $s['devices'] === [] ? [__('No phone or computer is on the list.')] : [];
        foreach (['on' => __('Connected now: :list.'), 'off' => __('Not connected now: :list.'), 'waiting' => __('Waiting for its code to be used: :list.'), 'again' => __('These need a new code: :list.')] as $state => $sentence) {
            if (($list = $of($state)) !== '') {
                $lines[] = strtr($sentence, [':list' => $list]);
            }
        }
        if (! $s['on']) {
            $lines[] = __('This box is on no private network.');
        }
        if ($s['exits']) {
            $lines[] = __('Devices can send their internet traffic through this box.');
        }

        return implode(' ', $lines);
    }

    /** The device or box whose name the person said. The longest name wins. */
    private function named(array $list, array $args): ?array
    {
        $text = mb_strtolower((string) ($args['text'] ?? ''));
        $found = null;
        foreach ($list as $x) {
            $name = mb_strtolower(trim((string) $x['name']));
            if ($name !== '' && str_contains($text, $name) && ($found === null || mb_strlen($name) > mb_strlen((string) $found['name']))) {
                $found = $x;
            }
        }

        return $found;
    }

    /**
     * On or off, in the words of the person.
     *
     * @return array{state?: string}
     */
    public static function switchWords(string $message): array
    {
        return PrivateNetworkTools::said($message, __('do not; stop; no longer; close; switch off; turn off'), __('let; switch on; turn on; allow; open; send; use'));
    }
}
