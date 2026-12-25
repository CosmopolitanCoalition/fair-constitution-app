<?php

namespace App\Services\Assistant\Network;

use App\Models\User;
use App\Services\PrivateNetwork\PrivateNetwork;

/**
 * W-1112: the private network between linked boxes, by the assistant and by voice.
 *
 *   pvn_state   says whether this box is on the network, which box is the meeting point, and who is there
 *   pvn_serve   makes this box a meeting point
 *   pvn_stop    this box is no meeting point any more
 *   pvn_join    brings this box onto the network of a linked box
 *   pvn_leave   takes this box off the network
 *   pvn_move    gives the role of the meeting point to another box, or takes it when the other box is gone
 *   pvn_itself  says whether the role moves by itself when the meeting point is gone
 *
 * Only the owner of the box uses them. Each act runs after its approval card.
 */
class PrivateNetworkTools
{
    public const TOOLS = ['pvn_state', 'pvn_serve', 'pvn_stop', 'pvn_join', 'pvn_leave', 'pvn_move', 'pvn_itself'];

    public function __construct(private readonly PrivateNetwork $network) {}

    /** What is missing before the card, or null. */
    public function missing(string $userId, string $toolId, array $args): ?string
    {
        if (! User::query()->whereKey($userId)->where('is_operator', true)->exists()) {
            return __('Only the owner of this box does that.');
        }
        $s = $toolId === 'pvn_join' || $toolId === 'pvn_move' ? $this->network->state() : null;
        if ($toolId === 'pvn_join' && $s['offers'] === []) {
            return __('No linked box offers a meeting point yet.');
        }
        if ($toolId === 'pvn_join' && count($s['offers']) > 1 && $this->box($s['offers'], $args) === null) {
            return __('Which box? Say one of these: :list.', ['list' => implode(', ', array_column($s['offers'], 'name'))]);
        }
        if ($toolId === 'pvn_move' && $s['role'] === 'in_use') {
            $line = array_values(array_filter($s['members'], fn ($m) => $m['can_serve']));
            if ($line === []) {
                return __('No other box stands ready to be the meeting point.');
            }
            if (count($line) > 1 && $this->box($line, $args) === null) {
                return __('Which box? Say one of these: :list.', ['list' => implode(', ', array_column($line, 'name'))]);
            }
        }

        return $toolId === 'pvn_itself' && $this->switch($args) === null ? __('Shall the role move by itself, yes or no?') : null;
    }

    /** @return array{text: string, data: array<string, mixed>} */
    public function run(string $userId, string $toolId, array $args): array
    {
        if (($no = $this->missing($userId, $toolId, $args)) !== null) {
            return ['text' => $no, 'data' => []];
        }
        $s = $this->network->state();
        $line = array_values(array_filter($s['members'], fn ($m) => $m['can_serve']));
        $no = match ($toolId) {
            'pvn_state' => null,
            'pvn_serve' => $this->network->serve($userId),
            'pvn_stop' => $this->network->stopServing($userId),
            'pvn_join' => $this->network->join($userId, $this->box($s['offers'], $args) ?? $s['offers'][0]['id']),
            'pvn_leave' => $this->network->leave($userId),
            'pvn_move' => $this->network->move($userId, $s['role'] === 'in_use' ? ($this->box($line, $args) ?? $line[0]['id']) : null),
            'pvn_itself' => $this->network->byItself($userId, (bool) $this->switch($args)),
        };

        return ['text' => $no ?? match ($toolId) {
            'pvn_state' => $this->words($s),
            'pvn_serve' => __('This box becomes a meeting point. Its programs start in some minutes. Open the ports that the page Private network names.'),
            'pvn_stop' => __('This box is no meeting point any more.'),
            'pvn_join' => __('This box comes onto the private network in some minutes.'),
            'pvn_leave' => __('This box leaves the private network. Linked boxes still reach it the way they did before.'),
            'pvn_move' => __('The role of the meeting point moves. The other boxes follow in some minutes.'),
            'pvn_itself' => $this->switch($args) ? __('The role moves by itself when the meeting point is gone.') : __('The role stays until you move it.'),
        }, 'data' => []];
    }

    /** The state in some sentences. */
    public function words(array $s): string
    {
        $on = array_column(array_filter($s['members'], fn ($m) => $m['on']), 'name');
        $lines = match ($s['role']) {
            'in_use' => [__('This box is the meeting point of the private network.'), $on === [] ? __('No other box is on it now.') : __('On it now: :list.', ['list' => implode(', ', $on)])],
            'none' => [__('This box is on no private network.'), ...($s['offers'] === [] ? [] : [__('A meeting point is offered by: :list.', ['list' => implode(', ', array_column($s['offers'], 'name'))])])],
            default => [__('The meeting point is :name.', ['name' => $s['primary']['name']]),
                $s['primary']['up'] === false ? __('It does not answer now.') : ($s['client'] === 'on' ? __('This box is on the private network.') : __('This box is on its way onto the private network.')),
                ...($s['role'] === 'ready' ? [__('This box stands ready to take the role.')] : [])],
        };

        return implode(' ', $lines);
    }

    /** The box whose name the person said. The longest name wins. */
    private function box(array $list, array $args): ?string
    {
        $text = mb_strtolower((string) ($args['text'] ?? ''));
        $found = null;
        $length = 0;
        foreach ($list as $x) {
            $name = mb_strtolower(trim((string) $x['name']));
            if ($name !== '' && mb_strlen($name) > $length && str_contains($text, $name)) {
                [$found, $length] = [$x['id'], mb_strlen($name)];
            }
        }

        return $found;
    }

    private function switch(array $args): ?bool
    {
        return match ($args['state'] ?? null) {
            'on' => true, 'off' => false, default => null
        };
    }

    /**
     * On or off, in the words of the person.
     *
     * @return array{state?: string}
     */
    public static function switchWords(string $message): array
    {
        $text = ' '.mb_strtolower($message).' ';
        // The refusing words are looked for first: "not by itself" holds the words of the other list too.
        foreach (['off' => __('not by itself; only when I say; do not move; stay where it is'), 'on' => __('by itself; on its own; automatically')] as $state => $list) {
            foreach (explode(';', mb_strtolower($list)) as $words) {
                if (trim($words) !== '' && str_contains($text, trim($words))) {
                    return ['state' => $state];
                }
            }
        }

        return [];
    }
}
