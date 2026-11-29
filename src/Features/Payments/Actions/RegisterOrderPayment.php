<?php

declare(strict_types=1);

namespace AIArmada\Orders\Features\Payments\Actions;

use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Support\AssertsOrderOwnerBoundary;

final readonly class RegisterOrderPayment
{
    use AssertsOrderOwnerBoundary;

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function execute(
        Order $order,
        string $transactionId,
        string $gateway,
        int $amount,
        array $metadata = [],
        ?int $expectedGrandTotal = null,
        ?string $expectedCurrency = null,
    ): Order {
        $this->assertOwnerBoundaryForMutation($order, __METHOD__);

        $transition = new PaymentConfirmed($order, $transactionId, $gateway, $amount, $metadata, $expectedGrandTotal, $expectedCurrency);

        return $transition->handle();
    }
}
