<?php

namespace App\Services\Signing;

use App\Models\User;

/**
 * Row W-1115: the signing program of this box, by the assistant and by voice.
 *
 *   sgn_status  says where the program, its name and its connection stand
 *   sgn_start   asks the box to start the program
 *   sgn_stop    asks the box to stop it
 *   sgn_test    asks DocuSeal one time, and uses the connection for everybody here when it answers
 *
 * Only the owner of the box uses the three acts, and each one runs after its approval card. No key is ever an
 * argument: a key is pasted in the guided setup only.
 */
final class SigningTools
{
    public const STATUS = 'sgn_status';

    public const ACTS = ['sgn_start', 'sgn_stop', 'sgn_test'];

    public function __construct(private readonly SigningProgram $signing) {}

    /** What is missing before the card, or null. A request that cannot be done files no card. */
    public function missing(string $userId): ?string
    {
        return $this->owner($userId) ? null : __('Only the owner of this box does that.');
    }

    /** @return array{text: string, data: array<string, mixed>} */
    public function run(string $userId, string $toolId): array
    {
        if ($toolId === self::STATUS) {
            return ['text' => $this->owner($userId) ? $this->signing->words($userId) : ($this->signing->connectionFor($userId) !== null
                ? __('You can use DocuSeal to sign on this box.') : __('Signing with DocuSeal is not ready on this box. Signing inside the app works.')), 'data' => []];
        }
        if (($no = $this->missing($userId)) !== null) {
            return ['text' => $no, 'data' => []];
        }

        return ['text' => match ($toolId) {
            'sgn_start' => $this->signing->ask('start', $userId) ?? __('The box starts the signing program now. The first start can take some minutes.'),
            'sgn_stop' => $this->signing->ask('stop', $userId) ?? __('The box stops the signing program now. Its documents stay.'),
            'sgn_test' => $this->signing->test($userId)['words'],
        }, 'data' => []];
    }

    private function owner(string $userId): bool
    {
        return User::query()->whereKey($userId)->where('is_operator', true)->exists();
    }
}
