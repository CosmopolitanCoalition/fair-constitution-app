<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class InstanceSettings extends Model
{
    // HasUuids is LOAD-BEARING, not decorative: the id column has a gen_random_uuid() DB DEFAULT, so a
    // create() WITHOUT this trait inserts a row whose generated id Eloquent never reads back — the
    // in-memory model keeps id=NULL and every follow-up save() becomes `UPDATE … WHERE id IS NULL`,
    // which silently matches 0 rows. That is exactly how a first-boot federation:init came up
    // "enabled but unminted" (the writes vanished). HasUuids assigns the id BEFORE insert, so the
    // mint()/setEnabled() saves land. (150/164 models carry it; this one was an outlier.)
    use HasUuids;
    use SoftDeletes;

    protected $table = 'instance_settings';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'instance_name',
        'cosmic_address_id',
        'map_mode',
        'time_mode',
        'time_scale_seconds_per_year',
        'setup_step_completed',
        'setup_completed_at',
        'community_setup_completed_at',   // W-0774 — the community part of setup is done (the personal part sets setup_completed_at)
        'setup_completion_notes',
        'pending_constitutional_defaults',
        'map_accepted_at',                // P.6 — operator confirmed map data
        'institution_scale_mode',         // 2026-08-08 — 'eager' | 'population' | 'manual' (the three activation modes)
        'simulate_at_scale',              // 2026-08-08 — dev-only (game_mode sandbox): sim populates after the eager build
        'sim_sample_pct',                 // 2026-09-19 — the simulation dial, chosen at the Step 4 lock (App\Support\SimDial)
        'sim_roster_floor',               // 2026-09-19 — mint the shortfall where the dial leaves a place uncontestable
        'apportionment_completed_at',
        'apportionment_log',
        'setup_districts_confirmed_at',
        'setup_mode',                     // Phase 1 (roles campaign) — 'solo' | 'join' fork
        'game_mode',                      // Setup v2 — 'production' | 'sandbox' world property (dev toolbox gate)
        'instance_class',                 // Phase O — 'production' | 'scale_demo'. A DIFFERENT AXIS from game_mode:
                                          // game_mode asks "is the dev toolbox legitimate here?", instance_class asks
                                          // "is this world a government or an illustration?". Never merge them.
        // Phase F — federation identity (federation:init mints these).
        'server_id',
        'public_key',
        'private_key_encrypted',
        'signing_key_generated_at',
        'federation_enabled',
        // Phase G — read-only mirror mode (G1).
        'mirror_of_server_id',
        'mirror_adopted_at',
        // Wave 3 — demo-mesh time coordination. NULL time_coordinator = this node
        // coordinates (the authoritative_server_id idiom); skew tolerance is the §4
        // escape hatch. See DemoMeshTimeCoordinator + DEMO_MESH_TIME_COORDINATION.md.
        'time_coordinator_server_id',
        'demo_time_skew_tolerated',
        // Phase G — G-ID attestation authority (ships dark).
        'attestation_authority_enabled',
        // Phase G — co-member cluster home.
        'home_cluster_id',
        // Phase G (G3c) — geodata posture chosen at adoption (already_have|pull_from_origin|skip).
        'geodata_posture',
        // Phase G (G-VER) — the three version axes.
        'constitutional_version',
        'app_release',
        'version_pinned_at',
        // Operator Operations console (Phase 2) — instant-tier knob overrides (overlaid onto config at boot).
        'infra_overrides',
        'hosted_node_types',              // W-0490 — node kits this box runs
        'node_scopes',                    // W-0490 — free-form scope per kit
        'first_run',                      // W-0559 — answers of the personal first run
        'first_run_owner_id',             // W-0559 — the node owner, written once by the first account
        'community_demo_on',              // W-0828 - the display-only community demo (App\Support\DemoDisplayMode)
    ];

    protected $casts = [
        'setup_step_completed' => 'integer',
        'time_scale_seconds_per_year' => 'integer',
        'setup_completed_at' => 'datetime',
        'community_setup_completed_at' => 'datetime',
        'setup_completion_notes' => 'array',
        'pending_constitutional_defaults' => 'array',
        'map_accepted_at' => 'datetime',
        'simulate_at_scale' => 'boolean',
        'sim_sample_pct' => 'float',
        'sim_roster_floor' => 'boolean',
        'apportionment_completed_at' => 'datetime',
        'setup_districts_confirmed_at' => 'datetime',
        'signing_key_generated_at' => 'datetime',
        'federation_enabled' => 'boolean',
        'mirror_adopted_at' => 'datetime',
        'attestation_authority_enabled' => 'boolean',
        'version_pinned_at' => 'datetime',
        'infra_overrides' => 'array',
        'hosted_node_types' => 'array',
        'node_scopes' => 'array',
        'first_run' => 'array',
        'demo_time_skew_tolerated' => 'boolean',
        'community_demo_on' => 'boolean',
    ];

    /**
     * The private key is encrypted at rest and must never serialize into an
     * Inertia prop, an export bundle, or a log line.
     */
    protected $hidden = [
        'private_key_encrypted',
    ];

    public function cosmicAddress(): BelongsTo
    {
        return $this->belongsTo(CosmicAddress::class, 'cosmic_address_id');
    }

    /**
     * Singleton accessor — first-or-create the one instance_settings row. A partial unique index
     * (on deleted_at IS NULL) enforces the singleton at the DB level, so there is never more than
     * one live row. The HasUuids trait above is what makes the create() branch persist correctly
     * on first boot — see the class-level note.
     */
    public static function current(): self
    {
        return static::firstOrCreate([], [
            'instance_name' => 'Unnamed Instance',
            'map_mode' => 'physical_earth',
            'time_mode' => 'real',
            'setup_step_completed' => 0,
        ]);
    }

    public function isSetupComplete(): bool
    {
        return $this->setup_completed_at !== null;
    }

    /** True when the community part of setup is done (W-0774). The personal part is isSetupComplete(). */
    public function isCommunitySetupComplete(): bool
    {
        return $this->community_setup_completed_at !== null;
    }

    /**
     * Phase G — is this instance a read-only mirror of a host? A mirror is
     * authoritative for nothing; the ConstitutionalEngine write-guard (G2)
     * refuses every constitutional write while this is true.
     */
    public function isMirror(): bool
    {
        return $this->mirror_of_server_id !== null;
    }

    /**
     * G-VER — the constitutional_version this instance operates under: the AGREED
     * (pinned) value, or the DERIVED hardened-compute hash when none is pinned yet
     * (genesis / a fresh instance). The derived value is what the code actually is.
     */
    public function constitutionalVersion(): string
    {
        return $this->constitutional_version
            ?: app(\App\Services\ConstitutionalVersionService::class)->derive();
    }

    /** Pin the agreed constitutional_version (defaults to the derived current code). */
    public function pinConstitutionalVersion(?string $version = null): void
    {
        $this->constitutional_version = $version ?? app(\App\Services\ConstitutionalVersionService::class)->derive();
        $this->version_pinned_at = now();
        $this->save();
    }
}
