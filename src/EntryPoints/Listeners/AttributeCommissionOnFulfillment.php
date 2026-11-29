<?php

declare(strict_types=1);

namespace AIArmada\Orders\EntryPoints\Listeners;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use AIArmada\Orders\Events\OrderFulfillmentRequired;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Canceled;
use AIArmada\Orders\States\Fraud;
use AIArmada\Orders\States\Refunded;

final class AttributeCommissionOnFulfillment
{
    public function handle(OrderFulfillmentRequired $event): void
    {
        if (! config('orders.integrations.affiliates.enabled', true)) {
            return;
        }

        $owner = OwnerContext::fromTypeAndIdOrFail($event->owner_type, $event->owner_id);

        OwnerContext::withOwner($owner, static function () use ($event): void {
            $order = Order::query()->forOwner(includeGlobal: false)->find($event->order->getKey());

            if (! $order instanceof Order
                || $order->owner_type !== $event->owner_type
                || (string) $order->owner_id !== (string) $event->owner_id
                || $order->status instanceof Canceled
                || $order->status instanceof Fraud
                || $order->status instanceof Refunded) {
                return;
            }

            event(new CommissionAttributionRequired($order));
        });
    }
}
