<?php

namespace App\Services\Setup;

use App\Models\User;
use App\Services\Node\SelfAddress;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Setup flow wave V1 (W-0774, design step R9): the probes of the steps that have no handler.
 *
 * A probe reads the real state of a step: 'done', 'running', 'not_started', or null when it
 * cannot tell (the stored row then decides). The probe of the handler comes first
 * (App\Services\Setup\Steps\StepPage::probe); these probes answer only when the handler has none
 * or no handler exists. Each probe is one cheap, bounded read: an exists query or one row. Each
 * guards its table and column and never throws.
 *
 * One instance reads the settings row once. Make a new instance per request.
 */
class StepProbes
{
    /** The step ids these probes answer. */
    public const STEPS = ['S0.0', 'S0.1', 'S0.2', 'S1.1', 'S1.2', 'S1.3', 'S1.4', 'S2.1', 'S4.1', 'S5.1'];

    private ?array $settings = null;

    private bool $settingsRead = false;

    /** The probe answer for one step, or null when no probe exists or it cannot tell. */
    public function probe(string $stepId, ?User $user): ?string
    {
        if (! in_array($stepId, self::STEPS, true)) {
            return null;
        }

        return rescue(fn () => match ($stepId) {
            // The box answers this request, so the install and the first start are done.
            'S0.0', 'S0.1', 'S0.2' => 'done',
            'S1.1' => $this->language($user),
            'S1.2' => $this->kind(),
            'S1.3' => $this->account($user),
            'S1.4' => $this->setupComplete() ? 'done' : 'not_started',
            'S2.1' => $this->household($user),
            'S4.1' => $this->communityData(),
            'S5.1' => SelfAddress::saved() !== null ? 'done' : 'not_started',
            default => null,
        }, null, false);
    }

    /** S1.1: the person has a language. */
    private function language(?User $user): ?string
    {
        if ($user === null || ! Schema::hasColumn('users', 'locale')) {
            return null;
        }

        return trim((string) $user->getAttribute('locale')) !== '' ? 'done' : 'not_started';
    }

    /** S1.2: the first run holds the box kind, or the box finished setup the old way. */
    private function kind(): ?string
    {
        $row = $this->settings();
        if ($row === null) {
            return 'not_started';
        }
        $run = $row['first_run'] ?? null;
        if (is_string($run)) {
            $run = json_decode($run, true);
        }
        if (is_array($run) && (! empty($run['kind_at']) || ! empty($run['purpose_at']))) {
            return 'done';
        }

        return ! empty($row['setup_completed_at']) ? 'done' : 'not_started';
    }

    /** S1.3: the owner account exists (the box half), and the person has an account (the person half). */
    private function account(?User $user): string
    {
        if ($user !== null) {
            return 'done';
        }
        $row = $this->settings();
        if ($row !== null && ! empty($row['first_run_owner_id'])) {
            return 'done';
        }

        return Schema::hasTable('users') && DB::table('users')->exists() ? 'done' : 'not_started';
    }

    /** S2.1: the person is an active member of a household. */
    private function household(?User $user): ?string
    {
        if ($user === null || ! Schema::hasTable('household_members')) {
            return null;
        }
        $exists = DB::table('household_members')
            ->where('user_id', (string) $user->id)
            ->where('status', 'active')
            ->exists();

        return $exists ? 'done' : 'not_started';
    }

    /** S4.1: the community data holds at least one place. */
    private function communityData(): ?string
    {
        if (! Schema::hasTable('jurisdictions')) {
            return null;
        }

        return DB::table('jurisdictions')->exists() ? 'done' : 'not_started';
    }

    private function setupComplete(): bool
    {
        return ! empty($this->settings()['setup_completed_at'] ?? null);
    }

    /** The settings row: only the columns the probes read, the columns that exist. */
    private function settings(): ?array
    {
        if ($this->settingsRead) {
            return $this->settings;
        }
        $this->settingsRead = true;
        if (! Schema::hasTable('instance_settings')) {
            return null;
        }
        $columns = array_values(array_filter(
            ['setup_completed_at', 'first_run', 'first_run_owner_id'],
            fn (string $c) => Schema::hasColumn('instance_settings', $c),
        ));
        if ($columns === []) {
            return null;
        }
        $query = DB::table('instance_settings')->select($columns);
        if (Schema::hasColumn('instance_settings', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }
        $row = $query->first();
        $this->settings = $row === null ? null : (array) $row;

        return $this->settings;
    }
}
