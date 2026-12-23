<?php

namespace App\Services\Satellite;

use App\Services\Node\NodeKits;
use App\Services\Node\NodeProfileService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Lane satellite-node (ruling travel-box-shape, 2026-12-14): the kind of this node.
 *
 * Every device is a node. A full node runs every part it is set to run. A satellite node is a
 * light node of its own: it signs in, holds the messages and calls, the media player with
 * streaming from the main node, the calendar, tasks and notes copies of own-sync, the voice path,
 * and the TV or car display. It does not host a community, does not run the heavy organization
 * tools and keeps no large data.
 *
 * The kind uses the switches that exist and adds no switch of its own:
 *   - the kits: a satellite runs the Individual and Household kits (NodeProfileService);
 *   - the dormant community part: LightInstall::active() is true on a satellite, so the node
 *     page and /node/community-dormant say that hosting a community is dormant here;
 *   - the world clocks and engine pumps: the scheduler skips them on a satellite (routes/console.php).
 * Reading communities that other nodes host stays open, as on every node.
 *
 * The kind is stored in instance_settings.node_kind. Empty means full, so a box that never chose
 * is a full node and nothing about it changes.
 */
class NodeKind
{
    public const FULL = 'full';

    public const SATELLITE = 'satellite';

    public const KINDS = [self::FULL, self::SATELLITE];

    /** The kits a satellite runs. The Individual kit is always on. */
    public const SATELLITE_KITS = ['individual', 'household'];

    /** What a satellite runs itself. Each is a text key c_personal.sat_run_<id>. */
    public const RUNS = ['sign_in', 'messages', 'calls', 'media', 'calendar', 'tasks', 'notes', 'voice', 'display'];

    /** What a satellite gets from its main node. Each is a text key c_personal.sat_from_<id>. */
    public const FROM_MAIN = ['media_stream', 'sync', 'voice', 'communities'];

    /** What a satellite leaves off. Each is a text key c_personal.sat_off_<id>. */
    public const OFF = ['community_host', 'organization', 'large_data'];

    /** The container key that remembers whether instance_settings has the column. */
    private const COLUMN_MEMO = 'satellite.node_kind_column';

    public function __construct(
        private readonly NodeProfileService $profile,
        private readonly NodeKits $kits,
    ) {}

    /** True when instance_settings holds the kind column. Read once for each application. */
    public static function available(): bool
    {
        $app = app();
        if ($app->bound(self::COLUMN_MEMO)) {
            return (bool) $app->make(self::COLUMN_MEMO);
        }
        try {
            $has = Schema::hasTable('instance_settings') && Schema::hasColumn('instance_settings', 'node_kind');
        } catch (\Throwable) {
            $has = false;
        }
        $app->instance(self::COLUMN_MEMO, $has);

        return $has;
    }

    /** The kind of this node. A box with no choice, or before its database update, is a full node. */
    public static function current(): string
    {
        if (! self::available()) {
            return self::FULL;
        }
        try {
            $kind = DB::table('instance_settings')->whereNull('deleted_at')->value('node_kind');
        } catch (\Throwable) {
            return self::FULL;
        }

        return $kind === self::SATELLITE ? self::SATELLITE : self::FULL;
    }

    public static function isSatellite(): bool
    {
        return self::current() === self::SATELLITE;
    }

    /**
     * Sets the kind of this node and switches the kits to match, through the node profile.
     * A box that becomes a satellite remembers its kit list. A box that becomes full again gets
     * that list back, or every kit when it has none.
     *
     * @return array<string, mixed> the summary after the change
     */
    public function set(string $kind, ?string $actorId = null): array
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException(__('Choose full or satellite.'));
        }
        if (! self::available()) {
            throw new InvalidArgumentException(__('This box needs a database update first.'));
        }
        $before = self::current();
        $row = DB::table('instance_settings')->whereNull('deleted_at')->first();
        if ($row === null) {
            \App\Models\InstanceSettings::current();
            $row = DB::table('instance_settings')->whereNull('deleted_at')->first();
        }
        $scopes = $this->profile->read()['scopes'];
        $this->kits->forget();

        if ($kind === self::SATELLITE) {
            $values = ['node_kind' => self::SATELLITE, 'updated_at' => now()];
            if ($before !== self::SATELLITE) {
                $values['node_kind_kits'] = json_encode($this->kits->state()['hosted']);
            }
            DB::table('instance_settings')->where('id', $row->id)->update($values);
            $this->profile->save(self::SATELLITE_KITS, $scopes, $actorId);
        } else {
            $kept = json_decode((string) ($row->node_kind_kits ?? ''), true);
            $hosted = is_array($kept) && $kept !== [] ? $kept : NodeProfileService::KITS;
            DB::table('instance_settings')->where('id', $row->id)->update(['node_kind' => self::FULL, 'node_kind_kits' => null, 'updated_at' => now()]);
            if ($before === self::SATELLITE) {
                $this->profile->save($hosted, $scopes, $actorId);
            }
        }
        $this->kits->forget();
        \App\Support\CommunityMode::flush();

        if ($before !== $kind) {
            try {
                app(\App\Services\AuditService::class)->append('operator', 'node_kind.changed', ['before' => $before, 'after' => $kind], 'instance_settings', $actorId);
            } catch (\Throwable) {
                // The kind is saved; a missing audit sink is not fatal on a fixture connection.
            }
        }

        return $this->summary();
    }

    /**
     * The kind and what it means, for the node page and the satellite page.
     *
     * @return array{kind: string, available: bool, runs: list<string>, from_main: list<string>, off: list<string>, kits: list<string>}
     */
    public function summary(): array
    {
        $kind = self::current();

        return [
            'kind' => $kind,
            'available' => self::available(),
            'runs' => self::RUNS,
            'from_main' => self::FROM_MAIN,
            'off' => self::OFF,
            'kits' => $this->kits->state()['hosted'],
        ];
    }
}
