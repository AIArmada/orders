<?php

declare(strict_types=1);

namespace AIArmada\Orders\EntryPoints\Listeners;

use AIArmada\Orders\Contracts\OrderCommissionAttributionExecutor;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use AIArmada\Orders\Events\OrderFulfillmentRequired;

final class AttributeCommissionOnFulfillment
{
    public function handle(OrderFulfillmentRequired $event): void
    {
        if (! config('orders.integrations.affiliates.enabled', true)) {
            return;
        }

        app(OrderCommissionAttributionExecutor::class)->execute(new CommissionAttributionRequired($event->order), $event->owner_type, $event->owner_id, static function (CommissionAttributionRequired $attribution): void {
            event($attribution);
        });
    }
}
