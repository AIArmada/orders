<?php

declare(strict_types=1);

namespace AIArmada\Orders\EntryPoints\Listeners;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Events\InventoryReleaseRequired;
use AIArmada\Orders\Events\OrderCancelInitiated;
use AIArmada\Orders\Models\Order;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

final class ReleaseInventoryOnOrderCanceled implements ShouldQueueAfterCommit
{
    public function handle(OrderCancelInitiated $event): void
    {
        if (! config('orders.integrations.inventory.enabled', true)) {
            return;
        }

        $owner = OwnerContext::fromTypeAndIdOrFail($event->owner_type, $event->owner_id);

        OwnerContext::withOwner($owner, static function () use ($event): void {
            $order = Order::query()->forOwner(includeGlobal: false)->find($event->order->getKey());

            if (! $order instanceof Order
                || $order->owner_type !== $event->owner_type
                || (string) $order->owner_id !== (string) $event->owner_id) {
                return;
            }

            event(new InventoryReleaseRequired($order));
        });
    }
}
