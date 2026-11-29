<?php

declare(strict_types=1);

namespace AIArmada\Orders\Features\Outbox\Persistence;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\Orders\Contracts\OrderOutboxWriter;
use AIArmada\Orders\Data\OutboxStatus;
use AIArmada\Orders\Events\OrderFulfillmentRequired;
use AIArmada\Orders\Events\OrderProcessingStarted;
use AIArmada\Orders\Features\Outbox\Models\OrderOutboxMessage;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Canceled;
use AIArmada\Orders\States\Fraud;
use AIArmada\Orders\States\Refunded;
use AIArmada\Orders\Support\AssertsOrderOwnerBoundary;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * In-transaction staging for the order outbox.
 */
final readonly class OrderOutbox implements OrderOutboxWriter
{
    use AssertsOrderOwnerBoundary;

    /**
     * Stage one replayable event row. Call inside the caller's transaction
     * so the row commits atomically with the order state change.
     *
     * @return string|null The staged row id, or null when the outbox is disabled.
     */
    public function stage(string $orderId, string $eventClass, string $transactionId, string $gateway): ?string
    {
        if (! config('orders.outbox.enabled', true)) {
            return null;
        }

        if (! in_array($eventClass, OrderOutboxMessage::REPLAYABLE_EVENTS, true)) {
            throw new InvalidArgumentException("Event class is not replayable through the order outbox: {$eventClass}.");
        }

        $order = Order::query()->forOwner()->findOrFail($orderId);

        $this->assertOwnerBoundaryForMutation($order, __METHOD__);

        return OwnerContext::withOwner(OwnerContext::fromTypeAndIdOrFail($order->owner_type, $order->owner_id), static fn (): string => OrderOutboxMessage::query()->create([
            'order_id' => $order->getKey(),
            'owner_type' => $order->owner_type,
            'owner_id' => $order->owner_id,
            'event_class' => $eventClass,
            'transaction_id' => $transactionId,
            'gateway' => $gateway,
            'status' => OutboxStatus::Pending,
        ])->getKey());
    }

    /**
     * Terminally suppress an order's unrelayed rows. Call inside the
     * caller's transaction (cancel, full refund) so suppression commits
     * atomically with the lifecycle change. Rows already claimed by a
     * worker are revalidated against the terminal order state before
     * dispatch and fenced by their claim token.
     */
    public function suppressForOrder(string $orderId, string $reason): int
    {
        $order = Order::query()->forOwner()->findOrFail($orderId);
        $this->assertOwnerBoundaryForMutation($order, __METHOD__);

        return OrderOutboxMessage::query()
            ->forOwner()
            ->where('order_id', $orderId)
            ->where('owner_type', $order->owner_type)
            ->where('owner_id', $order->owner_id)
            ->whereIn('status', [OutboxStatus::Pending->value, OutboxStatus::Failed->value])
            ->update([
                'status' => OutboxStatus::Suppressed->value,
                'claimed_at' => null,
                'next_retry_at' => null,
                'last_error' => $reason,
                'updated_at' => CarbonImmutable::now(),
            ]);
    }

    /**
     * Live-dispatch staged rows. Each row is claimed in its own short
     * transaction; the dispatch itself runs without holding an order lock.
     *
     * @param  list<string|null>  $ids
     */
    public function dispatchReplayable(string $orderId, array $ids, string $transactionId, string $gateway): void
    {
        $ids = array_values(array_unique(array_filter($ids)));

        if ($ids === [] && ! config('orders.outbox.enabled', true)) {
            $prepared = $this->claimUnstaged($orderId);

            if ($prepared !== null) {
                $this->dispatchUnstaged($prepared, $transactionId, $gateway);
            }

            return;
        }

        foreach ($ids as $id) {
            $claim = $this->claimRow($orderId, $id, $transactionId, $gateway);

            if ($claim === null) {
                continue;
            }

            $this->dispatchClaimed($claim, $transactionId, $gateway);
        }
    }

    /**
     * @return array{order: Order, owner: Model|null}|null
     */
    private function claimUnstaged(string $orderId): ?array
    {
        return (new Order)->getConnection()->transaction(function () use ($orderId): ?array {
            $order = $this->lockLiveOrder($orderId);

            if (! $order instanceof Order) {
                return null;
            }

            return ['order' => $order, 'owner' => $order->owner];
        });
    }

    /**
     * @param  array{order: Order, owner: Model|null}  $prepared
     */
    private function dispatchUnstaged(array $prepared, string $transactionId, string $gateway): void
    {
        $order = $prepared['order'];
        $owner = $prepared['owner'];

        if (! $order instanceof Order || $this->isTerminal($order)) {
            return;
        }

        OwnerContext::withOwner($owner, static function () use ($order, $transactionId, $gateway): void {
            event(new OrderProcessingStarted($order, $transactionId, $gateway));

            $fresh = $order->fresh();

            if (! $fresh instanceof Order || $fresh->status instanceof Canceled || $fresh->status instanceof Refunded || $fresh->status instanceof Fraud) {
                return;
            }

            event(new OrderFulfillmentRequired($fresh, $transactionId, $gateway));
        });
    }

    /**
     * @return array{order: Order, owner: Model|null, id: string, event_class: class-string, token: string, attempts: int}|null
     */
    private function claimRow(string $orderId, string $id, string $transactionId, string $gateway): ?array
    {
        return (new Order)->getConnection()->transaction(function () use ($orderId, $id, $transactionId, $gateway): ?array {
            $order = $this->lockLiveOrder($orderId);

            if (! $order instanceof Order) {
                return null;
            }

            $row = OrderOutboxMessage::query()
                ->withoutGlobalScope(OwnerScope::class)
                ->whereKey($id)
                ->where('order_id', $order->getKey())
                ->where('status', OutboxStatus::Pending->value)
                ->where('owner_type', $order->owner_type)
                ->where('owner_id', $order->owner_id)
                ->where('transaction_id', $transactionId)
                ->where('gateway', $gateway)
                ->lockForUpdate()
                ->first();

            if (! $row instanceof OrderOutboxMessage || ! in_array($row->event_class, OrderOutboxMessage::REPLAYABLE_EVENTS, true)) {
                return null;
            }

            $token = (string) Str::uuid();
            $attempts = $row->attempts + 1;

            $claimed = OrderOutboxMessage::query()
                ->withoutGlobalScope(OwnerScope::class)
                ->whereKey($id)
                ->where('status', OutboxStatus::Pending->value)
                ->where('attempts', $row->attempts)
                ->update([
                    'status' => OutboxStatus::Relaying->value,
                    'claim_token' => $token,
                    'claimed_at' => CarbonImmutable::now(),
                    'attempts' => $attempts,
                    'updated_at' => CarbonImmutable::now(),
                ]);

            if ($claimed !== 1) {
                return null;
            }

            return [
                'order' => $order,
                'owner' => $order->owner,
                'id' => $id,
                'event_class' => $row->event_class,
                'token' => $token,
                'attempts' => $attempts,
            ];
        });
    }

    /**
     * @param  array{order: Order, owner: Model|null, id: string, event_class: class-string, token: string, attempts: int}  $claim
     */
    private function dispatchClaimed(array $claim, string $transactionId, string $gateway): void
    {
        $id = $claim['id'];
        $token = $claim['token'];
        $attempts = $claim['attempts'];
        $eventClass = $claim['event_class'];
        $owner = $claim['owner'];

        $order = Order::query()
            ->withoutGlobalScope(OwnerScope::class)
            ->whereKey($claim['order']->getKey())
            ->first();

        if (! $order instanceof Order || $this->isTerminal($order)) {
            $this->markSuppressed($id, $token, $attempts, 'Order was cancelled, refunded, or flagged as fraud; fulfillment suppressed.');

            return;
        }

        if ($order->owner_type !== $claim['order']->owner_type || (string) $order->owner_id !== (string) $claim['order']->owner_id) {
            $this->markDead($id, $token, $attempts, 'Order owner does not match the outbox message owner.');

            return;
        }

        try {
            $fresh = Order::query()
                ->withoutGlobalScope(OwnerScope::class)
                ->whereKey($order->getKey())
                ->first();

            if (! $this->claimIsActive($id, $token, $attempts)
                || ! $fresh instanceof Order
                || $this->isTerminal($fresh)) {
                $this->markSuppressed($id, $token, $attempts, 'Order lifecycle changed before dispatch; fulfillment suppressed.');

                return;
            }

            OwnerContext::withOwner($owner, static fn () => event(new $eventClass($fresh, $transactionId, $gateway)));

            OrderOutboxMessage::query()
                ->withoutGlobalScope(OwnerScope::class)
                ->whereKey($id)
                ->where('status', OutboxStatus::Relaying->value)
                ->where('claim_token', $token)
                ->where('attempts', $attempts)
                ->update([
                    'status' => OutboxStatus::Relayed->value,
                    'relayed_at' => CarbonImmutable::now(),
                    'claimed_at' => null,
                    'claim_token' => null,
                    'next_retry_at' => null,
                    'last_error' => null,
                    'updated_at' => CarbonImmutable::now(),
                ]);
        } catch (Throwable $exception) {
            OrderOutboxMessage::query()
                ->withoutGlobalScope(OwnerScope::class)
                ->whereKey($id)
                ->where('status', OutboxStatus::Relaying->value)
                ->where('claim_token', $token)
                ->where('attempts', $attempts)
                ->update([
                    'status' => OutboxStatus::Failed->value,
                    'claimed_at' => null,
                    'claim_token' => null,
                    'next_retry_at' => CarbonImmutable::now()->addSeconds((int) config('orders.outbox.retry_base_seconds', 60)),
                    'last_error' => $exception->getMessage(),
                    'updated_at' => CarbonImmutable::now(),
                ]);

            Log::warning('orders.outbox.live_dispatch_failed', [
                'outbox_id' => $id,
                'order_id' => $claim['order']->getKey(),
                'event_class' => $eventClass,
                'message' => $exception->getMessage(),
            ]);

            throw $exception;
        }
    }

    private function lockLiveOrder(string $orderId): ?Order
    {
        $locked = Order::query()
            ->withoutGlobalScope(OwnerScope::class)
            ->whereKey($orderId)
            ->lockForUpdate()
            ->first();

        if (! $locked instanceof Order || $this->isTerminal($locked) || ($locked->hasOwner() && $locked->owner === null)) {
            return null;
        }

        $this->assertOwnerBoundaryForMutation($locked, __METHOD__);

        return $locked;
    }

    private function claimIsActive(string $id, string $token, int $attempts): bool
    {
        return OrderOutboxMessage::query()
            ->withoutGlobalScope(OwnerScope::class)
            ->whereKey($id)
            ->where('status', OutboxStatus::Relaying->value)
            ->where('claim_token', $token)
            ->where('attempts', $attempts)
            ->exists();
    }

    private function isTerminal(Order $order): bool
    {
        return $order->status instanceof Canceled
            || $order->status instanceof Refunded
            || $order->status instanceof Fraud;
    }

    private function markSuppressed(string $id, string $token, int $attempts, string $reason): void
    {
        OrderOutboxMessage::query()
            ->withoutGlobalScope(OwnerScope::class)
            ->whereKey($id)
            ->where('status', OutboxStatus::Relaying->value)
            ->where('claim_token', $token)
            ->where('attempts', $attempts)
            ->update([
                'status' => OutboxStatus::Suppressed->value,
                'claimed_at' => null,
                'next_retry_at' => null,
                'last_error' => $reason,
                'updated_at' => CarbonImmutable::now(),
            ]);
    }

    private function markDead(string $id, string $token, int $attempts, string $reason): void
    {
        OrderOutboxMessage::query()
            ->withoutGlobalScope(OwnerScope::class)
            ->whereKey($id)
            ->where('status', OutboxStatus::Relaying->value)
            ->where('claim_token', $token)
            ->where('attempts', $attempts)
            ->update([
                'status' => OutboxStatus::Dead->value,
                'claimed_at' => null,
                'next_retry_at' => null,
                'last_error' => $reason,
                'updated_at' => CarbonImmutable::now(),
            ]);
    }
}
