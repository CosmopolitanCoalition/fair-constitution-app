<?php

namespace App\Services\Display;

/**
 * Lane display (W-0741, W-0730): the USB drives and Bluetooth of the display box, for the assistant and
 * the guided flow. The page has its own controller; both ask the same rule (BoxAccess) and the same
 * box service (BoxHelper), so a spoken act and a press have the same rights.
 *
 * Every answer is [answer, null] when it was done, or [null, sentence] when it was not.
 */
class BoxDevices
{
    public function __construct(private readonly BoxAccess $access, private readonly BoxHelper $box) {}

    /** @return array{level: ?string, display: string, household: ?string, guest_pair: bool, why: ?string} */
    public function caller(string $userId): array
    {
        return $this->access->asking(request(), $userId);
    }

    /**
     * One call to the box. $need is "limited", "pair" or "manager", as on the page.
     *
     * @param  array<string, mixed>  $body
     * @return array{0: ?array<string, mixed>, 1: ?string}
     */
    public function call(string $userId, string $need, string $part, array $body, bool $long = false): array
    {
        if (! $this->box->available()) {
            return [null, __('This box has no device service, so drives and Bluetooth are not available here.')];
        }
        $c = $this->caller($userId);
        if ($c['level'] === null) {
            return [null, (string) $c['why']];
        }
        if ($need === 'manager' && $c['level'] !== 'manager') {
            return [null, __('Only the display\'s owner or a household officer can do that.')];
        }
        if ($need === 'pair' && $c['level'] !== 'manager' && ! $c['guest_pair']) {
            return [null, __('The household has not allowed guests to pair new devices.')];
        }
        $seconds = max(5, (int) config($long ? 'display.box_long_seconds' : 'display.box_seconds', $long ? 75 : 20));
        [$status, $out] = $this->box->call($part, $body + ['display' => $c['display'], 'caller' => ['level' => $c['level'], 'guest_pair' => $c['guest_pair']]], $seconds);
        if ($status >= 200 && $status < 300) {
            return [$out, null];
        }

        return [null, $status === 401 ? __('The device service of this box refused the box\'s token.') : BoxHelper::sentence($out)];
    }

    /** @return array{0: ?list<array<string, mixed>>, 1: ?string} */
    public function drives(string $userId): array
    {
        [$out, $no] = $this->call($userId, 'limited', 'drives', ['action' => 'list']);

        return $no !== null ? [null, $no] : [array_values((array) ($out['drives'] ?? [])), null];
    }

    /**
     * The Bluetooth devices the box knows. With $scan the box looks for new ones first, which needs the
     * right to pair.
     *
     * @return array{0: ?list<array<string, mixed>>, 1: ?string}
     */
    public function bluetooth(string $userId, bool $scan = false): array
    {
        [$out, $no] = $scan ? $this->call($userId, 'pair', 'bluetooth', ['action' => 'scan'], true) : $this->call($userId, 'limited', 'bluetooth', ['action' => 'list']);
        if ($no !== null) {
            return [null, $no];
        }
        if (($out['adapter']['present'] ?? true) === false) {
            return [null, __('This box has no Bluetooth, or its Bluetooth service does not run.')];
        }

        return [array_values((array) ($out['devices'] ?? [])), null];
    }

    /** @return array{0: ?array<string, mixed>, 1: ?string} */
    public function act(string $userId, string $action, string $address): array
    {
        $need = ['pair' => 'pair', 'trust' => 'pair', 'forget' => 'manager'][$action] ?? 'limited';
        if (preg_match(BoxAccess::BT_ADDRESS, $address) !== 1) {
            return [null, __('That is not a Bluetooth device address.')];
        }

        return $this->call($userId, $need, 'bluetooth', ['action' => $action, 'address' => strtoupper($address)], in_array($action, ['pair', 'connect'], true));
    }

    /** The name of a drive as a person reads it. */
    public static function driveName(array $d): string
    {
        return trim((string) ($d['label'] ?? '')) ?: __('USB drive');
    }

    /** The kind of a Bluetooth device in words. */
    public static function kindName(string $kind): string
    {
        return match ($kind) {
            'speaker' => __('speaker'), 'headset' => __('headset'), 'gamepad' => __('game controller'), 'keyboard' => __('keyboard'),
            'mouse' => __('mouse'), 'tablet' => __('drawing tablet'), 'phone' => __('phone'), 'computer' => __('computer'), 'display' => __('screen'),
            default => __('device'),
        };
    }
}
