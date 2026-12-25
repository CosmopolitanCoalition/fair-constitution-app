<?php

namespace App\Services\Assistant\Network;

use App\Models\User;
use App\Services\PrivateNetwork\EntryNode;
use App\Services\PrivateNetwork\PrivateNetwork;
use App\Support\ReaderLanguage;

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
 *   pvn_enter       lets the visitors of this box come in through a linked box, the nearest one or the one that is named
 *   pvn_enter_stop  closes that way in
 *   pvn_carry       says whether linked boxes may come in through this box, all of them or one that is named
 *
 * Only the owner of the box uses them. Each act runs after its approval card.
 */
class PrivateNetworkTools
{
    public const TOOLS = ['pvn_state', 'pvn_serve', 'pvn_stop', 'pvn_join', 'pvn_leave', 'pvn_move', 'pvn_itself', 'pvn_enter', 'pvn_enter_stop', 'pvn_carry'];

    public function __construct(private readonly PrivateNetwork $network, private readonly EntryNode $entry) {}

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
            return __('Which box? Say one of these: :list.', ['list' => ReaderLanguage::list(array_column($s['offers'], 'name'))]);
        }
        if ($toolId === 'pvn_move' && $s['role'] === 'in_use') {
            $line = array_values(array_filter($s['members'], fn ($m) => $m['can_serve']));
            if ($line === []) {
                return __('No other box stands ready to be the meeting point.');
            }
            if (count($line) > 1 && $this->box($line, $args) === null) {
                return __('Which box? Say one of these: :list.', ['list' => ReaderLanguage::list(array_column($line, 'name'))]);
            }
        }

        if ($toolId === 'pvn_enter' && ($this->network->state()['entry']['doors'] ?? []) === []) {
            return __('No linked box lets others in now.');
        }
        if ($toolId === 'pvn_carry' && $this->switch($args) === null) {
            return __('Shall linked boxes come in through this box, yes or no?');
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
            // The doors stand nearest first.
            'pvn_enter' => $this->entry->enter($userId, $this->box($s['entry']['doors'], $args) ?? $s['entry']['doors'][0]['id']),
            'pvn_enter_stop' => $this->entry->stopEntering($userId),
            'pvn_carry' => $this->carry($userId, $s, $args),
        };

        return ['text' => $no ?? match ($toolId) {
            'pvn_state' => $this->words($s),
            'pvn_serve' => __('This box becomes a meeting point. Its programs start in some minutes. Open the ports that the page Private network names.'),
            'pvn_stop' => __('This box is no meeting point any more.'),
            'pvn_join' => __('This box comes onto the private network in some minutes.'),
            'pvn_leave' => __('This box leaves the private network. Linked boxes still reach it the way they did before.'),
            'pvn_move' => __('The role of the meeting point moves. The other boxes follow in some minutes.'),
            'pvn_itself' => $this->switch($args) ? __('The role moves by itself when the meeting point is gone.') : __('The role stays until you move it.'),
            'pvn_enter' => __('This box asks the linked box to let its visitors in. That takes some minutes.'),
            'pvn_enter_stop' => __('The way in through the linked box is closed.'),
            'pvn_carry' => $this->switch($args) ? __('Linked boxes can come in through this box now. The page Private network names the port that must be open.') : __('That way in through this box is closed.'),
        }, 'data' => []];
    }

    /** The state in some sentences. */
    public function words(array $s): string
    {
        $on = array_column(array_filter($s['members'], fn ($m) => $m['on']), 'name');
        $lines = match ($s['role']) {
            'in_use' => [__('This box is the meeting point of the private network.'), $s['primary']['up'] === false ? __('It does not answer now.') : ($on === [] ? __('No other box is on it now.') : __('On it now: :list.', ['list' => ReaderLanguage::list($on)]))],
            'none' => [__('This box is on no private network.'), ...($s['offers'] === [] ? [] : [__('A meeting point is offered by: :list.', ['list' => ReaderLanguage::list(array_column($s['offers'], 'name'))])])],
            default => [__('The meeting point is :name.', ['name' => $s['primary']['name']]),
                $s['primary']['up'] === false ? __('It does not answer now.') : ($s['client'] === 'on' ? __('This box is on the private network.') : __('This box is on its way onto the private network.')),
                ...($s['role'] === 'ready' ? [__('This box stands ready to take the role.')] : [])],
        };

        $way = $s['entry']['way'] ?? null;
        if ($way !== null) {
            $lines[] = $way['state'] === 'on' ? __('Visitors come in through :name.', ['name' => $way['name']]) : __('The way in through :name is not open now. The page Private network says why.', ['name' => $way['name']]);
        }
        $in = array_column(array_filter($s['entry']['carried'] ?? [], fn ($b) => $b['on']), 'name');
        if ($in !== []) {
            $lines[] = __('These boxes come in through this one: :list.', ['list' => ReaderLanguage::list($in)]);
        }

        return implode(' ', $lines);
    }

    /** One box when its name was said, else the switch for all of them. A named box never turns the whole switch. */
    private function carry(string $userId, array $s, array $args): ?string
    {
        $on = (bool) $this->switch($args);
        $one = $this->box($s['entry']['carried'] ?? [], $args) ?? $this->box($s['paths'] ?? [], $args);

        return $one === null ? $this->entry->carry($userId, $on) : $this->entry->allow($userId, $one, $on);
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
        // The refusing words are looked for first: "not by itself" holds the words of the other list too.
        return self::said($message, __('not by itself; only when I say; do not move; stay where it is'), __('by itself; on its own; automatically'));
    }

    /**
     * Whether linked boxes may come in, in the words of the person.
     *
     * @return array{state?: string}
     */
    public static function carryWords(string $message): array
    {
        return self::said($message, __('do not; stop; no box; close; switch off'), __('let; switch on; allow; open'));
    }

    /** @return array{state?: string} */
    public static function said(string $message, string $off, string $on): array
    {
        $text = ' '.mb_strtolower($message).' ';
        foreach (['off' => $off, 'on' => $on] as $state => $list) {
            foreach (explode(';', mb_strtolower($list)) as $words) {
                if (trim($words) !== '' && str_contains($text, trim($words))) {
                    return ['state' => $state];
                }
            }
        }

        return [];
    }
}
