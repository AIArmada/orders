<?php

declare(strict_types=1);

namespace AIArmada\Orders\Features\Lifecycle\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleParser;
use AIArmada\Orders\Contracts\OrderCommissionAttributionExecutor;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Canceled;
use AIArmada\Orders\States\Fraud;
use AIArmada\Orders\States\Refunded;
use Carbon\CarbonImmutable;
use Closure;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

final class ExecuteOrderCommissionAttribution implements OrderCommissionAttributionExecutor
{
    public function execute(CommissionAttributionRequired $event, ?string $ownerType, ?string $ownerId, Closure $attribution): void
    {
        $order = $event->order;
        $connection = (new Order)->getConnection();
        if ($order->getConnection() !== $connection) {
            throw new LogicException('Order commission attribution requires the canonical order connection.');
        }

        try {
            $owner = OwnerTupleParser::fromTypeAndId($ownerType, $ownerId)->toOwnerModel();
        } catch (InvalidArgumentException $exception) {
            logger()->warning('orders.commission_attribution_skipped_malformed_owner_tuple', [
                'order_id' => $order->id,
                'owner_type' => $ownerType,
                'owner_id' => $ownerId,
                'message' => $exception->getMessage(),
            ]);

            return;
        }

        OwnerContext::withOwner($owner, static function () use ($connection, $order, $ownerType, $ownerId, $attribution): void {
            $connection->transaction(static function () use ($order, $ownerType, $ownerId, $attribution): void {
                $locked = Order::query()->forOwner(includeGlobal: false)->lockForUpdate()->find($order->getKey());

                if (! $locked instanceof Order
                    || $locked->owner_type !== $ownerType
                    || (string) $locked->owner_id !== (string) $ownerId
                    || (! $locked->isPaid() && (int) $locked->grand_total > 0)
                    || $locked->status instanceof Canceled
                    || $locked->status instanceof Fraud
                    || $locked->status instanceof Refunded
                    || $locked->commission_attributed_at !== null) {
                    return;
                }

                $attribution(new CommissionAttributionRequired($locked));
                $locked->refresh();

                if ($locked->commission_attributed_at === null
                    && ! $locked->forceFill(['commission_attributed_at' => CarbonImmutable::now()])->save()) {
                    throw new RuntimeException('Order commission attribution completion was rejected.');
                }
            }, attempts: 3);
        });
    }
}
