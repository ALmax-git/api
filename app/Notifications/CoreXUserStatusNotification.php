<?php

namespace App\Notifications;

use App\Enums\UserStatus;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class CoreXUserStatusNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $status, public ?string $reason = null) {}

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
        $status = UserStatus::tryFrom($this->status)?->label() ?? str($this->status)->headline()->toString();
        $mail = (new MailMessage)
            ->subject('Your Core X account status changed')
            ->greeting('Hello '.($notifiable->name ?: 'Core X user').',')
            ->line('Your Core X account status is now '.$status.'.');

        if (filled($this->reason)) {
            $mail->line('Admin note: '.$this->reason);
        }

        return $mail
            ->line('Sign in to Core X to see the access available to your account.');
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'status' => $this->status,
            'reason' => $this->reason,
        ];
    }
}
