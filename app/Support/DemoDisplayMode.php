<?php

namespace App\Support;

use App\Models\InstanceSettings;
use Illuminate\Support\Facades\DB;

/**
 * W-0828 - the display-only community demo.
 *
 * A node with no standing government can show made-up offices, people and events for its own
 * place. The demo is display only. It runs no engine. It writes no row to the real records and
 * no row to the audit chain. The made-up data is built in memory by App\Services\Demo\Display.
 *
 * The only stored state is the switch, instance_settings.community_demo_on. Off leaves nothing
 * behind. The demo is active only while the switch is on and no standing government exists,
 * and only on a demo class box (App\Support\DemoBox, work row W-1023). A live box shows none.
 * When a real government appears, the demo stops at once, with no step by the operator.
 */
final class DemoDisplayMode
{
    /** The container key that holds the remembered answers for this request. */
    private const MEMO = 'demo_display_mode.memo';

    /** How long one read is reused. A web request ends well inside this. */
    private const REUSE_SECONDS = 5.0;

    /** The stored switch. A read that fails answers off. */
    public static function on(): bool
    {
        return self::remember('on', static function (): bool {
            try {
                $value = DB::table('instance_settings')->whereNull('deleted_at')->value('community_demo_on');
            } catch (\Throwable) {
                return false;
            }

            return (bool) $value;
        });
    }

    /**
     * True when a real government stands on this node: an elected or seated legislature member,
     * a certified or final election, or a seated election board member who is a person.
     * Each check is one EXISTS read. A missing table counts as no rows.
     */
    public static function standingGovernment(): bool
    {
        return self::remember('government', static function (): bool {
            // The member filter of JurisdictionController (the seated chamber gate).
            $checks = [
                ['legislature_members', static fn ($q) => $q->whereIn('status', ['elected', 'seated'])->whereNull('deleted_at')],
                ['elections', static fn ($q) => $q->whereIn('status', ['certified', 'final'])->whereNull('deleted_at')],
                // A board row with no user_id is the system seat of a bootstrap board. It is not a person.
                ['election_board_members', static fn ($q) => $q->where('status', 'seated')->whereNotNull('user_id')->whereNull('deleted_at')],
            ];
            foreach ($checks as [$table, $filter]) {
                try {
                    if ($filter(DB::table($table))->exists()) {
                        return true;
                    }
                } catch (\Throwable) {
                    // A missing table holds no rows.
                }
            }

            return false;
        });
    }

    /**
     * True when the switch is on, no standing government exists, and this box is a demo class
     * box. Work row W-1023 (the demo data boundary): a live box shows no made-up government,
     * whatever the stored switch says.
     */
    public static function active(): bool
    {
        return DemoBox::is() && self::on() && ! self::standingGovernment();
    }

    /**
     * Turns the demo on or off. Turning it on while a government stands is refused.
     * Turning it off is never refused. No audit row is written.
     *
     * @return array{ok: bool, on: bool, error: string|null}
     */
    public static function set(bool $on, ?string $actorId = null): array
    {
        self::flush();
        // Work row W-1023: made-up offices and people show on a demo class box only.
        if ($on && ! DemoBox::is()) {
            return ['ok' => false, 'on' => self::on(), 'error' => __('This box is a live box. The display demo runs only on a demo box.')];
        }
        if ($on && self::standingGovernment()) {
            return ['ok' => false, 'on' => self::on(), 'error' => __('This box has a real government. The display demo cannot be turned on.')];
        }

        try {
            $updated = DB::table('instance_settings')->whereNull('deleted_at')->update(['community_demo_on' => $on, 'updated_at' => now()]);
            if ($updated === 0) {
                InstanceSettings::current();
                DB::table('instance_settings')->whereNull('deleted_at')->update(['community_demo_on' => $on, 'updated_at' => now()]);
            }
        } catch (\Throwable) {
            self::flush();

            return ['ok' => false, 'on' => self::on(), 'error' => __('The display demo setting was not saved. Try again.')];
        }

        self::flush();

        return ['ok' => true, 'on' => self::on(), 'error' => null];
    }

    /**
     * What every page receives. The banner shows on a community page while the demo is active.
     *
     * @return array{on: bool, active: bool, banner: bool}
     */
    public static function shared(string $path): array
    {
        $active = self::active();

        return [
            'on' => self::on(),
            'active' => $active,
            'banner' => $active && CommunityMode::civicPath($path),
        ];
    }

    /** Drops the remembered answers, so the next read sees a change made in this request. */
    public static function flush(): void
    {
        app()->forgetInstance(self::MEMO);
    }

    private static function remember(string $key, callable $read): bool
    {
        $app = app();
        $memo = $app->bound(self::MEMO) ? $app->make(self::MEMO) : [];
        // A long-running worker keeps one container. It sees a change after REUSE_SECONDS.
        if (! isset($memo[$key]) || (microtime(true) - $memo[$key]['at']) >= self::REUSE_SECONDS) {
            $memo[$key] = ['value' => (bool) $read(), 'at' => microtime(true)];
            $app->instance(self::MEMO, $memo);
        }

        return $memo[$key]['value'];
    }
}
