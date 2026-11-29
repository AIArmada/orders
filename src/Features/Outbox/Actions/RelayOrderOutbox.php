<?php

declare(strict_types=1);

namespace AIArmada\Orders\Features\Outbox\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Data\OutboxStatus;
use AIArmada\Orders\Features\Outbox\Models\OrderOutboxMessage;
use AIArmada\Orders\Features\Outbox\Support\OutboxRelayOptions;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Canceled;
use AIArmada\Orders\States\Fraud;
use AIArmada\Orders\States\Refunded;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Re-dispatch outbox rows the live after-commit path never marked relayed
 * (crash between commit and dispatch). Delivery is at-least-once:
 * consumers of the replayable events must be idempotent.
 */
final readonly class RelayOrderOutbox
{
    /**
     * @return array{relayed: int, failed: int, dead: int, skipped: int, suppressed: int}
     */
    public function execute(?int $limit = null): array
    {
        $limit ??= (int) config('orders.outbox.batch_limit', 100);
        if ($limit < 1) {
            throw new InvalidArgumentException('The outbox relay limit must be a positive integer.');
        }

        $now = CarbonImmutable::now();
        $graceCutoff = $now->subSeconds((int) config('orders.outbox.relay_grace_seconds', 60));
        $options = OutboxRelayOptions::fromConfig();

        $counts = ['relayed' => 0, 'failed' => 0, 'dead' => 0, 'skipped' => 0, 'suppressed' => 0];

        // Intentionally cross-tenant: the relay is a system operation that
        // re-scopes per row to the row's order owner before dispatching.
        $rows = OrderOutboxMessage::query()
            ->system()
            ->where(function ($query) use ($graceCutoff, $now): void {
                $query
                    ->where(function ($pending) use ($graceCutoff): void {
                        $pending->pendingRelayable($graceCutoff);
                    })
                    ->orWhere(function ($failed) use ($now): void {
                        $failed->failedRetryable($now);
                    });
            })
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($rows as $row) {
            $counts[$this->relayRow($row, $options, $graceCutoff, $now)]++;
        }

        return $counts;
    }

    /**
     * @return 'relayed'|'failed'|'dead'|'skipped'|'suppressed'
     */
    private function relayRow(OrderOutboxMessage $row, OutboxRelayOptions $options, CarbonImmutable $graceCutoff, CarbonImmutable $now): string
    {
        // Fail closed: never instantiate a class that is not on the allowlist.
        if (! in_array($row->event_class, OrderOutboxMessage::REPLAYABLE_EVENTS, true)) {
            $this->markDead($row, "Event class is not replayable: {$row->event_class}.");

            return 'dead';
        }

        // Conditional claim: exactly one relayer wins each row. The
        // attempt counter increments atomically and is read back so a
        // sweep requeue landing between the batch read and the claim
        // cannot inject a stale-derived count.
        $token = (string) Str::uuid();

        $claimed = OrderOutboxMessage::query()
            ->system()
            ->whereKey($row->getKey())
            ->where('attempts', $row->attempts)
            ->where(function ($query) use ($graceCutoff, $now): void {
                $query->where(fn ($pending) => $pending->pendingRelayable($graceCutoff))
                    ->orWhere(fn ($failed) => $failed->failedRetryable($now));
            })
            ->update([
                'status' => OutboxStatus::Relaying->value,
                'claim_token' => $token,
                'claimed_at' => CarbonImmutable::now(),
                'attempts' => DB::raw('attempts + 1'),
                'updated_at' => CarbonImmutable::now(),
            ]);

        if ($claimed === 0) {
            return 'skipped';
        }

        $attempts = $row->attempts + 1;

        $order = Order::query()
            ->withoutOwnerScope()
            ->find($row->order_id);

        if ($order === null) {
            $this->markDead($row, "Order {$row->order_id} no longer exists; nothing to replay.", $attempts, $token);

            return 'dead';
        }

        if ($row->owner_type !== $order->owner_type || (string) $row->owner_id !== (string) $order->owner_id || ($order->hasOwner() && $order->owner === null)) {
            $this->markDead($row, 'Order owner does not match the outbox message owner.', $attempts, $token);

            return 'dead';
        }

        if ($order->status instanceof Canceled || $order->status instanceof Refunded || $order->status instanceof Fraud) {
            $this->markSuppressed($row, 'Order was cancelled, refunded, or flagged as fraud; fulfillment suppressed.', $attempts, $token);

            return 'suppressed';
        }

        $eventClass = $row->event_class;

        try {
            if (! $this->claimIsActive($row, $token, $attempts)) {
                return 'skipped';
            }

            OwnerContext::withOwner($order->owner, static function () use ($eventClass, $order, $row): void {
                event(new $eventClass($order, $row->transaction_id, $row->gateway));
            });

            $this->markRelayed($row, $attempts, $token);

            return 'relayed';
        } catch (Throwable $exception) {
            Log::warning('orders.outbox.relay_failed', [
                'outbox_id' => $row->getKey(),
                'order_id' => $row->order_id,
                'event_class' => $row->event_class,
                'attempt' => $attempts,
                'message' => $exception->getMessage(),
            ]);

            if ($attempts >= $options->maxAttempts) {
                $this->markDead($row, $exception->getMessage(), $attempts, $token);

                return 'dead';
            }

            OrderOutboxMessage::query()
                ->system()
                ->whereKey($row->getKey())
                ->where('status', OutboxStatus::Relaying->value)
                ->where('claim_token', $token)
                ->where('attempts', $attempts)
                ->update([
                    'status' => OutboxStatus::Failed->value,
                    'claimed_at' => null,
                    'claim_token' => null,
                    'next_retry_at' => CarbonImmutable::now()->addSeconds(
                        min($options->retryMaxSeconds, $options->retryBaseSeconds * $attempts)
                    ),
                    'last_error' => $exception->getMessage(),
                    'updated_at' => CarbonImmutable::now(),
                ]);

            return 'failed';
        }
    }

    private function claimIsActive(OrderOutboxMessage $row, string $token, int $attempts): bool
    {
        return OrderOutboxMessage::query()
            ->system()
            ->whereKey($row->getKey())
            ->where('status', OutboxStatus::Relaying->value)
            ->where('claim_token', $token)
            ->where('attempts', $attempts)
            ->exists();
    }

    private function markRelayed(OrderOutboxMessage $row, int $attempts, string $token): void
    {
        OrderOutboxMessage::query()
            ->system()
            ->whereKey($row->getKey())
            ->where('status', OutboxStatus::Relaying->value)
            ->where('claim_token', $token)
            ->where('attempts', $attempts)
            ->update([
                'status' => OutboxStatus::Relayed->value,
                'claimed_at' => null,
                'claim_token' => null,
                'relayed_at' => CarbonImmutable::now(),
                'next_retry_at' => null,
                'last_error' => null,
                'updated_at' => CarbonImmutable::now(),
            ]);
    }

    private function markSuppressed(OrderOutboxMessage $row, string $reason, int $attempts, string $token): void
    {
        OrderOutboxMessage::query()
            ->system()
            ->whereKey($row->getKey())
            ->where('status', OutboxStatus::Relaying->value)
            ->where('claim_token', $token)
            ->where('attempts', $attempts)
            ->update([
                'status' => OutboxStatus::Suppressed->value,
                'claimed_at' => null,
                'claim_token' => null,
                'next_retry_at' => null,
                'last_error' => $reason,
                'updated_at' => CarbonImmutable::now(),
            ]);
    }

    private function markDead(OrderOutboxMessage $row, string $reason, ?int $attempts = null, ?string $token = null): void
    {
        $query = OrderOutboxMessage::query()
            ->system()
            ->whereKey($row->getKey())
            ->where('attempts', $attempts ?? $row->attempts)
            ->whereIn('status', $attempts === null
                ? [OutboxStatus::Pending->value, OutboxStatus::Failed->value]
                : [OutboxStatus::Relaying->value]);

        if ($token !== null) {
            $query->where('claim_token', $token);
        }

        $query->update([
            'status' => OutboxStatus::Dead->value,
            'claimed_at' => null,
            'claim_token' => null,
            'next_retry_at' => null,
            'last_error' => $reason,
            'updated_at' => CarbonImmutable::now(),
        ]);
    }
}
