<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Setup flow wave V1 (W-0767, W-0768): the run mode of a setup page, and the 'setup' prop.
 *
 * Three modes:
 *   real       the first walk of the real flow
 *   again      'Run this stage again' on a box that is set up
 *   rehearsal  the rehearsal: the page shows and validates, nothing is saved
 * The mode is the request attribute 'setup_run'. The middleware SetupRehearsal sets it to
 * rehearsal. In the rehearsal no code calls StepPage::save; that is the structural rule. The
 * write listener of the middleware is the pin: noteWrite() records every write it sees.
 */
final class SetupRun
{
    public const REAL = 'real';

    public const AGAIN = 'again';

    public const REHEARSAL = 'rehearsal';

    public const MODES = [self::REAL, self::AGAIN, self::REHEARSAL];

    /** The request attribute that holds the mode. */
    public const ATTRIBUTE = 'setup_run';

    /** @var list<string> the write statements seen while a rehearsal request runs */
    private static array $writes = [];

    private static int $depth = 0;

    public static function mode(Request $request): string
    {
        $mode = $request->attributes->get(self::ATTRIBUTE, self::REAL);

        return in_array($mode, self::MODES, true) ? $mode : self::REAL;
    }

    public static function isRehearsal(Request $request): bool
    {
        return self::mode($request) === self::REHEARSAL;
    }

    /** The address of the real page of one step (StepController::page). */
    public const STEP_PATH = '/setup/walk/';

    /** The address of the card of one step (StageController::page), for a step with no page of its own. */
    public const CARD_PATH = '/setup/stage/';

    /** Where the walk ends: the home page with the Finish setting up card. */
    public const DONE_URL = '/workspace';

    /**
     * The 'setup' prop of a step page.
     *
     * $urls may set next_url, back_url, save_url, check_url and locked. By default next_url and
     * back_url name the next and the previous step of the same walk that show in $ctx:
     *   rehearsal  /setup/rehearsal/{step} with the rehearsal query; null at the end of the walk;
     *   real       /setup/walk/{step}; at the end of the walk, /workspace;
     *   again      /setup/walk/{step}?run=again, inside the stage only; after the last step of the
     *              stage, /workspace; back is null on the first step of the stage.
     * /setup/stage/{id} is the address of a STAGE ('Run this stage again'), never of a step.
     * check_url carries the rehearsal query, so the check validates the same context the page
     * shows. locked is true by default when the step is set once and the mode is again.
     */
    public static function props(string $mode, string $stepId, array $ctx, array $urls = []): array
    {
        $mode = in_array($mode, self::MODES, true) ? $mode : self::REAL;
        $row = SetupSteps::find($stepId) ?? [];
        $next = SetupSteps::next($stepId, $ctx);
        $back = SetupSteps::back($stepId, $ctx);
        if ($mode === self::AGAIN) {
            $stage = $row['stage'] ?? null;
            $next = $next !== null && (SetupSteps::find($next)['stage'] ?? null) === $stage ? $next : null;
            $back = $back !== null && (SetupSteps::find($back)['stage'] ?? null) === $stage ? $back : null;
        }
        $repeat = (string) ($row['repeat'] ?? 'yes');
        $nextUrl = self::stepUrl($mode, $next, $ctx) ?? ($mode === self::REHEARSAL ? null : self::DONE_URL);

        return [
            'mode' => $mode,
            'step' => $stepId,
            'part' => $row['page']['part'] ?? null,
            'save_url' => $urls['save_url'] ?? '/api/setup/step/'.$stepId,
            'check_url' => $urls['check_url'] ?? '/api/setup/rehearsal/check/'.$stepId.($mode === self::REHEARSAL ? self::rehearsalQuery($ctx) : ''),
            'next_url' => array_key_exists('next_url', $urls) ? $urls['next_url'] : $nextUrl,
            'back_url' => array_key_exists('back_url', $urls) ? $urls['back_url'] : self::stepUrl($mode, $back, $ctx),
            'context' => $ctx,
            'repeat' => $repeat,
            'locked' => (bool) ($urls['locked'] ?? ($mode === self::AGAIN && $repeat === 'once')),
        ];
    }

    /** The address of one step in a mode, or null for no step. */
    public static function stepUrl(string $mode, ?string $stepId, array $ctx = []): ?string
    {
        if ($stepId === null) {
            return null;
        }
        // A step in the list with no page of its own (for example S2.1, S2.2, S3.1) has no address
        // under /setup/walk. Outside the rehearsal its card at /setup/stage/{id} stands for it, the
        // same address the Finish setting up card gives it (SetupProgress::continueUrl).
        if ($mode !== self::REHEARSAL && ! SetupSteps::hasPage($stepId)) {
            return self::CARD_PATH.$stepId;
        }

        return match ($mode) {
            self::REHEARSAL => '/setup/rehearsal/'.$stepId.self::rehearsalQuery($ctx),
            self::AGAIN => self::STEP_PATH.$stepId.'?run=again',
            default => self::STEP_PATH.$stepId,
        };
    }

    /** The rehearsal query of a context ('?variant=..&device=..'), or '' when it holds none of those keys. */
    public static function rehearsalQuery(array $ctx): string
    {
        $query = array_filter([
            'variant' => $ctx['variant'] ?? null,
            'device' => $ctx['device'] ?? null,
            'secure' => isset($ctx['secure']) ? ($ctx['secure'] ? '1' : '0') : null,
            'model' => isset($ctx['model_key']) ? ($ctx['model_key'] ? '1' : '0') : null,
            'online' => isset($ctx['online']) ? ($ctx['online'] ? '1' : '0') : null,
        ], fn ($v) => $v !== null && $v !== '');

        return $query === [] ? '' : '?'.http_build_query($query);
    }

    /** Marks the start of a rehearsal request. The write list starts empty. */
    public static function begin(): void
    {
        if (self::$depth === 0) {
            self::$writes = [];
        }
        self::$depth++;
    }

    /** Marks the end of a rehearsal request. */
    public static function end(): void
    {
        self::$depth = max(0, self::$depth - 1);
    }

    /** True while a rehearsal request runs. */
    public static function active(): bool
    {
        return self::$depth > 0;
    }

    /** Records one write statement seen during a rehearsal request. */
    public static function noteWrite(string $sql): void
    {
        self::$writes[] = $sql;
    }

    /** @return list<string> the write statements seen during the last rehearsal request */
    public static function writes(): array
    {
        return self::$writes;
    }
}
