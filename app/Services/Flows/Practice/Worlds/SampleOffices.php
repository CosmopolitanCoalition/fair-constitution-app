<?php

namespace App\Services\Flows\Practice\Worlds;

use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Education\TrainingGateService;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\RoleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane GF3-A: what the sample worlds of the civic practice flows share. Every write here happens
 * inside a rehearsal (one transaction that always rolls back) and is refused outside one.
 *
 * A sample office is a real row: the sample seat is in legislature_members or judicial_seats, so the
 * roles of the person practising derive from it the way a real seat's do, and every gate of the
 * engine reads it. No gate is switched off for practice.
 *
 * THE SAMPLE TRAINING. A role's first act asks for the role's training (TrainingGateService reads
 * accepted F-EDU-001 entries of the audit chain). A sample office holder is a trained one: when the
 * training of the form's track is live on this box and the person has none, the world writes the
 * sample completion entry, inside the rolled-back transaction. It is gone with the rest. The gate
 * runs unchanged and reads it. A real act of the same person still asks for the real training.
 */
final class SampleOffices
{
    public static function assertRehearsal(): void
    {
        if (! Rehearsal::open()) {
            throw new \LogicException('A sample world is built only inside a rehearsal.');
        }
    }

    /** A sample place. The slug is unique for the request; the row is gone when it ends. */
    public static function place(string $name): string
    {
        self::assertRehearsal();
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $id, 'name' => $name, 'slug' => 'sample-'.Str::lower(Str::random(16)),
            'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** The sample training of the track that gates $formId, for a sample office holder. */
    public static function trained(?User $user, string $formId): void
    {
        self::assertRehearsal();
        if ($user === null) {
            return;
        }
        $gate = app(TrainingGateService::class);
        $track = $gate->trackFor($formId);
        if ($track === null || ! $gate->hasLiveTraining($track) || $gate->hasCompleted($user, $track)) {
            return;
        }
        app(AuditService::class)->append(
            module: 'education',
            event: 'education.training_completed',
            payload: ['track_key' => $track, 'practice' => true, 'note' => 'Sample training of a practice run. It is rolled back with the run.'],
            ref: 'F-EDU-001',
            actorId: (string) $user->getKey(),
        );
    }

    /** Drops the cached roles of a person: the sample office was just made, or just rolled back. */
    public static function forget(?User $user): void
    {
        if ($user === null) {
            return;
        }
        $id = (string) $user->getKey();
        app(RoleService::class)->flushUser($id);
        $roles = app(ResolvesRoles::class);
        if (! $roles instanceof RoleService && method_exists($roles, 'flushUser')) {
            $roles->flushUser($id);
        }
    }
}
