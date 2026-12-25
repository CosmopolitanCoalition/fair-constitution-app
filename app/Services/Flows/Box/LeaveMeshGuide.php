<?php

namespace App\Services\Flows\Box;

use App\Models\User;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Links\JoinLinks;
use App\Support\ReaderLanguage;

/**
 * The services of the leave-mesh guide (resources/flows/leave-mesh.json). Operator ruling
 * 2026-12-19 (rubric end-box-link): the owner of a box ends its link with another box at any time.
 * The write is JoinLinks::endWithTransition, the act of the Links page (JoinLinksController::end),
 * with the same owner right (BoxOwner). The guide adds no path of its own.
 *
 *   leave.state  (read) the links of this box with other boxes, in words: the name of each box,
 *                the places this box hands back when that link ends, and the places that stay
 *                with the other box. may_act is the owner right.
 *   leave.end    ends the link with the box of the given name. A place this box holds through
 *                the link goes back first, and the answer then says that the link ends when the
 *                other box confirms.
 *
 * Practice: the person practises the owner's job (BoxOwner), so the sample link is read and ended
 * with the owner right. The act runs inside a rehearsal that keeps nothing.
 */
final class LeaveMeshGuide
{
    public const PAGE = '/settings/sharing?part=links';

    public const NOT_OWNER = 'Only the owner of this box ends its links with other boxes.';

    public function __construct(private readonly JoinLinks $links) {}

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $owner = BoxOwner::is($holder);

        return match ($id) {
            'leave.state' => $this->state($holder, $owner),
            'leave.end' => $this->end($holder, $owner, trim((string) ($payload['box'] ?? ''))),
        };
    }

    private function state(FlowHolder $holder, bool $owner): array
    {
        if (! $owner) {
            return ['status' => 'read', 'may_act' => false, 'why' => 'owner', 'page' => self::PAGE, 'words' => __(self::NOT_OWNER)];
        }
        $rows = $this->rows($holder);
        if ($rows === []) {
            return ['status' => 'read', 'may_act' => true, 'links' => 0, 'page' => self::PAGE, 'words' => __('This box has no link with another box now.')];
        }
        $words = [];
        foreach ($rows as $l) {
            $box = (string) $l['node'];
            $line = __('This box is linked with :box.', ['box' => $box]);
            if (! empty($l['returning'])) {
                $line .= ' '.__('It is handing its places back to :box. The link ends when :box confirms.', ['box' => $box]);
            } elseif (! empty($l['loses'])) {
                $line .= ' '.__('If you end that link, this box hands :loses back to :box first.', ['loses' => ReaderLanguage::list($l['loses']), 'box' => $box]);
            }
            if (! empty($l['stays'])) {
                $line .= __(' :stays will stay with :box.', ['stays' => ReaderLanguage::list($l['stays']), 'box' => $box]);
            }
            $words[] = $line;
        }

        return ['status' => 'read', 'may_act' => true, 'links' => count($rows), 'boxes' => array_values(array_map(fn ($l) => (string) $l['node'], $rows)),
            'page' => self::PAGE, 'words' => implode(' ', $words)];
    }

    private function end(FlowHolder $holder, bool $owner, string $name): array
    {
        if (! $owner) {
            return ['status' => 'refused', 'reason' => __(self::NOT_OWNER)];
        }
        $found = array_values(array_filter($this->rows($holder), fn ($l) => mb_strtolower((string) $l['node']) === mb_strtolower($name)));
        if ($name === '' || $found === []) {
            return ['status' => 'refused', 'reason' => __('This box has no link with a box of that name. Give the name as the guide gave it.')];
        }
        $box = (string) $found[0]['node'];
        [$error, $waiting] = $this->links->endWithTransition($this->by($holder), (string) $found[0]['id']);
        if ($error !== null) {
            return ['status' => 'refused', 'reason' => $error];
        }

        return ['status' => 'accepted', 'ended' => $waiting === null,
            'words' => $waiting ?? __('The link with :box has ended. Sharing over it stopped. This box keeps its own data.', ['box' => $box])];
    }

    /** The approved community links of this box with other boxes, at most twenty. */
    private function rows(FlowHolder $holder): array
    {
        $view = $this->links->view($this->by($holder));

        return array_slice(array_values(array_filter((array) ($view['links'] ?? []),
            fn ($l) => $l['status'] === 'active' && $l['kind'] === 'community' && $l['direction'] !== 'local' && ! empty($l['can_end']))), 0, 20);
    }

    /** The person of the run. In practice they act with the owner right, on a copy that is never saved. */
    private function by(FlowHolder $holder): User
    {
        if (! Rehearsal::open()) {
            return $holder->user;
        }
        $copy = clone $holder->user;
        $copy->is_operator = true;

        return $copy;
    }
}
