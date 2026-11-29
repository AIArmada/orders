<?php

declare(strict_types=1);

namespace AIArmada\Orders\Features\Lifecycle\Actions;

use AIArmada\Addressing\Contracts\AddressAttachmentWriter;
use AIArmada\Orders\Contracts\OrderPaymentRetention;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Runtime\OrderDeletion;
use Closure;

final readonly class DeleteOrder implements OrderDeletion
{
    public function __construct(
        private OrderPaymentRetention $paymentRetention,
        private AddressAttachmentWriter $addresses,
    ) {}

    public function execute(Order $order, bool $force, Closure $delete): ?bool
    {
        if (! $order->exists) {
            return null;
        }

        return $order->getConnection()->transaction(function () use ($order, $force, $delete): bool {
            $order->newQuery()->lockForUpdate()->findOrFail($order->getKey());
            $order->refresh();

            return $this->paymentRetention->deleteOrder(
                (string) $order->getKey(),
                $force,
                function () use ($order, $delete): bool {
                    $order->items()->delete();
                    $order->orderNotes()->delete();
                    $this->addresses->detachAll($order->getMorphClass(), (string) $order->getKey());

                    return $delete() === true;
                },
            );
        });
    }
}
