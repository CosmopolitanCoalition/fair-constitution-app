<?php

namespace App\Http\Controllers\Organizations;

use App\Http\Controllers\Controller;
use App\Services\Organizations\Discord\OrgDiscordPeople;
use App\Services\Organizations\Discord\OrgDiscordSetup;
use App\Services\Organizations\OrgMemberLevels;
use App\Services\Sites\SiteRefused;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-1114: groups and rooms from a Discord server. The officer reads a server, looks at the preview,
 * changes it and applies it. A member proves that a Discord account is theirs. Nothing is written on Discord.
 */
class OrgDiscordSetupController extends Controller
{
    public function __construct(private readonly OrgDiscordSetup $setup, private readonly OrgDiscordPeople $people, private readonly OrgMemberLevels $levels) {}

    public function show(Request $r, string $organization): JsonResponse
    {
        return $this->answer(fn () => $this->view($r, strtolower($organization)));
    }

    public function read(Request $r, string $organization): JsonResponse
    {
        $d = $r->validate(['account_id' => 'required|string|max:40', 'guild_id' => 'required|string|max:24']);

        return $this->act($r, fn () => ['preview' => $this->setup->read($r->user(), strtolower($organization), $d['account_id'], $d['guild_id'])]);
    }

    public function preview(Request $r, string $organization, string $setup): JsonResponse
    {
        return $this->answer(fn () => ['preview' => $this->setup->preview($r->user(), strtolower($organization), $setup)]);
    }

    public function choose(Request $r, string $organization, string $setup): JsonResponse
    {
        $d = $r->validate(['roles' => 'sometimes|array|max:260', 'roles.*' => 'array', 'channels' => 'sometimes|array|max:520', 'channels.*' => 'array']
            + self::choice('roles') + self::choice('channels') + ['channels.*.for' => 'sometimes|string|max:10']);

        return $this->act($r, fn () => ['preview' => $this->setup->choose($r->user(), strtolower($organization), $setup, $d)]);
    }

    public function apply(Request $r, string $organization, string $setup): JsonResponse
    {
        $d = $r->validate(['stamp' => 'required|string|size:64']);

        return $this->act($r, fn () => ['made' => $this->setup->apply($r->user(), strtolower($organization), $setup, $d['stamp'])] + $this->view($r, strtolower($organization)));
    }

    public function forget(Request $r, string $organization, string $setup): JsonResponse
    {
        return $this->act($r, function () use ($r, $organization, $setup) {
            $this->setup->forget($r->user(), strtolower($organization), $setup);

            return $this->view($r, strtolower($organization));
        });
    }

    public function unlink(Request $r, string $organization, string $link): JsonResponse
    {
        return $this->act($r, function () use ($r, $organization, $link) {
            $this->setup->unlink($r->user(), strtolower($organization), $link);

            return $this->view($r, strtolower($organization));
        });
    }

    public function waiting(Request $r, string $organization): JsonResponse
    {
        return $this->answer(fn () => ['waiting' => $this->people->waiting($r->user(), strtolower($organization))]);
    }

    public function confirm(Request $r, string $organization, string $member): JsonResponse
    {
        return $this->act($r, function () use ($r, $organization, $member) {
            $this->people->confirm($r->user(), strtolower($organization), $member);

            return $this->view($r, strtolower($organization));
        });
    }

    public function invite(Request $r, string $organization): JsonResponse
    {
        $d = $r->validate(['days' => 'nullable|integer|min:1|max:365']);

        return $this->act($r, fn () => ['invite' => $this->people->invite($r->user(), strtolower($organization), isset($d['days']) ? (int) $d['days'] : null, $r)]);
    }

    public function ask(Request $r, string $organization): JsonResponse
    {
        return $this->act($r, fn () => ['asked' => $this->people->ask($r->user(), strtolower($organization))] + $this->view($r, strtolower($organization)));
    }

    /** The member proves the account: a code in the name, the check of it, or the own Discord sign-in. */
    public function prove(Request $r, string $organization, string $way): JsonResponse
    {
        $org = strtolower($organization);

        return $this->act($r, function () use ($r, $org, $way) {
            $code = null;
            match ($way) {
                'code' => $code = $this->people->code($r->user(), $org),
                'check' => $this->people->checkCode($r->user(), $org),
                default => $this->people->bySignIn($r->user(), $org),
            };

            return ($code !== null ? ['code' => $code] : []) + $this->view($r, $org);
        });
    }

    private static function choice(string $what): array
    {
        return [$what.'.*.to' => 'required|string|max:10', $what.'.*.id' => 'sometimes|nullable|uuid', $what.'.*.name' => 'sometimes|nullable|string|max:100'];
    }

    private function view(Request $r, string $org): array
    {
        $out = ['mine' => $this->people->mine($r->user(), $org), 'manage' => $this->levels->mayManage($r->user(), $org)];

        return $out['manage'] && $out['mine']['ready'] ? $out + $this->setup->view($r->user(), $org) + ['people' => $this->people->view($r->user(), $org)] : $out;
    }

    private function act(Request $r, callable $fn): JsonResponse
    {
        \App\Support\DisplaySession::refuseGuestWrite($r);

        return $this->answer($fn);
    }

    private function answer(callable $fn): JsonResponse
    {
        try {
            return response()->json($fn());
        } catch (SiteRefused $e) {
            return response()->json(['message' => $e->getMessage()], in_array($e->getCode(), [403, 404, 409], true) ? $e->getCode() : 422);
        }
    }
}
