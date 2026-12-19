<?php

namespace App\Services\Flows;

/**
 * Lane GF7: the hosts of the flows, by id (FlowHost has the contract). A flow file names one
 * ("host": "<id>"); a flow that names none gets the plain host.
 */
final class FlowHosts
{
    /** @var array<string, class-string<FlowHost>> */
    public const MAP = [
        'first-start' => \App\Services\FirstStart\FirstStartHost::class,
    ];

    public static function known(mixed $id): bool
    {
        return is_string($id) && isset(self::MAP[$id]);
    }

    public static function of(array $def): FlowHost
    {
        $id = $def['host'] ?? null;

        return app(is_string($id) && isset(self::MAP[$id]) ? self::MAP[$id] : FlowHost::class);
    }
}
