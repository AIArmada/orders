<?php

declare(strict_types=1);

namespace AIArmada\Orders\EntryPoints\Listeners;

use AIArmada\Orders\Events\OrderPaymentSideEffectsRequired;
use AIArmada\Orders\Features\Payments\Api\PaymentConfirmationDelivery;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

final class SendPaymentConfirmation implements ShouldQueueAfterCommit
{
    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(
        private PaymentConfirmationDelivery $confirmation,
    ) {}

    public function handle(OrderPaymentSideEffectsRequired $event): void
    {
        if (! (bool) config('orders.notifications.payment_confirmation.enabled', true)) {
            return;
        }

        $this->confirmation->deliver(
            $event->orderId,
            $event->owner_type,
            $event->owner_id,
            $event->transactionId,
            $event->gateway,
        );
    }
}
