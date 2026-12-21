<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class KycEmailVerificationNotification extends Notification
{
    public function __construct(
        public string $verificationUrl,
        public string $recipientName,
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
        return (new MailMessage)
            ->subject('Verify your email for Core X identity verification')
            ->greeting('Hello '.($this->recipientName ?: 'Core X user').',')
            ->line('Confirm this email address to continue with your Core X identity verification application.')
            ->action('Verify email address', $this->verificationUrl)
            ->line('This verification link expires in one hour. If you did not request it, you can ignore this email.');
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [];
    }
}
