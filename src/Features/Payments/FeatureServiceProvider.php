<?php

declare(strict_types=1);

namespace AIArmada\Orders\Features\Payments;

use AIArmada\Orders\Contracts\CancellationRefundReservations;
use AIArmada\Orders\Contracts\OrderPaymentConfirmation;
use AIArmada\Orders\Contracts\OrderPaymentRetention;
use AIArmada\Orders\Contracts\OrderRefunds;
use AIArmada\Orders\Features\Payments\Actions\ConfirmOrderPayment;
use AIArmada\Orders\Features\Payments\Actions\DeliverPaymentConfirmation;
use AIArmada\Orders\Features\Payments\Actions\OrderRefundOperations;
use AIArmada\Orders\Features\Payments\Actions\RegisterOrderRefund;
use AIArmada\Orders\Features\Payments\Actions\RemoveOrderPaymentRecords;
use AIArmada\Orders\Features\Payments\Api\PaymentConfirmationDelivery;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CancellationRefundReservations::class, RegisterOrderRefund::class);
        $this->app->bind(OrderRefunds::class, OrderRefundOperations::class);
        $this->app->bind(OrderPaymentConfirmation::class, ConfirmOrderPayment::class);
        $this->app->bind(OrderPaymentRetention::class, RemoveOrderPaymentRecords::class);
        $this->app->bind(PaymentConfirmationDelivery::class, DeliverPaymentConfirmation::class);
    }
}
