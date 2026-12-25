<?php

namespace App\Services\Assistant\Network;

use App\Models\User;
use App\Services\Node\BoxFirewall;
use App\Services\Node\ExposedServices;

/**
 * W-1112: the open ports of this box, by the assistant and by voice.
 *
 *   nbx_ports       says which services answer, from where, and which open port is not on the list
 *   nbx_close       closes the box to all that is not on the list, for two minutes
 *   nbx_keep        keeps the closed box
 *   nbx_open        goes back to watching, so nothing is blocked
 *   nbx_port_reach  says from where one service may be reached
 *
 * Only the owner of the box uses them. Each act runs after its approval card.
 */
class BoxPortTools
{
    public const TOOLS = ['nbx_ports', 'nbx_close', 'nbx_keep', 'nbx_open', 'nbx_port_reach'];

    /**
     * The service and the reach in the words of the person, for example "remote sign-in only at home".
     * The names of the services and the words of each reach come from the word list of the language.
     *
     * @return array{service?: string, reach?: string}
     */
    public static function words(string $message): array
    {
        $text = mb_strtolower($message);
        $out = [];
        $length = 0;
        foreach (array_keys(ExposedServices::CATALOGUE) as $id) {
            $name = mb_strtolower((string) ExposedServices::find($id)['name']);
            if (mb_strlen($name) > $length && str_contains($text, $name)) {
                [$out['service'], $length] = [$id, mb_strlen($name)];
            }
        }
        // The widest words first: "from linked boxes and at home" is the reach of the linked boxes.
        foreach (['internet' => __('from everywhere; from outside; from the internet'), 'mesh' => __('linked boxes; my other boxes'),
            'home' => __('at home; home network; only home'), 'box' => __('this box only; only this box; nobody; from nowhere')] as $reach => $list) {
            foreach (explode(';', mb_strtolower($list)) as $words) {
                if (trim($words) !== '' && str_contains($text, trim($words))) {
                    return $out + ['reach' => $reach];
                }
            }
        }

        return $out;
    }

    /** What is missing before the card, or null. A request that cannot be done files no card. */
    public function missing(string $userId, string $toolId, array $args): ?string
    {
        if (! User::query()->whereKey($userId)->where('is_operator', true)->exists()) {
            return __('Only the owner of this box does that.');
        }
        if ($toolId !== 'nbx_port_reach') {
            return null;
        }
        $service = ExposedServices::find((string) ($args['service'] ?? ''));

        return match (true) {
            $service === null => __('Which service? For example: open remote sign-in only at home.'),
            ! in_array($args['reach'] ?? null, ExposedServices::REACHES, true) => __('From where? Say this box only, at home, linked boxes, or from everywhere.'),
            ! in_array($args['reach'], ExposedServices::choices($service['id']), true) => __(':name cannot be opened that way.', ['name' => $service['name']]),
            default => null,
        };
    }

    /** @return array{text: string, data: array<string, mixed>} */
    public function run(string $userId, string $toolId, array $args): array
    {
        if (($no = $this->missing($userId, $toolId, $args)) !== null) {
            return ['text' => $no, 'data' => []];
        }
        $wall = app(BoxFirewall::class);
        $no = match ($toolId) {
            'nbx_ports' => null,
            'nbx_close' => $wall->close($userId),
            'nbx_keep' => $wall->keep($userId),
            'nbx_open' => $wall->open($userId),
            'nbx_port_reach' => $wall->reach($userId, (string) $args['service'], (string) $args['reach']),
        };

        return ['text' => $no ?? match ($toolId) {
            'nbx_ports' => $wall->words(),
            'nbx_close' => __('The box closes in some seconds. Look if your phone still opens it, then say: keep the box closed. Without that it opens again after two minutes.'),
            'nbx_keep' => __('The box stays closed. Only the services on the list answer.'),
            'nbx_open' => __('Nothing is blocked now. The firewall only watches.'),
            'nbx_port_reach' => __(':name now answers :reach.', ['name' => ExposedServices::find((string) $args['service'])['name'], 'reach' => BoxFirewall::reachWords((string) $args['reach'])])
                .($wall->state()['asked'] && ($wall->state()['phase'] === 'closed') ? ' '.__('The box is closed, so say: keep the box closed. Without that the old choice comes back after two minutes.') : ''),
        }, 'data' => []];
    }
}
