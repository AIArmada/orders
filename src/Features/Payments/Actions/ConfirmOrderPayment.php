<?php

declare(strict_types=1);

namespace AIArmada\Orders\Features\Payments\Actions;

use AIArmada\Orders\Contracts\OrderPaymentConfirmation;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Support\AssertsOrderOwnerBoundary;

final readonly class ConfirmOrderPayment implements OrderPaymentConfirmation
{
    use AssertsOrderOwnerBoundary;

    public function __construct(private RegisterOrderPayment $payments) {}

    public function confirm(string $orderId, string $transactionId, string $gateway, int $amount, array $metadata = []): void
    {
        $this->payments->execute(Order::query()->forOwner()->findOrFail($orderId), $transactionId, $gateway, $amount, $metadata);
    }

    public function confirmCheckout(string $orderId, string $transactionId, string $gateway, int $amount, string $currency, array $metadata = []): void
    {
        $order = Order::query()->forOwner()->findOrFail($orderId);
        $this->assertOwnerBoundaryForMutation($order, __METHOD__);

        $this->payments->execute(
            order: $order,
            transactionId: $transactionId,
            gateway: $gateway,
            amount: $amount,
            metadata: $metadata,
            expectedGrandTotal: $amount,
            expectedCurrency: $currency,
        );
    }

    public function settleOutstanding(string $orderId, string $transactionId, string $gateway): void
    {
        (new Order)->getConnection()->transaction(function () use ($orderId, $transactionId, $gateway): void {
            $order = Order::query()->forOwner()->lockForUpdate()->findOrFail($orderId);
            $this->assertOwnerBoundaryForMutation($order, __METHOD__);

            $existing = $order->payments()
                ->where('gateway', $gateway)
                ->where('transaction_id', $transactionId)
                ->first();

            $this->payments->execute($order, $transactionId, $gateway, $existing?->amount ?? $order->getBalanceDue());
        });
    }
}
