<?php

namespace App\Services\Flows;

use App\Services\FirstStart\StartPointAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
 * Going on with a phone (the hand-over). A screen that shows the run offers a code, as a QR code and as
 * an address (offer). The rules:
 *
 *   who offers       a device on the home network that holds the claim, or that may take the run (no
 *                    claim, or an old one). Only the hash of the code is on the run (handover_hash),
 *                    with its end (handover_ends_at) and the hash of the offering screen's own token
 *                    (handover_by). An offer takes no claim: looking still takes nothing.
 *   the code         lives HANDOVER_MINUTES and works once. A new offer of the same screen replaces it.
 *   who takes it     any device on the home network that shows the code takes the claim AT ONCE, also
 *                    from a device with a fresh claim. A device outside never does, with any code.
 *   the way back     the screen that offered may take the run back at once (goOnHere), on the home
 *                    network, while the run is open, whoever has the claim. So the box's own screen is
 *                    never locked out by a phone that went away.
 *   one origin       that screen keeps its place. Another device offers only when the code of that
 *                    screen ran out unused, or when it holds the claim itself while the code is unused.
 *                    After a hand-over the device that took the run offers no code, so it cannot
 *                    take the way back from the first screen.
 *
 * When the flow's host hands the run to the first person (FlowHost), the claim is cleared: the run
 * is then keyed to that person, as every other run.
 *
 * The token is never logged and never sent back in a response body. The hand-over code is in the
 * answer to the screen that shows it and in the body of the request that takes it, never in a request
 * address (the QR address has it after the #, which a browser does not send), so no log has it.
 */
final class BoxClaim
{
    public const SESSION = 'flows.box_claim';

    public const COOKIE = 'box_run';

    /** The words of the refusal. The flow page shows them. */
    public const HELD = 'This box is being set up on another screen. Go on there.';

    /** How long a hand-over code works. */
    public const HANDOVER_MINUTES = 10;

    /** No 0, O, 1, I or L: a person may type the code. */
    private const CODE_LETTERS = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    private const CODE_LENGTH = 8;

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
        // The screen that offered a hand-over keeps its token, so its way back stays (goOnHere).
        $token = self::tokenOf($request, $row->handover_by ?? null) ?? Str::random(64);
        $took = DB::table(FlowRuns::TABLE)->where('id', $row->id)
            ->where(fn ($q) => empty($row->claim_hash) ? $q->whereNull('claim_hash') : $q->where('claim_hash', $row->claim_hash))
            ->update(['claim_hash' => hash('sha256', $token), 'claimed_at' => now(), 'claim_outside' => $outside]);
        if ($took !== 1) {
            throw new FlowRefusal(__(self::HELD), 423);
        }
        self::keepToken($request, $token);
        $row->claim_hash = hash('sha256', $token);
        $row->claimed_at = (string) now();
        $row->claim_outside = $outside;

        return $row;
    }

    /**
     * Offers the run to a phone: a new short-lived code, or null when this device may not offer (the
     * class comment has the rule). Takes no claim.
     */
    public static function offer(Request $request, object $row): ?string
    {
        if (! property_exists($row, 'handover_hash') || ! empty($row->finished_at) || ! StartPointAccess::local($request)) {
            return null;
        }
        $holds = self::holds($request, $row);
        if (! $holds && ! self::mayTake($request, $row)) {
            return null;
        }
        $token = self::tokenOf($request, $holds ? $row->claim_hash : $row->handover_by);
        $origin = $row->handover_by;
        if (! empty($origin) && self::tokenOf($request, $origin) === null) {
            $used = empty($row->handover_hash);
            $live = ! $used && strtotime((string) $row->handover_ends_at) > time();
            if ($used || ($live && ! $holds)) {
                return null;
            }
        }
        if ($token === null) {
            $token = self::tokens($request)[0] ?? Str::random(64);
            self::keepToken($request, $token);
        }
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::CODE_LETTERS[random_int(0, strlen(self::CODE_LETTERS) - 1)];
        }
        // Two screens that offer at the same moment: the first one is the origin, the other shows no code.
        $kept = DB::table(FlowRuns::TABLE)->where('id', $row->id)
            ->where(fn ($q) => empty($origin) ? $q->whereNull('handover_by') : $q->where('handover_by', $origin))
            ->update(['handover_hash' => self::codeHash($code), 'handover_ends_at' => now()->addMinutes(self::HANDOVER_MINUTES), 'handover_by' => hash('sha256', $token)]);

        return $kept === 1 ? $code : null;
    }

    /** The device that shows the code takes the run at once. The code works once. */
    public static function takeOver(Request $request, object $row, string $code): void
    {
        if (! StartPointAccess::local($request)) {
            throw new FlowRefusal(__('This code works only on the home network of the box. Connect to that network and scan the code again.'), 422);
        }
        $hash = self::codeHash($code);
        $good = ! empty($row->handover_hash) && hash_equals((string) $row->handover_hash, $hash)
            && strtotime((string) $row->handover_ends_at) > time() && empty($row->finished_at);
        $token = Str::random(64);
        // The update names the code it uses, so only one of two devices gets the run.
        $took = $good ? DB::table(FlowRuns::TABLE)->where('id', $row->id)->where('handover_hash', $hash)
            ->update(['claim_hash' => hash('sha256', $token), 'claimed_at' => now(), 'claim_outside' => false,
                'handover_hash' => null, 'handover_ends_at' => null]) : 0;
        if ($took !== 1) {
            throw new FlowRefusal(__('This code does not work any more. Scan the code that the screen of the box shows now.'), 422);
        }
        self::keepToken($request, $token);
    }

    /** True when this device offered the run, another device has it now, and this one may take it back. */
    public static function mayGoOnHere(Request $request, object $row): bool
    {
        return empty($row->finished_at) && ! empty($row->claim_hash) && ! self::holds($request, $row)
            && self::tokenOf($request, $row->handover_by ?? null) !== null && StartPointAccess::local($request);
    }

    /** The screen that offered the run takes it back at once. */
    public static function goOnHere(Request $request, object $row): void
    {
        if (self::holds($request, $row)) {
            return;
        }
        if (! self::mayGoOnHere($request, $row)) {
            throw new FlowRefusal(__(self::HELD), 423);
        }
        $token = (string) self::tokenOf($request, $row->handover_by);
        DB::table(FlowRuns::TABLE)->where('id', $row->id)->where('handover_by', $row->handover_by)
            ->update(['claim_hash' => hash('sha256', $token), 'claimed_at' => now(), 'claim_outside' => false,
                'handover_hash' => null, 'handover_ends_at' => null]);
        self::keepToken($request, $token);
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
        DB::table(FlowRuns::TABLE)->where('id', $runId)->update(self::cleared());
    }

    /**
     * The columns of a run handed to its first person. When another device ended the setup, the screen that
     * offered the run stays named (handover_by), so that screen can connect by itself (FirstStart\SetupScreen).
     *
     * @return array<string, mixed>
     */
    public static function handedOver(object $row): array
    {
        $out = self::cleared();
        if (! empty($row->handover_by) && ! empty($row->claim_hash) && $row->handover_by !== $row->claim_hash) {
            unset($out['handover_by']);
        }

        return $out;
    }

    /** True when this device, on the home network, is the screen that offered the run. */
    public static function offered(Request $request, object $row): bool
    {
        return self::tokenOf($request, $row->handover_by ?? null) !== null && StartPointAccess::local($request);
    }

    /** The columns of a run with no claim and no hand-over. @return array<string, mixed> */
    public static function cleared(): array
    {
        return ['claim_hash' => null, 'claimed_at' => null, 'claim_outside' => false]
            + (Schema::hasColumn(FlowRuns::TABLE, 'handover_hash') ? ['handover_hash' => null, 'handover_ends_at' => null, 'handover_by' => null] : []);
    }

    /** A typed code may have small letters, spaces or lines in it. */
    private static function codeHash(string $code): string
    {
        return hash('sha256', (string) preg_replace('/[^A-Z0-9]/', '', strtoupper($code)));
    }

    /** The token of this device that has this hash, or null. */
    private static function tokenOf(Request $request, ?string $hash): ?string
    {
        if ($hash === null || $hash === '') {
            return null;
        }
        foreach (self::tokens($request) as $token) {
            if (hash_equals($hash, hash('sha256', $token))) {
                return $token;
            }
        }

        return null;
    }

    private static function keepToken(Request $request, string $token): void
    {
        if ($request->hasSession()) {
            $request->session()->put(self::SESSION, $token);
        }
        Cookie::queue(Cookie::make(self::COOKIE, $token, 60 * 24 * 365, '/', null, $request->isSecure(), true, false, 'lax'));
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
