<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Email mirror of a tenant inbox notice.
 *
 * Tenant inbox rows are delivered in-app only. When a notice matters even to an
 * operative who is not watching the app (a new assignment, a revoked posting, a
 * result outcome), InboxService also addresses the same title/body to the
 * recipient's registered email through this notification.
 */
class InboxMailNotification extends Notification
{
    use Queueable;

    /**
     * Landing page per inbox notice type, relative to the PWA origin. The label
     * is what the recipient sees on the call-to-action button.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const ACTIONS = [
        'account_created'           => ['Sign in to ElectionWatch', '/login'],
        'assignment'                => ['Review your assignment', '/assignment'],
        'assignment_revoked'        => ['Open ElectionWatch', '/dashboard'],
        'polling_unit_verification' => ['Review the submission', '/admin/polling-units'],
        'polling_unit_approved'     => ['View the polling unit', '/register-polling-unit'],
        'polling_unit_rejected'     => ['View the polling unit', '/register-polling-unit'],
        'election_result_submitted' => ['Review the result', '/admin/results'],
        'election_result_verified'  => ['Open ElectionWatch', '/dashboard'],
        'election_result_rejected'  => ['Open ElectionWatch', '/dashboard'],
    ];

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        private readonly string $title,
        private readonly string $body,
        private readonly array $data = [],
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $type = is_string($this->data['type'] ?? null) ? $this->data['type'] : '';
        [$label, $path] = self::ACTIONS[$type] ?? ['Open ElectionWatch', '/dashboard'];

        $url = rtrim((string) config('app.frontend_url'), '/').$path;

        return (new MailMessage)
            ->subject($this->title)
            ->greeting('Hello,')
            ->line($this->body)
            ->action($label, $url)
            ->line('You are receiving this email because you hold an ElectionWatch account.');
    }
}
