<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class CoDevReviewStatusNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $reviewType,
        public string $status,
        public bool $manualOverride = false,
    ) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $reviewLabel = $this->reviewType === 'identity'
            ? 'identity verification'
            : 'community pre-approval';
        $statusLabel = match ($this->status) {
            'approved' => 'approved',
            'rejected' => 'not approved',
            'under_review' => 'moved to manual review',
            default => 'updated',
        };

        $mail = (new MailMessage)
            ->subject('Your Co Dev '.$reviewLabel.' status changed')
            ->greeting('Hello '.($notifiable->name ?: 'Core X user').',')
            ->line('Your Co Dev '.$reviewLabel.' has been '.$statusLabel.'.');

        if ($this->manualOverride && $this->reviewType === 'identity') {
            $mail->line('A Core X administrator recorded this decision as a manual review; no KYC application was submitted for this approval.');
        }

        return $mail->line('Sign in to Core X and open the KYC page to view the current status and next steps.');
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'review_type' => $this->reviewType,
            'status' => $this->status,
            'manual_override' => $this->manualOverride,
        ];
    }
}
