<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Backfill the "election set — confirm" inbox prompt for election schedules
 * that were published before the ElectionScheduleSet event was introduced.
 *
 * Only schedules that are still open (scheduled/active) and not yet verified
 * for the recipient's tenant receive a prompt, and duplicates are skipped.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('user_notifications')) {
            return;
        }

        $schedules = DB::table('election_schedules as s')
            ->join('elections as e', 'e.id', '=', 's.election_id')
            ->leftJoin('states as st', 'st.id', '=', 's.state_id')
            ->whereIn('s.status', ['scheduled', 'active'])
            ->whereNotNull('s.state_id')
            ->get([
                's.id', 's.state_id', 's.title',
                'e.name as election_name', 'st.name as state_name',
            ]);

        foreach ($schedules as $schedule) {
            $recipients = DB::table('users')
                ->where('role_type', 'state_master_admin')
                ->where('status', 'active')
                ->whereNotNull('tenant_id')
                ->where('state_id', $schedule->state_id)
                ->get(['id', 'tenant_id']);

            if ($recipients->isEmpty()) {
                continue;
            }

            $stateLabel = $schedule->state_name ?: 'your state';
            $title = 'New election schedule for '.$stateLabel;
            $body = sprintf(
                '%s (%s) has been published. Confirm this schedule to verify the election for %s.',
                $schedule->election_name ?? $schedule->title,
                $schedule->title,
                $stateLabel
            );

            foreach ($recipients as $recipient) {
                $alreadyVerified = DB::table('election_schedule_verifications')
                    ->where('tenant_id', $recipient->tenant_id)
                    ->where('election_schedule_id', $schedule->id)
                    ->where('status', 'verified')
                    ->exists();

                if ($alreadyVerified) {
                    continue;
                }

                $exists = DB::table('user_notifications')
                    ->where('user_id', $recipient->id)
                    ->where('tenant_id', $recipient->tenant_id)
                    ->where('data->type', 'election_schedule_set')
                    ->where('data->election_schedule_id', $schedule->id)
                    ->exists();

                if ($exists) {
                    continue;
                }

                DB::table('user_notifications')->insert([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $recipient->tenant_id,
                    'user_id' => $recipient->id,
                    'title' => $title,
                    'body' => $body,
                    'data' => json_encode([
                        'type' => 'election_schedule_set',
                        'election_schedule_id' => $schedule->id,
                        'state_id' => $schedule->state_id,
                        'requires_confirmation' => true,
                    ]),
                    'priority' => 'high',
                    'read_at' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('user_notifications')
            ->where('data->type', 'election_schedule_set')
            ->delete();
    }
};
