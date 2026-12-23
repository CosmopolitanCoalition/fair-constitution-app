<?php

namespace App\Services\Flows;

use App\Services\FirstStart\StartPointAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane GF7: a run before sign-in belongs to one device.
 *
 * A flow whose holders name the box may run before any account exists (FlowHolder::box). Such a
 * run has no person to key it to. So the first device that CHANGES the run takes it, from the home
 * network or from outside it (a cloud box, or a box behind a tunnel, runs its first start from
 * outside). The row records which (flow_runs.claim_outside, StartPointAccess::local). The
 * server makes a random token, keeps it in that device's session and in a cookie of that device (the
 * cookie outlives a lost session and a power cut), and keeps only the hash of the token on the run
 * (flow_runs.claim_hash). From then on:
 *
 *   the device with the token   reads and changes the run; each use renews the claim (claimed_at)
 *   any other device            reads nothing and changes nothing, while the claim is fresh
 *   a claim from outside        (the device was outside the home network when it claimed or last
 *                               renewed) a device on the home network takes it AT ONCE: the box's
 *                               owner at home is never held off by a device outside. Another outside
 *                               device takes it only when it is old (no use for
 *                               flows.box_claim_minutes).
 *   a claim from the home       another home device takes it only when it is old. This is the way
 *                               back for a device that lost its token: a box with one screen is never
 *                               locked out for good. An outside device never takes it.
 *   a finished run              its claim is old at once (the run ended; FirstStartHost::done also
 *                               clears it), so another device in the home goes on.
 *
 * An open page asks for its run every few seconds (resources/js/flows/follow.js), so a setup that
 * is on a screen keeps its claim for as long as that screen shows it.
 *
 * When the flow's host hands the run to the first person (FlowHost), the claim is cleared: the run
 * is then keyed to that person, as every other run.
 *
 * The token is never logged and never sent back in a response body.
 */
final class BoxClaim
{
    public const SESSION = 'flows.box_claim';

    public const COOKIE = 'box_run';

    /** The words of the refusal. The flow page shows them. */
    public const HELD = 'This box is being set up on another screen. Go on there.';

    /** Minutes with no use after which a claim is old. Never longer than a session lives. */
    public static function minutes(): int
    {
        $set = (int) config('flows.box_claim_minutes', 0);
        $session = max(1, (int) config('session.lifetime', 120));

        return $set > 0 ? min($set, $session) : min(10, $session);
    }

    /** True when the run is claimed and the claim is fresh. The claim of a finished run is never fresh. */
    public static function fresh(?object $row): bool
    {
        if ($row === null || empty($row->claim_hash) || empty($row->claimed_at) || ! empty($row->finished_at)) {
            return false;
        }

        return strtotime((string) $row->claimed_at) > time() - self::minutes() * 60;
    }

    /** True when this request comes from the device that holds the claim of the run. */
    public static function holds(Request $request, ?object $row): bool
    {
        if ($row === null || empty($row->claim_hash)) {
            return false;
        }
        foreach (self::tokens($request) as $token) {
            if (hash_equals((string) $row->claim_hash, hash('sha256', $token))) {
                return true;
            }
        }

        return false;
    }

    /** True when this request may READ the run: no device has it, this device has it, or it may take the claim. */
    public static function mayRead(Request $request, ?object $row): bool
    {
        if ($row === null || empty($row->claim_hash) || self::holds($request, $row)) {
            return true;
        }

        return self::mayTake($request, $row);
    }

    /** True when this request may take the run: no claim, or the claim rules in the class comment. */
    private static function mayTake(Request $request, object $row): bool
    {
        if (empty($row->claim_hash)) {
            return true;
        }
        $local = StartPointAccess::local($request);
        if (! empty($row->claim_outside)) {
            return $local || ! self::fresh($row);
        }

        return $local && ! self::fresh($row);
    }

    /**
     * Admits a request to a box-held run, or refuses it (423). $write: the request changes the run;
     * a device with no claim then takes it. Answers the run as it is after that.
     */
    public static function admit(Request $request, object $row, bool $write): object
    {
        if (! self::mayRead($request, $row)) {
            throw new FlowRefusal(__(self::HELD), 423);
        }
        if (self::holds($request, $row)) {
            // Renewed at most once a minute: a page that asks every few seconds writes little. A
            // change of network is recorded at once: it decides whether a home device may take over.
            $outside = ! StartPointAccess::local($request);
            if (empty($row->claimed_at) || strtotime((string) $row->claimed_at) < time() - 60 || (bool) ($row->claim_outside ?? false) !== $outside) {
                DB::table(FlowRuns::TABLE)->where('id', $row->id)->update(['claimed_at' => now(), 'claim_outside' => $outside]);
                $row->claimed_at = (string) now();
                $row->claim_outside = $outside;
            }

            return $row;
        }
        if (! $write) {
            return $row;
        }
        // No claim, or one this device may take (mayTake). Only one of two devices that try at the
        // same moment wins: the update names the claim it replaces.
        if (! self::mayTake($request, $row)) {
            throw new FlowRefusal(__(self::HELD), 423);
        }
        $outside = ! StartPointAccess::local($request);
        $token = Str::random(64);
        $took = DB::table(FlowRuns::TABLE)->where('id', $row->id)
            ->where(fn ($q) => empty($row->claim_hash) ? $q->whereNull('claim_hash') : $q->where('claim_hash', $row->claim_hash))
            ->update(['claim_hash' => hash('sha256', $token), 'claimed_at' => now(), 'claim_outside' => $outside]);
        if ($took !== 1) {
            throw new FlowRefusal(__(self::HELD), 423);
        }
        if ($request->hasSession()) {
            $request->session()->put(self::SESSION, $token);
        }
        Cookie::queue(Cookie::make(self::COOKIE, $token, 60 * 24 * 365, '/', null, $request->isSecure(), true, false, 'lax'));
        $row->claim_hash = hash('sha256', $token);
        $row->claimed_at = (string) now();
        $row->claim_outside = $outside;

        return $row;
    }

    /**
     * Lane GF10: what a READ of a box-held run shows. A run no device has claimed (claim_hash empty)
     * may be read by any device, from the home network or from outside it, so the read shows the
     * position only: the step, the path with no answers, no answers and no acts. A run with no
     * claim has answers only when its claim was cleared (a finished run, a restored box); those
     * answers (the owner's name, the home, the places, the address of the box) stay on the box.
     * A claimed run is read only by the device that may also change it (mayRead), and shows all.
     */
    public static function shown(object $row): object
    {
        if (! empty($row->claim_hash)) {
            return $row;
        }
        $copy = clone $row;
        $copy->answers = '{}';
        $copy->acts = '{}';

        return $copy;
    }

    /** Clears the claim: the run was handed to a person, or ended. */
    public static function clear(string $runId): void
    {
        DB::table(FlowRuns::TABLE)->where('id', $runId)->update(['claim_hash' => null, 'claimed_at' => null, 'claim_outside' => false]);
    }

    /** @return list<string> the tokens this device shows: its session's and its cookie's */
    private static function tokens(Request $request): array
    {
        $out = [];
        if ($request->hasSession() && is_string($t = $request->session()->get(self::SESSION)) && $t !== '') {
            $out[] = $t;
        }
        if (is_string($c = $request->cookie(self::COOKIE)) && $c !== '') {
            $out[] = $c;
        }

        return $out;
    }
}
