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
 * run has no person to key it to. So the first device that CHANGES the run takes it: the server
 * makes a random token, keeps it in that device's session and in a cookie of that device (the
 * cookie outlives a lost session and a power cut), and keeps only the hash of the token on the run
 * (flow_runs.claim_hash). From then on:
 *
 *   the device with the token   reads and changes the run; each use renews the claim (claimed_at)
 *   any other device            reads nothing and changes nothing, while the claim is fresh
 *   an old claim                (no use for flows.box_claim_minutes) may be taken by a device on the
 *                               home network. This is the way back for a device that lost its
 *                               token: a box with one screen is never locked out for good.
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

    /** True when the run is claimed and the claim is fresh. */
    public static function fresh(?object $row): bool
    {
        if ($row === null || empty($row->claim_hash) || empty($row->claimed_at)) {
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

    /**
     * True when this request may READ the run: no device has it, this device has it, or the claim
     * is old and the request comes from the home network.
     */
    public static function mayRead(Request $request, ?object $row): bool
    {
        if ($row === null || empty($row->claim_hash) || self::holds($request, $row)) {
            return true;
        }

        return ! self::fresh($row) && StartPointAccess::local($request);
    }

    /**
     * Admits a request to a box-held run, or refuses it (423). $write: the request changes the run;
     * a device with no claim then takes it. Answers the run as it is after that.
     */
    public static function admit(Request $request, object $row, bool $write): object
    {
        if (! self::mayRead($request, $row)) {
            throw new FlowRefusal(self::HELD, 423);
        }
        if (self::holds($request, $row)) {
            // Renewed at most once a minute: a page that asks every few seconds writes little.
            if (empty($row->claimed_at) || strtotime((string) $row->claimed_at) < time() - 60) {
                DB::table(FlowRuns::TABLE)->where('id', $row->id)->update(['claimed_at' => now()]);
                $row->claimed_at = (string) now();
            }

            return $row;
        }
        if (! $write) {
            return $row;
        }
        // No claim, or an old one: this device takes the run. Only one of two devices that try at
        // the same moment wins: the update names the claim it replaces.
        $token = Str::random(64);
        $took = DB::table(FlowRuns::TABLE)->where('id', $row->id)
            ->where(fn ($q) => empty($row->claim_hash) ? $q->whereNull('claim_hash') : $q->where('claim_hash', $row->claim_hash))
            ->update(['claim_hash' => hash('sha256', $token), 'claimed_at' => now()]);
        if ($took !== 1) {
            throw new FlowRefusal(self::HELD, 423);
        }
        if ($request->hasSession()) {
            $request->session()->put(self::SESSION, $token);
        }
        Cookie::queue(Cookie::make(self::COOKIE, $token, 60 * 24 * 365, '/', null, $request->isSecure(), true, false, 'lax'));
        $row->claim_hash = hash('sha256', $token);
        $row->claimed_at = (string) now();

        return $row;
    }

    /** Clears the claim: the run was handed to a person, or ended. */
    public static function clear(string $runId): void
    {
        DB::table(FlowRuns::TABLE)->where('id', $runId)->update(['claim_hash' => null, 'claimed_at' => null]);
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
