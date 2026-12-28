<?php

declare(strict_types=1);

namespace AIArmada\Orders\Features\Payments\Actions;

use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\Orders\Contracts\OrderOutboxWriter;
use AIArmada\Orders\Contracts\OrderPaymentLifecycle;
use AIArmada\Orders\Enums\PaymentStatus;
use AIArmada\Orders\Events\OrderFulfillmentRequired;
use AIArmada\Orders\Events\OrderPaid;
use AIArmada\Orders\Events\OrderPaymentRecorded;
use AIArmada\Orders\Events\OrderProcessingStarted;
use AIArmada\Orders\Exceptions\OrderNotAwaitingPayment;
use AIArmada\Orders\Exceptions\PaymentIdentityConflict;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderPayment;
use AIArmada\Orders\Support\AssertsOrderOwnerBoundary;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;
use Spatie\ModelStates\Transition;

/**
 * Transition from PendingPayment → Processing.
 *
 * This transition is triggered when payment is confirmed. Partial payments
 * are accepted: the order stays awaiting payment until the accepted
 * completed payments cover the order total, and only the settling payment
 * transitions the order, stamps paid_at, and stages fulfillment.
 */
final class PaymentConfirmed extends Transition
{
    use AssertsOrderOwnerBoundary;

    public function __construct(
        private Order $order,
        private string $transactionId,
        private string $gateway,
        private int $amount,
        /** @var array<string, mixed> */
        private array $metadata = [],
        private ?int $expectedGrandTotal = null,
        private ?string $expectedCurrency = null,
    ) {}

    public function handle(): Order
    {
        if ($this->amount <= 0) {
            throw new InvalidArgumentException('Payment amount must be greater than zero.');
        }

        if (mb_trim($this->transactionId) === '' || mb_trim($this->gateway) === '') {
            throw new InvalidArgumentException('Payment gateway and transaction ID are required.');
        }

        $originalOrder = $this->order;

        return $originalOrder->getConnection()->transaction(function () use ($originalOrder): Order {
            $this->order = $this->order->newQuery()
                ->lockForUpdate()
                ->whereKey($this->order->getKey())
                ->firstOrFail();
            $this->assertOwnerBoundaryForMutation($this->order, __METHOD__);

            if (($this->expectedGrandTotal !== null && (int) $this->order->grand_total !== $this->expectedGrandTotal)
                || ($this->expectedCurrency !== null && MoneyFormatter::normalizeCurrency($this->order->currency) !== MoneyFormatter::normalizeCurrency($this->expectedCurrency))) {
                throw new InvalidArgumentException('Checkout payment does not match the locked order total and currency.');
            }

            $existingPayment = $this->order->payments()
                ->where('gateway', $this->gateway)
                ->where('transaction_id', $this->transactionId)
                ->lockForUpdate()
                ->first();

            if ($existingPayment !== null) {
                return $this->handleExistingPayment($existingPayment, $originalOrder);
            }

            if (! $this->order->status->canReceivePayment()) {
                throw OrderNotAwaitingPayment::forPaymentState(class_basename($this->order->status));
            }

            $balanceDue = $this->order->getBalanceDue();

            if ($this->amount > $balanceDue) {
                throw new InvalidArgumentException(
                    "Payment amount cannot exceed the outstanding balance due of {$balanceDue}."
                );
            }

            $paidAt = CarbonImmutable::now();

            try {
                $payment = $this->order->getConnection()->transaction(fn (): OrderPayment => $this->order->payments()->create([
                    'transaction_id' => $this->transactionId,
                    'gateway' => $this->gateway,
                    'amount' => $this->amount,
                    'currency' => $this->order->currency,
                    'status' => PaymentStatus::Completed,
                    'paid_at' => $paidAt,
                    'metadata' => $this->metadata,
                ]));
            } catch (PaymentIdentityConflict | UniqueConstraintViolationException $e) {
                $existingPayment = $this->order->payments()
                    ->where('gateway', $this->gateway)
                    ->where('transaction_id', $this->transactionId)
                    ->lockForUpdate()
                    ->first();

                if ($existingPayment === null) {
                    throw $e;
                }

                return $this->handleExistingPayment($existingPayment, $originalOrder);
            }

            return $this->finalizePayment($payment, $paidAt, $originalOrder);
        });
    }

    private function handleExistingPayment(OrderPayment $existingPayment, Order $originalOrder): Order
    {
        if (
            (int) $existingPayment->amount !== $this->amount
            || (string) $existingPayment->currency !== (string) $this->order->currency
        ) {
            throw new InvalidArgumentException(sprintf(
                'Payment identity %s/%s was already recorded with a different amount or currency.',
                $this->gateway,
                $this->transactionId,
            ));
        }

        if (in_array($existingPayment->status, [PaymentStatus::Completed, PaymentStatus::Refunded], true)) {
            $this->syncOriginalOrder($originalOrder);

            return $originalOrder;
        }

        if (! in_array($existingPayment->status, [PaymentStatus::Pending, PaymentStatus::Failed], true)) {
            throw new InvalidArgumentException('Payment identity exists but cannot be settled.');
        }

        if (! $this->order->status->canReceivePayment()) {
            throw OrderNotAwaitingPayment::forPaymentState(class_basename($this->order->status));
        }

        $balanceDue = $this->order->getBalanceDue();

        if ($this->amount > $balanceDue) {
            throw new InvalidArgumentException(
                "Payment amount cannot exceed the outstanding balance due of {$balanceDue}."
            );
        }

        $paidAt = CarbonImmutable::now();
        $existingPayment->status = PaymentStatus::Completed;
        $existingPayment->paid_at = $paidAt;
        $existingPayment->failed_at = null;
        $existingPayment->failure_reason = null;

        if ($this->metadata !== []) {
            $existingPayment->metadata = $this->metadata;
        }

        $existingPayment->save();

        return $this->finalizePayment($existingPayment, $paidAt, $originalOrder);
    }

    private function finalizePayment(OrderPayment $payment, CarbonImmutable $paidAt, Order $originalOrder): Order
    {
        $this->order->refresh();

        $isSettlingPayment = $this->order->isFullyPaid();

        if ($isSettlingPayment) {
            app(OrderPaymentLifecycle::class)->markPaid((string) $this->order->getKey());
            $this->order->refresh();
        }

        $this->syncOriginalOrder($originalOrder);

        $outboxIds = $isSettlingPayment
            ? [
                app(OrderOutboxWriter::class)->stage((string) $this->order->getKey(), OrderProcessingStarted::class, $this->transactionId, $this->gateway),
                app(OrderOutboxWriter::class)->stage((string) $this->order->getKey(), OrderFulfillmentRequired::class, $this->transactionId, $this->gateway),
            ]
            : [];

        $order = $this->order;
        $transactionId = (string) $payment->transaction_id;
        $gateway = (string) $payment->gateway;
        $amount = (int) $payment->amount;

        event(new OrderPaymentRecorded($order, $transactionId, $gateway, $amount, $paidAt->toIso8601String()));

        $this->afterCommitInOwner($order, static function () use ($order, $transactionId, $gateway, $amount, $paidAt, $outboxIds, $isSettlingPayment): void {
            event(new OrderPaid($order, $transactionId, $gateway, $amount, $paidAt->toIso8601String(), $isSettlingPayment));

            if ($outboxIds === []) {
                return;
            }

            app(OrderOutboxWriter::class)->dispatchReplayable((string) $order->getKey(), $outboxIds, $transactionId, $gateway);
        });

        return $originalOrder;
    }

    private function syncOriginalOrder(Order $originalOrder): void
    {
        $originalOrder->setRawAttributes($this->order->getAttributes());
        $originalOrder->setRelations($this->order->getRelations());
        $originalOrder->syncOriginal();
    }
}
