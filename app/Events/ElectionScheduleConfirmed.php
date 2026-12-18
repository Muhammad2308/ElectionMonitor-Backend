<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Fired when a State Master Administrator confirms (verifies) a schedule
 * that was published by the platform. Platform administrators are notified
 * of the confirmation.
 */
class ElectionScheduleConfirmed
{
    use Dispatchable;

    public function __construct(
        public readonly int $scheduleId,
        public readonly ?int $stateId,
        public readonly ?int $tenantId,
        public readonly int $confirmedBy,
    ) {}
}
