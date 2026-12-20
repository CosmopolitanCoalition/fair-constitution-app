<?php

namespace App\Http\Presenters;

use App\Models\Petition;
use App\Models\PetitionSignature;
use App\Models\User;
use App\Support\TableSort;

/**
 * The public list of the people who signed a petition, one page at a time.
 *
 * Operator ruling 2026-12-19 (rubric petition-signature-public, row W-0948): the list of signers
 * is public. A signature is an open act (public participation), not a secret ballot. Only live
 * signatures are listed: a signature the person took back is not on the list.
 *
 * Cost: one page reads at most PER_PAGE signature rows in the order of the index
 * petition_signatures_one_live (petition_id, user_id, live rows only), then the names of those
 * people in one read. With no sort, no read grows with the number of signatures of the petition.
 *
 * Operator ruling 2026-12-19 (rubric petition-signer-order, row W-1018): the order means nothing
 * ("who cares"), and the table sorts by any column. The page asks for a sort in the text form
 * "name,-signed_on". App\Support\TableSort holds it to the columns of SORTS. A sorted page orders
 * the live signatures of this one petition (the name sort joins the people of those signatures),
 * so its cost follows the number of signatures of the petition, not the size of the table.
 */
class PetitionSigners
{
    public const PER_PAGE = 50;

    /** The columns the list sorts by. The request gives a key of this list, never a column name. */
    public static function sorts(): array
    {
        return [
            'signed_on' => 'petition_signatures.signed_at',
            'name' => function ($query, string $dir): void {
                $query->leftJoin('users as signer', 'signer.id', '=', 'petition_signatures.user_id')
                    ->orderByRaw('lower(coalesce(nullif(signer.display_name, \'\'), signer.name)) '.($dir === 'desc' ? 'desc' : 'asc'));
            },
        ];
    }

    /**
     * @return array{items: list<array{name: string, signed_on: ?string}>, page: int, pages: int, total: int, per_page: int, sort: string}
     */
    public static function page(Petition $petition, int $page, ?int $total = null, mixed $sort = null): array
    {
        $total ??= $petition->liveSignatureCount();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = max(1, min($page, $pages));

        $query = PetitionSignature::query()
            ->where('petition_signatures.petition_id', (string) $petition->id)
            ->whereNull('petition_signatures.revoked_at');
        $applied = TableSort::apply($query, $sort, self::sorts(), 'petition_signatures.user_id');
        $rows = $query->forPage($page, self::PER_PAGE)
            ->get(['petition_signatures.id', 'petition_signatures.user_id', 'petition_signatures.signed_at']);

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
            'sort' => TableSort::text($applied),
        ];
    }
}
