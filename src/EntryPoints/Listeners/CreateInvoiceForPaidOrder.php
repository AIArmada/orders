<?php

declare(strict_types=1);

namespace AIArmada\Orders\EntryPoints\Listeners;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Contracts\OrderDocuments;
use AIArmada\Orders\Events\OrderPaymentSideEffectsRequired;
use AIArmada\Orders\Models\Order;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

final class CreateInvoiceForPaidOrder implements ShouldQueueAfterCommit
{
    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(
        private OrderDocuments $creator,
    ) {}

    public function handle(OrderPaymentSideEffectsRequired $event): void
    {
        if (! config('orders.integrations.docs.enabled', false)) {
            return;
        }

        if (! $event->settled) {
            return;
        }

        $owner = OwnerContext::fromTypeAndIdOrFail($event->owner_type, $event->owner_id);

        OwnerContext::withOwner($owner, function () use ($event): void {
            $order = Order::query()->forOwner(includeGlobal: false)->find($event->orderId);

            if (! $order instanceof Order
                || $order->owner_type !== $event->owner_type
                || (string) $order->owner_id !== (string) $event->owner_id
                || ! $order->isFullyPaid()) {
                return;
            }

            $this->creator->issue((string) $order->getKey(), 'invoice', $event->transactionId, $event->gateway);
        });
    }
}
