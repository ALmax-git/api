<?php

namespace App\Notifications;

use App\Models\StorefrontOrder;
use Illuminate\Notifications\Notification;

class StorefrontOrderReceived extends Notification
{
    public function __construct(public StorefrontOrder $order) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'event' => 'storefront.order_received',
            'title' => 'New paid storefront order',
            'body' => sprintf('Order %s for ₦%s is paid and ready to fulfill.', $this->order->uuid, number_format((float) $this->order->total, 2)),
            'reference' => $this->order->payment_reference,
            'order_uuid' => $this->order->uuid,
            'amount' => (float) $this->order->total,
            'url' => '/corex/apps/xstore?order='.$this->order->uuid,
        ];
    }

    public function databaseType(object $notifiable): string
    {
        return 'storefront.order.received';
    }
}
