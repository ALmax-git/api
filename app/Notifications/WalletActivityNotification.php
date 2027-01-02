<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class WalletActivityNotification extends Notification
{
    public function __construct(
        public string $event,
        public string $title,
        public string $body,
        public string $reference,
        public string $amountMinor,
        public string $walletScope,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, string>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'event' => $this->event,
            'title' => $this->title,
            'body' => $this->body,
            'reference' => $this->reference,
            'amount_minor' => $this->amountMinor,
            'asset_code' => 'NGN',
            'wallet_scope' => $this->walletScope,
            'url' => '/wallet',
        ];
    }

    public function databaseType(object $notifiable): string
    {
        return 'wallet.activity';
    }
}
