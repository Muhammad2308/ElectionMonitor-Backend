<?php

namespace App\Listeners;

use App\Models\User;
use App\Events\ElectionScheduleConfirmed;
use App\Notifications\ElectionScheduleConfirmedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Informs platform (Super Admin) accounts that a State Master Administrator
 * has confirmed a published election schedule. Delivery uses the database
 * notification channel because platform accounts have no tenant inbox.
 */
class NotifySuperAdminsOfScheduleConfirmation
{
    public function handle(ElectionScheduleConfirmed $event): void
    {
        $schedule = DB::table('election_schedules as s')
            ->join('elections as e', 'e.id', '=', 's.election_id')
            ->leftJoin('states as st', 'st.id', '=', 's.state_id')
            ->where('s.id', $event->scheduleId)
            ->first([
                's.id', 's.title', 's.state_id',
                'e.name as election_name', 'st.name as state_name',
            ]);

        $confirmer = User::query()->find($event->confirmedBy, ['id', 'name', 'role_type']);

        $superAdmins = User::query()
            ->where('role_type', 'cybernet_superadmin')
            ->where('status', 'active')
            ->get();

        if ($superAdmins->isEmpty()) {
            return;
        }

        $stateLabel = $schedule->state_name ?? 'the state';
        $payload = [
            'type' => 'election_schedule_confirmed',
            'election_schedule_id' => $event->scheduleId,
            'state_id' => $event->stateId,
            'state_name' => $schedule->state_name ?? null,
            'election_name' => $schedule->election_name ?? null,
            'title' => $schedule->title ?? null,
            'confirmed_by_name' => $confirmer->name ?? 'A State Master Administrator',
            'confirmed_at' => now()->toIso8601String(),
        ];

        $message = sprintf(
            '%s confirmed the %s election schedule for %s.',
            $confirmer->name ?? 'A State Master Administrator',
            $schedule->election_name ?? ($schedule->title ?? 'election'),
            $stateLabel
        );

        try {
            Notification::send($superAdmins, new ElectionScheduleConfirmedNotification($payload + ['message' => $message]));
        } catch (\Throwable $e) {
            Log::warning('Failed to deliver schedule confirmation notice to super admins.', [
                'schedule_id' => $event->scheduleId,
                'exception' => $e->getMessage(),
            ]);
        }
    }
}
