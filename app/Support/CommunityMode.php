<?php

namespace App\Support;

use App\Services\Node\NodeKits;
use App\Services\Node\NodeProfileService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * W-0494 - the one class that answers "does this node run the simulation or a real community".
 *
 * The node profile (NodeProfileService) is the store. The Community kit carries a mode:
 * `simulation` shows the generated world, and every civic page carries one banner that says so.
 * `real` counts real people only. A real person is a row that App\Support\RealPeople returns.
 *
 * Every civic read that lists or counts people passes its query through people() or
 * joinedUsers(). In simulation mode both leave the query as it is. In real mode both keep only
 * real people. The filter is a lookup against the partial index behind RealPeople, so no read
 * walks the users table.
 *
 * Switching the mode changes what the reads return. It never deletes or changes a person,
 * a seat, a candidacy or a vote.
 */
final class CommunityMode
{
    public const SIMULATION = 'simulation';

    public const REAL = 'real';

    /**
     * The first path segment of every civic page. A page under one of these carries the
     * simulation banner while the node runs the simulation.
     */
    public const CIVIC_PATHS = [
        'jurisdictions', 'legislatures', 'elections', 'candidates', 'vacancies', 'votes', 'bills',
        'committees', 'meetings', 'petitions', 'executives', 'departments', 'board', 'judiciary',
        'judiciaries', 'cases', 'constitutional-challenges', 'civic', 'residency', 'people',
        'halls', 'square', 'economy',
    ];

    /** How long one read of the mode is reused. A long-running worker sees a switch after this. */
    private const REUSE_SECONDS = 5.0;

    /** The container key that holds the remembered mode. A new application starts with none. */
    private const MEMO = 'community_mode.memo';

    /**
     * The mode of the Community kit, or null when the kit is off.
     * A saved choice wins. A node with no saved choice runs the default of defaultMode(): a real
     * community on a fresh box (W-0779, design S3.1), the simulation where simulated people exist.
     * The simulation shows only on a demo class box (DemoBox, work row W-1023): on a live box the
     * mode is `real`, whatever was saved and whichever person rows exist.
     * A read that fails answers `simulation` on a demo class box, so a broken settings table never
     * hides a person there, and `real` on a live box.
     * The read never creates the settings row.
     */
    public static function current(): ?string
    {
        $app = app();
        if ($app->bound(self::MEMO)) {
            $memo = $app->make(self::MEMO);
            if ((microtime(true) - $memo['at']) < self::REUSE_SECONDS) {
                return $memo['mode'];
            }
        }

        try {
            if (! $app->make(NodeKits::class)->on('community')) {
                $mode = null;
            } else {
                $row = DB::table('instance_settings')->whereNull('deleted_at')->first();
                $raw = $row->node_scopes ?? null;
                $scopes = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);
                $saved = is_array($scopes) ? ($scopes['community']['mode'] ?? null) : null;
                $mode = in_array($saved, [self::REAL, self::SIMULATION], true) ? $saved : self::defaultMode();
                // Work row W-1023: the simulation shows only on a demo class box. A live box is a real community.
                if ($mode === self::SIMULATION && ! DemoBox::is()) {
                    $mode = self::REAL;
                }
            }
        } catch (\Throwable) {
            $mode = self::failed();
        }

        $app->instance(self::MEMO, ['mode' => $mode, 'at' => microtime(true)]);

        return $mode;
    }

    /**
     * The mode of a node that has not chosen one (W-0779, design S3.1). A fresh box holds no
     * simulated person, so it runs a real community and no simulation banner shows. A box that
     * holds simulated people keeps the simulation until the operator chooses. The simulation stays
     * a choice: set() saves it. One EXISTS read; it stops at the first simulated person.
     * A simulated person whose account was removed (deleted_at set) does not count: a box whose
     * simulated people were all removed is a real community again (wave V7).
     * A read that fails answers `simulation`, so a broken table never hides a person.
     * A live box (not a demo class box) answers `real` and reads nothing (W-1023).
     */
    public static function defaultMode(): string
    {
        // Work row W-1023: a live box never defaults to the simulation.
        if (! DemoBox::is()) {
            return self::REAL;
        }
        try {
            $simulated = DB::table('users')->whereRaw("email LIKE '%.invalid'")->whereNull('deleted_at')->exists();
        } catch (\Throwable) {
            return self::failed();
        }

        return $simulated ? self::SIMULATION : self::REAL;
    }

    /**
     * The answer when a read fails. On a demo class box it is `simulation`, so a broken settings
     * table never hides a person. A live box shows no simulation (W-1023): it answers `real`.
     */
    private static function failed(): string
    {
        try {
            return DemoBox::is() ? self::SIMULATION : self::REAL;
        } catch (\Throwable) {
            return self::REAL;
        }
    }

    /** True when civic reads keep real people only. */
    public static function realOnly(): bool
    {
        return self::current() === self::REAL;
    }

    /** True when the node shows the generated world, so civic pages carry the simulation banner. */
    public static function simulated(): bool
    {
        return self::current() === self::SIMULATION;
    }

    /** Drops the remembered mode, so the next read sees a change made in this request. */
    public static function flush(): void
    {
        app()->forgetInstance(self::MEMO);
    }

    /**
     * Keeps only the rows of real people, when the node runs a real community.
     * `$column` is the column of the query that holds a person's id.
     * Works for a query builder and for an Eloquent builder. Returns the same query.
     *
     * @template T
     *
     * @param  T  $query
     * @return T
     */
    public static function people($query, string $column = 'user_id')
    {
        if (self::realOnly()) {
            $query->whereIn($column, RealPeople::query()->select('id'));
        }

        return $query;
    }

    /**
     * The same rule for a query that already joins the users table.
     * `$alias` is the name the users table has in that query.
     *
     * @template T
     *
     * @param  T  $query
     * @return T
     */
    public static function joinedUsers($query, string $alias = 'users')
    {
        if (self::realOnly()) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias) !== 1) {
                throw new InvalidArgumentException(__('The users alias must be a plain name.'));
            }
            $query->whereRaw($alias.'.'.RealPeople::PREDICATE);
        }

        return $query;
    }

    /** Is this request path a civic page? */
    public static function civicPath(string $path): bool
    {
        $first = strtok(trim($path, '/'), '/');

        return $first !== false && in_array($first, self::CIVIC_PATHS, true);
    }

    /**
     * What every page receives: the mode, whether the kit is on, and whether this page must
     * show the simulation banner.
     *
     * @return array{on: bool, mode: string|null, simulated: bool, banner: bool}
     */
    public static function shared(string $path): array
    {
        $mode = self::current();

        return [
            'on' => $mode !== null,
            'mode' => $mode,
            'simulated' => $mode === self::SIMULATION,
            'banner' => $mode === self::SIMULATION && self::civicPath($path),
        ];
    }

    /**
     * Saves the mode on the node profile. The kits that are on and every scope text stay as they are.
     * Refuses when the Community kit is off, because the mode belongs to that kit.
     *
     * @return array{on: bool, mode: string|null, simulated: bool, banner: bool}
     */
    public static function set(string $mode, ?string $actorId = null): array
    {
        if (! in_array($mode, NodeProfileService::COMMUNITY_MODES, true)) {
            throw new InvalidArgumentException(__('Community mode must be simulation or real.'));
        }

        $kits = app(NodeKits::class);
        $kits->forget();
        if (! $kits->on('community')) {
            throw new InvalidArgumentException(__('Switch the Community kit on first.'));
        }
        // Work row W-1023: the simulation is a choice of a demo class box only.
        if ($mode === self::SIMULATION && ! DemoBox::is()) {
            throw new InvalidArgumentException(__('This box is a live box. The simulation runs only on a demo box.'));
        }

        $profile = app(NodeProfileService::class);
        // A node with no saved profile runs every kit. Saving the mode saves that same list.
        $hosted = $kits->state()['hosted'];
        $scopes = $profile->read()['scopes'];
        $scopes['community'] = ['scope' => (string) ($scopes['community']['scope'] ?? ''), 'mode' => $mode];
        $profile->save($hosted, $scopes, $actorId);

        $kits->forget();
        self::flush();

        return self::shared('/');
    }
}
