<?php

namespace Modules\Cargo\Services\Mobile;

/** A bounded choice over already authorized, currently eligible ranked rows. */
final class MatchingTeam
{
    public const MAX_PER_ROLE = 64;

    public static function firstCompatible(array $agents, array $drivers): ?array
    {
        // Preserve the engine's Agent-first preference, but backtrack when
        // its first Agent cannot be paired with any eligible Driver.
        foreach ($agents as $agent) {
            foreach ($drivers as $driver) {
                if ((int) $agent['user'] !== (int) $driver['user']
                    && (int) $agent['grant'] !== (int) $driver['grant']
                    && $agent['vehicle'] !== $driver['vehicle']) {
                    return [$agent, $driver];
                }
            }
        }
        return null;
    }
}
