<?php

namespace App\Http\Presenters;

use App\Models\Petition;
use App\Models\PetitionSignature;
use App\Models\User;

/**
 * The public list of the people who signed a petition, one page at a time.
 *
 * Operator ruling 2026-12-19 (rubric petition-signature-public, row W-0948): the list of signers
 * is public. A signature is an open act (public participation), not a secret ballot. Only live
 * signatures are listed: a signature the person took back is not on the list.
 *
 * Cost: one page reads at most PER_PAGE signature rows in the order of the index
 * petition_signatures_one_live (petition_id, user_id, live rows only), then the names of those
 * people in one read. No read grows with the number of signatures of the petition.
 */
class PetitionSigners
{
    public const PER_PAGE = 50;

    /**
     * @return array{items: list<array{name: string, signed_on: ?string}>, page: int, pages: int, total: int, per_page: int}
     */
    public static function page(Petition $petition, int $page, ?int $total = null): array
    {
        $total ??= $petition->liveSignatureCount();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = max(1, min($page, $pages));

        $rows = PetitionSignature::query()
            ->where('petition_id', (string) $petition->id)
            ->whereNull('revoked_at')
            ->orderBy('user_id')
            ->forPage($page, self::PER_PAGE)
            ->get(['id', 'user_id', 'signed_at']);

        $names = $rows->isEmpty() ? collect() : User::query()
            ->whereIn('id', $rows->pluck('user_id')->map(fn ($id) => (string) $id)->all())
            ->get(['id', 'name', 'display_name'])
            ->keyBy(fn (User $u) => (string) $u->id);

        return [
            'items' => $rows->map(function (PetitionSignature $s) use ($names): array {
                $user = $names->get((string) $s->user_id);

                return [
                    'name' => $user !== null ? (string) ($user->display_name ?: $user->name) : __('A resident'),
                    'signed_on' => $s->signed_at?->toDateString(),
                ];
            })->all(),
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'per_page' => self::PER_PAGE,
        ];
    }
}
