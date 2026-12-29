<?php

namespace App\Modules\Authentication\Support;

/**
 * Request-scoped record of the state the current user is operating as.
 *
 * Resolved by ResolveActiveState from the `X-Active-State` header, falling back
 * to the user's default state grant. Mirrors the TenantContext pattern so
 * controllers can read it without threading it through every call.
 */
class ActiveState
{
    private static ?int $stateId = null;

    public static function set(?int $stateId): void
    {
        self::$stateId = $stateId;
    }

    public static function id(): ?int
    {
        return self::$stateId;
    }

    public static function clear(): void
    {
        self::$stateId = null;
    }
}
