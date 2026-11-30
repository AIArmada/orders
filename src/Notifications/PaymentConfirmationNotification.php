<?php

declare(strict_types=1);

namespace AIArmada\Orders\Notifications;

use AIArmada\Orders\Models\Order;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class PaymentConfirmationNotification extends Notification
{
    public function __construct(
        private readonly Order $order,
        private readonly string $transactionId,
        private readonly string $gateway,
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
        $eventName = (string) config('orders.notifications.payment_confirmation.event_name', 'Order Confirmation');

        return (new MailMessage)
            ->from(
                config('orders.notifications.payment_confirmation.from_address', config('mail.from.address')),
                config('orders.notifications.payment_confirmation.from_name', config('app.name')),
            )
            ->subject(sprintf('Payment Confirmation - %s', $eventName))
            ->markdown('orders::notifications.payment-confirmation', [
                'order' => $this->order,
                'transactionId' => $this->transactionId,
                'gateway' => $this->gateway,
                'eventName' => $eventName,
            ]);
    }
}
