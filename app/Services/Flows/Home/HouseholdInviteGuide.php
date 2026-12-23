<?php

namespace App\Services\Flows\Home;

use App\Services\Flows\FlowHolder;
use App\Services\Household\Households;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane GF5-C: the services of the invite-household flow (resources/flows/invite-household.json).
 *
 *   household.invite  makes a one-time invite link through Households::linkInvite, the same call the
 *                     Household page makes (HouseholdController::link): the person's name, email and
 *                     role. The household preset decides who may invite (only the head, by default).
 *                     The box sends no mail: the person who invites passes the link on.
 *   household.link    (read) the open link made for that email, from Households::view (the list the
 *                     Household page shows): its address, the day it ends and the note on the address.
 *
 * The household is the one the person heads, else their own home household.
 */
final class HouseholdInviteGuide
{
    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'household.invite' => $this->invite($holder, $payload),
            'household.link' => $this->link($holder, $payload),
        };
    }

    /** The household the person invites to: the first one they head, else their home household. */
    public static function householdOf(string $userId): ?string
    {
        if (! Schema::hasTable('household_members')) {
            return null;
        }
        $head = DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
            ->where('m.user_id', $userId)->where('m.status', 'active')->where('m.role', 'head')->orderBy('h.created_at')->value('h.id');

        return $head !== null ? (string) $head : (string) app(Households::class)->home($userId)->id;
    }

    private function invite(FlowHolder $holder, array $p): array
    {
        $uid = (string) $holder->userId();
        $household = self::householdOf($uid);
        if ($household === null) {
            return ['status' => 'refused', 'reason' => __('Households are not set up on this box yet.')];
        }
        $role = in_array($p['role'] ?? null, ['adult', 'child', 'guest'], true) ? (string) $p['role'] : 'adult';
        $problem = app(Households::class)->linkInvite($uid, $household, (string) ($p['name'] ?? ''), (string) ($p['email'] ?? ''), $role, null, $role === 'child');
        if ($problem !== null) {
            return ['status' => 'refused', 'reason' => $problem];
        }

        return ['status' => 'accepted', 'words' => __('The invite link is ready.')];
    }

    private function link(FlowHolder $holder, array $p): array
    {
        $uid = (string) $holder->userId();
        $email = mb_strtolower(trim((string) ($p['answers']['who']['email'] ?? '')));
        $household = self::householdOf($uid);
        foreach (app(Households::class)->view($uid)['households'] ?? [] as $h) {
            if ((string) $h['id'] !== $household) {
                continue;
            }
            foreach ((array) ($h['link_invites'] ?? []) as $l) {
                if ($email !== '' && $l['email'] === $email) {
                    return ['status' => 'read', 'found' => true, 'url' => $l['url'], 'name' => $l['name'], 'role' => $l['role'],
                        'expires_at' => $l['expires_at'], 'note' => $l['note'] ?? null, 'household' => (string) $h['name']];
                }
            }
        }

        return ['status' => 'read', 'found' => false];
    }
}
