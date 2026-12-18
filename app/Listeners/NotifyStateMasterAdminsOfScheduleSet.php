<?php

namespace App\Listeners;

use App\Models\User;
use App\Modules\Inbox\Services\InboxService;
use App\Events\ElectionScheduleSet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Notifies the State Master Administrator(s) of the affected state that a new
 * election schedule has been published and requires their confirmation.
 *
 * Only State Master Administrators receive this prompt (per business rules);
 * regular state admins are not notified.
 */
class NotifyStateMasterAdminsOfScheduleSet
{
    public function handle(ElectionScheduleSet $event): void
    {
        $schedule = DB::table('election_schedules as s')
            ->join('elections as e', 'e.id', '=', 's.election_id')
            ->leftJoin('states as st', 'st.id', '=', 's.state_id')
            ->where('s.id', $event->scheduleId)
            ->first([
                's.id', 's.title', 's.state_id', 's.starts_at',
                'e.name as election_name', 'st.name as state_name',
            ]);

        if (! $schedule) {
            return;
        }

        $recipients = User::query()
            ->where('role_type', 'state_master_admin')
            ->where('status', 'active')
            ->whereNotNull('tenant_id')
            ->when($event->stateId !== null, fn ($q) => $q->where('state_id', $event->stateId))
            ->get();

        $stateLabel = $schedule->state_name ?: 'your state';
        $title = 'New election schedule for '.$stateLabel;
        $body = sprintf(
            '%s (%s) has been published. Confirm this schedule to verify the election for %s.',
            $schedule->election_name ?? $schedule->title,
            $schedule->title,
            $stateLabel
        );

        foreach ($recipients as $recipient) {
            try {
                app(InboxService::class)->notify($recipient, $title, $body, [
                    'type' => 'election_schedule_set',
                    'election_schedule_id' => $event->scheduleId,
                    'state_id' => $event->stateId,
                    'requires_confirmation' => true,
                ], 'high');
            } catch (\Throwable $e) {
                Log::warning('Failed to deliver election schedule prompt.', [
                    'recipient_id' => $recipient->id,
                    'schedule_id' => $event->scheduleId,
                    'exception' => $e->getMessage(),
                ]);
            }
        }
    }
}
