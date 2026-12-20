<?php

namespace App\Services\Node;

use App\Models\InstanceSettings;
use App\Services\Satellite\NodeKind;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0559, W-0772, W-0773 - the personal first run of a new node: stage S1 of the setup flow
 * (docs/architecture/FRESH_NODE_SETUP_FLOW.md).
 *
 * Four pages, in order:
 *   language  S1.1  the language of the person (P1)
 *   kind      S1.2  full box or satellite, set once, with one line of the hardware check
 *   account   S1.3  the owner account and the box name, on one page
 *   finish    S1.4  'Your box is ready.' Setup ends and the browser opens /workspace.
 * Every node starts with every part: a full box gets every kit at the kind page. A satellite
 * keeps the kits NodeKind gives it.
 *
 * The record is instance_settings.first_run. The node owner is instance_settings.first_run_owner_id.
 * Keys of first_run: language, kind_at, purpose_at, community_tools, main_box_url, profile_at,
 * finished_at. A box that finished setup is never sent here.
 */
class FirstRun
{
    /** The setup_mode value of a box on the personal path. */
    public const MODE = 'personal';

    /** The pages of the first run, in order. */
    public const STEPS = ['language', 'kind', 'account', 'finish'];

    /** The step id of the setup flow for each page. */
    public const STEP_IDS = ['language' => 'S1.1', 'kind' => 'S1.2', 'account' => 'S1.3', 'finish' => 'S1.4'];

    /** The S3.4 answer on a satellite or a light install: community tools come from a linked box. */
    public const COMMUNITY_LINKED = 'linked';

    public function __construct(
        private readonly NodeProfileService $profile,
        private readonly NodeKits $kits,
    ) {}

    /** True when this box has the columns the first run writes. */
    public static function available(): bool
    {
        try {
            return Schema::hasTable('instance_settings') && Schema::hasColumn('instance_settings', 'first_run');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Where /setup sends this box, or null when the first run has nothing to ask.
     * A box on the personal path comes here. So does a box that has not chosen its kind yet.
     * A box that chose the community wizard before this order (setup_mode null with an answer) does not.
     */
    public static function entry(InstanceSettings $settings): ?string
    {
        if ($settings->isSetupComplete() || ! self::available()) {
            return null;
        }
        if ($settings->setup_mode === self::MODE) {
            return '/setup/personal';
        }
        $run = (array) $settings->first_run;
        if ($settings->setup_mode === null && empty($run['kind_at']) && empty($run['purpose_at'])) {
            return '/setup/personal';
        }

        return null;
    }

    /** True while the first run can still be answered: the community wizard has not started. */
    public static function open(InstanceSettings $settings): bool
    {
        return ! $settings->isSetupComplete() && in_array($settings->setup_mode, [null, self::MODE], true);
    }

    /**
     * True while the community wizard runs on this box: setup is not complete and the box left the
     * first run. The saves of the first run refuse then. Reads the row; never writes one.
     */
    public static function wizardRunning(): bool
    {
        if (! self::available()) {
            return false;
        }
        $settings = self::peek();

        return $settings !== null && ! $settings->isSetupComplete() && ! self::open($settings);
    }

    /** True when any account exists. One existence check; it reads no rows. */
    public static function anyAccount(): bool
    {
        try {
            return \App\Models\User::query()->exists();
        } catch (\Throwable) {
            return true; // a box whose accounts cannot be read is treated as taken
        }
    }

    /** True for the first visitor: the first run is open and no account exists yet. */
    public static function firstVisitor(): bool
    {
        if (! self::available() || self::anyAccount()) {
            return false;
        }
        $settings = self::peek();

        // No settings row yet is a fresh box: the first run is open.
        return $settings === null || self::open($settings);
    }

    /** The settings row when it exists. Unlike InstanceSettings::current() it never writes a row. */
    public static function peek(): ?InstanceSettings
    {
        try {
            return InstanceSettings::query()->first();
        } catch (\Throwable) {
            return null;
        }
    }

    /** The first-run record of the box. */
    public static function record(InstanceSettings $settings): array
    {
        return (array) $settings->first_run;
    }

    /** True when the box has a name a person gave it. */
    public static function named(InstanceSettings $settings): bool
    {
        $name = trim((string) $settings->instance_name);

        return $name !== '' && $name !== 'Unnamed Instance';
    }

    /** The page this box is on now. */
    public function step(InstanceSettings $settings): string
    {
        $run = self::record($settings);
        if (empty($run['language']) && $settings->first_run_owner_id === null) {
            return 'language';
        }
        if (empty($run['kind_at'])) {
            return 'kind';
        }
        if ($settings->first_run_owner_id === null || empty($run['profile_at']) || ! self::named($settings)) {
            return 'account';
        }

        return 'finish';
    }

    /** May this page be opened now? A page ahead of the current step is refused. */
    public function reachable(string $step, InstanceSettings $settings): bool
    {
        if (! in_array($step, self::STEPS, true)) {
            return false;
        }

        return array_search($step, self::STEPS, true) <= array_search($this->step($settings), self::STEPS, true);
    }

    /**
     * Saves the answer of the kind page. Safe to call twice: a second call changes nothing.
     *   - full box: every kit on, written through the node profile only when the stored list differs;
     *   - satellite: the kits stay as NodeKind set them;
     *   - setup_mode becomes 'personal' only when it is empty;
     *   - purpose_at and kind_at are written only when empty.
     */
    public function choose(string $kind, ?string $actorId = null): InstanceSettings
    {
        if ($kind !== NodeKind::SATELLITE) {
            $current = $this->profile->read();
            if ($current['hosted'] !== NodeProfileService::KITS) {
                $this->profile->save(NodeProfileService::KITS, $current['scopes'], $actorId);
            }
        }
        $this->kits->forget();

        $settings = InstanceSettings::current();
        $run = self::record($settings);
        $stamp = now()->toIso8601String();
        $changed = false;
        foreach (['purpose_at', 'kind_at'] as $key) {
            if (empty($run[$key])) {
                $run[$key] = $stamp;
                $changed = true;
            }
        }
        if ($changed) {
            $settings->first_run = $run;
        }
        if ($settings->setup_mode === null) {
            $settings->setup_mode = self::MODE;
            $changed = true;
        }
        if ($changed) {
            $settings->save();
        }

        return $settings;
    }

    /** Writes keys of the first-run record. A key that already holds the value is not written again. */
    public function remember(array $values): InstanceSettings
    {
        $settings = InstanceSettings::current();
        $run = self::record($settings);
        $changed = false;
        foreach ($values as $key => $value) {
            if (! array_key_exists($key, $run) || $run[$key] !== $value) {
                $run[$key] = $value;
                $changed = true;
            }
        }
        if ($changed) {
            $settings->first_run = $run;
            $settings->save();
        }

        return $settings;
    }

    /**
     * Writes the node owner once. Only the request that finds the field empty wins.
     * A second request gets false and must not keep its account.
     */
    public function claimOwner(string $userId): bool
    {
        $won = DB::table('instance_settings')
            ->whereNull('deleted_at')
            ->whereNull('first_run_owner_id')
            ->update(['first_run_owner_id' => $userId]) === 1;

        // Work row W-1069: first start verifies the first owner of a box as a recorded act
        // (F-IND-030). A fresh box has no other person to ask. A verification only removes the
        // wait for the confirmation of a home. It runs after the owner is committed, and a fault
        // there never undoes the owner: the owner can file the act again on the People page.
        if ($won) {
            DB::afterCommit(fn () => rescue(fn () => app(\App\Services\Residency\ResidentVerification::class)->firstOwner($userId)));
        }

        return $won;
    }

    /** Records that the box half of the account page is done. Written once. */
    public function profileDone(InstanceSettings $settings): void
    {
        $run = self::record($settings);
        if (empty($run['profile_at'])) {
            $run['profile_at'] = now()->toIso8601String();
            $settings->first_run = $run;
        }
        $settings->save();
    }

    /** Ends the first run: setup is complete from this moment. */
    public function finish(InstanceSettings $settings): InstanceSettings
    {
        $run = self::record($settings);
        $run['finished_at'] = now()->toIso8601String();
        $settings->first_run = $run;

        $notes = (array) ($settings->setup_completion_notes ?? []);
        $notes['first_run'] = ['path' => self::MODE, 'kits' => $this->profile->read()['hosted']];
        $settings->setup_completion_notes = $notes;
        $settings->setup_completed_at = now();
        $settings->save();
        $this->kits->forget();
        // W-1043: the box shows the organizations its template carries from the first start.
        app(TemplateOrganizations::class)->ensureQuietly();

        return $settings;
    }
}
