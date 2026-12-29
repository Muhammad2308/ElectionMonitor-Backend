<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class StateAdminInvitationNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly string $acceptanceUrl,
        private readonly string $inviteeName,
        private readonly string $stateName,
        private readonly string $lgaName,
        private readonly string $expiresAt,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Invitation to administer ElectionWatch')
            ->greeting("Hello {$this->inviteeName},")
            ->line("You have been invited as the State Master Administrator for {$this->stateName}. Your deployment is based in {$this->lgaName}.")
            ->line('Use the secure link below to verify your email and set your password. This invitation expires '.$this->expiresAt.'.')
            ->action('Accept invitation', $this->acceptanceUrl)
            ->line('If you were not expecting this invitation, you can ignore this email.');
    }
}
