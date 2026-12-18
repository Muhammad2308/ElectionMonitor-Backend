<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Fired when a platform (Super Admin) publishes an election schedule.
 *
 * State Master Administrators are expected to confirm the schedule; the
 * confirmation acts as their verification of the state election.
 */
class ElectionScheduleSet
{
    use Dispatchable;

    public function __construct(
        public readonly int $scheduleId,
        public readonly ?int $stateId,
        public readonly int $setBy,
    ) {}
}
