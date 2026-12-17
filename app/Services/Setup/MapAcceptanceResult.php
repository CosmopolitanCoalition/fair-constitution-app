<?php

namespace App\Services\Setup;

use App\Models\AutoscaleRun;

/**
 * The outcome of one acceptance attempt. Each door renders it in its own
 * shape (a JSON response, console lines, or an import summary), but the
 * decision and every state change already happened in the service.
 */
final class MapAcceptanceResult
{
    public const MISSING_INSTANCE = 'missing_instance';
    public const WORLD_BUILD_INCOMPLETE = 'world_build_incomplete';
    public const REQUIRES_ACKNOWLEDGMENT = 'requires_acknowledgment';
    public const ALREADY_LIVE = 'already_live';
    public const RESUMED = 'resumed';
    public const ALREADY_ACCEPTED = 'already_accepted';
    public const ACCEPTED = 'accepted';

    /**
     * @param  string                $outcome  one of the class constants
     * @param  array<string,mixed>   $payload  outcome-specific detail (open_flags, progress, timestamps, mode)
     * @param  ?AutoscaleRun         $run      the run created or resumed, when one was
     * @param  bool                  $kickPump true when the caller must kick the autoscale pump
     */
    public function __construct(
        public readonly string $outcome,
        public readonly array $payload = [],
        public readonly ?AutoscaleRun $run = null,
        public readonly bool $kickPump = false,
    ) {}

    /**
     * The outcomes that leave the map accepted on this box. ACCEPTED stamps it now. The other
     * three are answered only when the stamp exists already (MapAcceptanceService::accept, the
     * branch on map_accepted_at): nothing more to do, a build that runs, or a halted build that
     * goes on. A caller that asks "is the map accepted now" reads this list.
     */
    public const MAP_IS_ACCEPTED = [self::ACCEPTED, self::ALREADY_ACCEPTED, self::ALREADY_LIVE, self::RESUMED];

    /** True when the map is accepted on this box after the attempt, by this attempt or an earlier one. */
    public function mapIsAccepted(): bool
    {
        return in_array($this->outcome, self::MAP_IS_ACCEPTED, true);
    }

    /** True when acceptance was recorded (a fresh stamp or a re-hook run start). */
    public function accepted(): bool
    {
        return $this->outcome === self::ACCEPTED;
    }
}
