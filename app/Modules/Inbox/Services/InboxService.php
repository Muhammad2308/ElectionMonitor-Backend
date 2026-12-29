<?php

namespace App\Modules\Inbox\Services;

use App\Models\User;
use App\Modules\Inbox\Models\InboxNotification;
use App\Notifications\InboxMailNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class InboxService
{
    /**
     * Platform users (no tenant) have no inbox, so notifications for them are skipped.
     *
     * Pass `$email: true` for events the recipient must learn about even when the
     * app is closed; the same title/body is then also posted to their registered
     * email address.
     *
     * @param  array<string, mixed>  $data
     */
    public function notify(
        User $recipient,
        string $title,
        string $body,
        array $data = [],
        string $priority = 'normal',
        bool $email = false
    ): void {
        if ($recipient->tenant_id === null) {
            return;
        }

        InboxNotification::create([
            'id'        => (string) Str::uuid(),
            'tenant_id' => $recipient->tenant_id,
            'user_id'   => $recipient->id,
            'title'     => $title,
            'body'      => $body,
            'data'      => $data,
            'priority'  => $priority,
        ]);

        if ($email) {
            $this->email($recipient, $title, $body, $data);
        }
    }

    /**
     * Mirror a notice to the recipient's registered email address.
     *
     * Deferred until the surrounding transaction commits, so an operation that
     * rolls back never produces an email. Delivery is never allowed to fail the
     * caller: a mail problem must not undo the action that raised the notice.
     *
     * @param  array<string, mixed>  $data
     */
    private function email(User $recipient, string $title, string $body, array $data): void
    {
        $send = function () use ($recipient, $title, $body, $data): void {
            try {
                $recipient->notify(new InboxMailNotification($title, $body, $data));
            } catch (\Throwable $exception) {
                Log::error('Inbox notification email delivery failed.', [
                    'user_id'         => $recipient->id,
                    'type'            => $data['type'] ?? null,
                    'exception_class' => get_class($exception),
                ]);
            }
        };

        $connection = DB::connection();

        if ($connection->transactionLevel() > 0) {
            $connection->afterCommit($send);

            return;
        }

        $send();
    }
}
