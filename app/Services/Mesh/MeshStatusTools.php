<?php

namespace App\Services\Mesh;

use App\Models\User;
use App\Services\Flows\Box\BackupGuide;

/**
 * W-1116 - the mesh status page by voice or by typing: which linked box answers and what needs
 * attention (everyone signed in, with the list that person sees on the page), and the question to
 * every box now with the waiting messages sent again (the owner of the box, after the approval card).
 * The guide mesh-status says the same words.
 */
final class MeshStatusTools
{
    public const TOOLS = ['msh_status', 'msh_check'];

    public const NOT_OWNER = 'Only the owner of this box can do this.';

    /** The most entries that are said. The page holds the rest. */
    private const SAID = 3;

    private const SECONDS = 20.0;

    public function __construct(private readonly MeshHealth $health, private readonly NodeChecks $checks) {}

    /** @return array{text: string, data: array<string, mixed>} */
    public function run(string $userId, string $toolId): array
    {
        $owner = BackupGuide::owns($userId);
        if ($toolId === 'msh_check') {
            return ['text' => $owner ? $this->check(User::query()->find($userId)) : __(self::NOT_OWNER), 'data' => []];
        }

        return ['text' => $this->words($owner, User::query()->find($userId)), 'data' => []];
    }

    public function words(bool $owner, ?User $by): string
    {
        $v = $this->health->brief($owner, $by, self::SAID);
        $out = [match (true) {
            ! $v['ready'] => __('This box is not ready for links with other boxes yet.'),
            ! $v['enabled'] => __('Links to other boxes are switched off on this box.'),
            $v['linked'] === 0 => __('This box is not linked with another box.'),
            default => trans_choice('{1} :answer of :linked linked box answers.|[2,*] :answer of :linked linked boxes answer.', (int) $v['linked'], ['answer' => $v['answer'], 'linked' => $v['linked']]),
        }];
        $list = $v['attention'];
        if ($list['count'] === 0) {
            $out[] = $v['ready'] ? __('Nothing needs your attention.') : '';
        } else {
            $out[] = __('This needs your attention:').' '.implode('. ', array_column($list['entries'], 'title')).'.';
            if ($list['count'] > count($list['entries'])) {
                $out[] = __('And :n more on the page of the linked boxes.', ['n' => $list['count'] - count($list['entries'])]);
            }
        }

        return trim(implode(' ', $out));
    }

    /** Asks every linked box now and sends again what waits. The caller checked the owner. */
    public function check(?User $by): string
    {
        $asked = $this->checks->run(true, self::SECONDS);
        $sent = $this->health->retry(null);

        return trim(__('Boxes asked: :asked. Boxes that answered: :answer.', $asked)
            .($sent > 0 ? ' '.__('Messages delivered: :n.', ['n' => $sent]) : '').' '.$this->words(true, $by));
    }
}
