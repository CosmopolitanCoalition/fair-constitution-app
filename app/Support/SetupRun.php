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

    /**
     * The 'setup' prop of a step page.
     *
     * $urls may set next_url, back_url, save_url, check_url and locked. By default next_url and
     * back_url name the next and the previous step that show in $ctx: under /setup/rehearsal (with
     * the rehearsal query) in the rehearsal, under /setup/stage otherwise. locked is true by default
     * when the step is set once and the mode is again.
     */
    public static function props(string $mode, string $stepId, array $ctx, array $urls = []): array
    {
        $row = SetupSteps::find($stepId) ?? [];
        $next = SetupSteps::next($stepId, $ctx);
        $back = SetupSteps::back($stepId, $ctx);
        $repeat = (string) ($row['repeat'] ?? 'yes');

        return [
            'mode' => in_array($mode, self::MODES, true) ? $mode : self::REAL,
            'step' => $stepId,
            'part' => $row['page']['part'] ?? null,
            'save_url' => $urls['save_url'] ?? '/api/setup/step/'.$stepId,
            'check_url' => $urls['check_url'] ?? '/api/setup/rehearsal/check/'.$stepId,
            'next_url' => array_key_exists('next_url', $urls) ? $urls['next_url'] : self::stepUrl($mode, $next, $ctx),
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
        if ($mode !== self::REHEARSAL) {
            return '/setup/stage/'.$stepId;
        }
        $query = array_filter([
            'variant' => $ctx['variant'] ?? null,
            'device' => $ctx['device'] ?? null,
            'secure' => isset($ctx['secure']) ? ($ctx['secure'] ? '1' : '0') : null,
            'model' => isset($ctx['model_key']) ? ($ctx['model_key'] ? '1' : '0') : null,
            'online' => isset($ctx['online']) ? ($ctx['online'] ? '1' : '0') : null,
        ], fn ($v) => $v !== null && $v !== '');

        return '/setup/rehearsal/'.$stepId.($query === [] ? '' : '?'.http_build_query($query));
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
