<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class CircleMembershipActivatedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $circleName,
        public string $memberName,
        public bool $forCircleLead = false,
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
        if ($this->forCircleLead) {
            return (new MailMessage)
                ->subject('A new verified member joined '.$this->circleName)
                ->greeting('Hello '.($notifiable->name ?: 'Circle lead').',')
                ->line($this->memberName.' is now an active member of '.$this->circleName.'.')
                ->line('Their Core X identity review was approved and the invitation is active.');
        }

        return (new MailMessage)
            ->subject('You joined '.$this->circleName)
            ->greeting('Hello '.($notifiable->name ?: 'Core X member').',')
            ->line('Your Core X identity review was approved.')
            ->line('You are now an active member of '.$this->circleName.'.');
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'circle_name' => $this->circleName,
            'for_circle_lead' => $this->forCircleLead,
        ];
    }
}
