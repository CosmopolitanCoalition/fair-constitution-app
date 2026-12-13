<?php

namespace App\Services\Node;

use App\Models\InstanceSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0559 - the personal first run of a new node.
 *
 * A person who installs their own box answers one question first: what is this box for.
 * The answer sets the kits (NodeProfileService) and picks the path:
 *   - no community hosted here: the personal path. Owner account, name, time zone, language,
 *     finish. No map, district or simulation step runs.
 *   - a community hosted here: the box goes on to the community setup wizard.
 *
 * The record is instance_settings.first_run. The node owner is instance_settings.first_run_owner_id.
 * A box that finished setup is never sent here.
 */
class FirstRun
{
    /** The setup_mode value of a box on the personal path. */
    public const MODE = 'personal';

    /** The kits the first question can switch on besides Individual and Community. */
    public const USES = ['household', 'organization'];

    /** The pages of the first run, in order. */
    public const STEPS = ['purpose', 'check', 'owner', 'profile', 'finish'];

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
     * A box that never answered the first question, or that chose the personal path, comes here.
     */
    public static function entry(InstanceSettings $settings): ?string
    {
        if ($settings->isSetupComplete() || ! self::available()) {
            return null;
        }
        if ($settings->setup_mode === self::MODE) {
            return '/setup/personal';
        }
        if ($settings->setup_mode === null && ! is_array($settings->first_run)) {
            return '/setup/personal';
        }

        return null;
    }

    /** True while the first question can still be answered: the community wizard has not started. */
    public static function open(InstanceSettings $settings): bool
    {
        return ! $settings->isSetupComplete() && in_array($settings->setup_mode, [null, self::MODE], true);
    }

    /** The saved answer to the first question. */
    public function choice(InstanceSettings $settings): array
    {
        $run = (array) $settings->first_run;

        return [
            'answered' => ! empty($run['purpose_at']),
            'uses' => array_values(array_intersect(self::USES, (array) ($run['uses'] ?? []))),
            'community' => (bool) ($run['community'] ?? false),
        ];
    }

    /** The page this box is on now. */
    public function step(InstanceSettings $settings): string
    {
        $run = (array) $settings->first_run;
        if (empty($run['purpose_at'])) {
            return 'purpose';
        }
        // A box that hosts a community leaves for the community wizard after the check page.
        if (! empty($run['community']) || $settings->first_run_owner_id === null) {
            return 'check';
        }
        if (empty($run['profile_at'])) {
            return 'profile';
        }

        return 'finish';
    }

    /** May this page be opened now? A page ahead of the current step is refused. */
    public function reachable(string $step, InstanceSettings $settings): bool
    {
        if (! in_array($step, self::STEPS, true)) {
            return false;
        }
        $choice = $this->choice($settings);
        if ($step === 'owner') {
            // The owner page exists only until the owner account exists.
            return $choice['answered'] && ! $choice['community'] && $settings->first_run_owner_id === null;
        }

        return array_search($step, self::STEPS, true) <= array_search($this->step($settings), self::STEPS, true);
    }

    /**
     * Saves the answer to the first question and sets the kits.
     *
     * @param  list<string>  $uses  any of USES; an empty list means "just me"
     */
    public function choose(array $uses, bool $community, ?string $actorId = null): InstanceSettings
    {
        $uses = array_values(array_intersect(self::USES, $uses));
        $hosted = array_merge(['individual'], $uses, $community ? ['community'] : []);
        $this->profile->save($hosted, $this->profile->read()['scopes'], $actorId);
        $this->kits->forget();

        $settings = InstanceSettings::current();
        $run = (array) $settings->first_run;
        $run['uses'] = $uses;
        $run['community'] = $community;
        $run['purpose_at'] = now()->toIso8601String();
        $settings->first_run = $run;
        // Personal path, or back to "not chosen" so the community wizard asks its own first question.
        $settings->setup_mode = $community ? null : self::MODE;
        $settings->save();

        return $settings;
    }

    /**
     * Writes the node owner once. Only the request that finds the field empty wins.
     * A second request gets false and must not keep its account.
     */
    public function claimOwner(string $userId): bool
    {
        return DB::table('instance_settings')
            ->whereNull('deleted_at')
            ->whereNull('first_run_owner_id')
            ->update(['first_run_owner_id' => $userId]) === 1;
    }

    /** Records that the name, time zone and language step is done. */
    public function profileDone(InstanceSettings $settings): void
    {
        $run = (array) $settings->first_run;
        $run['profile_at'] = now()->toIso8601String();
        $settings->first_run = $run;
        $settings->save();
    }

    /** Ends the first run: setup is complete from this moment. */
    public function finish(InstanceSettings $settings): InstanceSettings
    {
        $run = (array) $settings->first_run;
        $run['finished_at'] = now()->toIso8601String();
        $settings->first_run = $run;

        $notes = (array) ($settings->setup_completion_notes ?? []);
        $notes['first_run'] = ['path' => self::MODE, 'kits' => $this->profile->read()['hosted']];
        $settings->setup_completion_notes = $notes;
        $settings->setup_completed_at = now();
        $settings->save();
        $this->kits->forget();

        return $settings;
    }
}
