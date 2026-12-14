<?php

namespace App\Services\Notifier;

use Illuminate\Support\Carbon;

/**
 * Lane notifier (W-0736): one signal on its way to one person. The rules read and change it in a
 * fixed order. Each rule adds one step, so the record says what each rule decided.
 */
class NotifierCase
{
    /** @var list<array{rule: string, outcome: string}> */
    public array $steps = [];

    /** The moment a held signal is sent, or null when it is not held. */
    public ?Carbon $holdUntil = null;

    /** Why it is held: quiet_hours, room_quiet_hours, dictation or call. */
    public ?string $holdReason = null;

    /** True when a flood folds this signal into one summary. */
    public bool $collapsed = false;

    /**
     * @param  list<string>  $channels  the channels of the person for this priority
     * @param  string  $audienceHome  home when one person of the audience is at home, away when all are known away, else unknown
     */
    public function __construct(
        public readonly string $signalId,
        public readonly string $userId,
        public readonly int $priority,
        public readonly string $title,
        public readonly ?string $key,
        public readonly ?string $roomId,
        public array $channels,
        public readonly string $audienceHome = 'unknown',
    ) {}

    public function step(string $rule, string $outcome): void
    {
        $this->steps[] = ['rule' => $rule, 'outcome' => $outcome];
    }

    /** Holds the signal until the given moment. A later moment wins over an earlier one. */
    public function hold(Carbon $until, string $reason): void
    {
        if ($this->holdUntil === null || $until->greaterThan($this->holdUntil)) {
            $this->holdUntil = $until->copy();
            $this->holdReason = $reason;
        }
    }

    public function addChannel(string $channel): void
    {
        if (! in_array($channel, $this->channels, true)) {
            $this->channels[] = $channel;
        }
    }

    public function removeChannel(string $channel): void
    {
        $this->channels = array_values(array_filter($this->channels, fn ($c) => $c !== $channel));
    }
}
