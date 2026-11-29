<?php

declare(strict_types=1);

namespace AIArmada\Orders\Models;

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\CommerceSupport\Traits\FormatsMoney;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Orders\Contracts\OrderAccountingTotals;
use AIArmada\Orders\Enums\PaymentStatus;
use AIArmada\Orders\Exceptions\PaymentIdentityConflict;
use AIArmada\Orders\Support\UsesOrdersConnection;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * @property string $id
 * @property string $order_id
 * @property string $gateway
 * @property string|null $transaction_id
 * @property string|null $owner_id
 * @property string|null $owner_type
 * @property int $amount
 * @property string $currency
 * @property PaymentStatus $status
 * @property string|null $failure_reason
 * @property array|null $metadata
 * @property CarbonInterface|null $paid_at
 * @property CarbonInterface|null $failed_at
 * @property CarbonInterface|null $refunded_at
 * @property CarbonInterface $created_at
 * @property CarbonInterface $updated_at
 * @property-read Order $order
 */
class OrderPayment extends Model implements Auditable
{
    use FormatsMoney;
    use HasCommerceAudit;
    use HasOwner {
        scopeForOwner as baseScopeForOwner;
    }
    use HasOwnerScopeConfig;
    use HasUuids;
    use LogsCommerceActivity;
    use UsesOrdersConnection;

    protected static string $ownerScopeConfigKey = 'orders.owner';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'order_id',
        'gateway',
        'transaction_id',
        'amount',
        'currency',
        'status',
        'failure_reason',
        'metadata',
        'paid_at',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => PaymentStatus::Pending,
        'currency' => 'MYR',
    ];

    public function getTable(): string
    {
        return config('orders.database.tables.order_payments', 'order_payments');
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeForOwner(Builder $query, Model | string | null $owner = OwnerContext::CURRENT, bool $includeGlobal = false): Builder
    {
        /** @var Builder<static> $scoped */
        $scoped = $this->baseScopeForOwner($query, $owner, $includeGlobal);

        return $scoped;
    }

    // ─────────────────────────────────────────────────────────────
    // RELATIONSHIPS
    // ─────────────────────────────────────────────────────────────

    /**
     * @return BelongsTo<Order, OrderPayment>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    // ─────────────────────────────────────────────────────────────
    // STATUS HELPERS
    // ─────────────────────────────────────────────────────────────

    public function isPending(): bool
    {
        return $this->status === PaymentStatus::Pending;
    }

    public function isCompleted(): bool
    {
        return $this->status === PaymentStatus::Completed;
    }

    public function isFailed(): bool
    {
        return $this->status === PaymentStatus::Failed;
    }

    public function isRefunded(): bool
    {
        return $this->status === PaymentStatus::Refunded;
    }

    // ─────────────────────────────────────────────────────────────
    // MONEY HELPERS
    // ─────────────────────────────────────────────────────────────

    public function getFormattedAmount(): string
    {
        return $this->formatMoney($this->amount);
    }

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'status' => PaymentStatus::class,
            'metadata' => 'array',
            'paid_at' => 'immutable_datetime',
            'failed_at' => 'immutable_datetime',
            'refunded_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (OrderPayment $payment): void {
            if ($payment->amount < 0) {
                throw new InvalidArgumentException('Payment amount must be non-negative.');
            }

            $payment->currency = MoneyFormatter::normalizeCurrency($payment->currency);
            $payment->assertTransactionIdentityIsAvailable();
        });

        static::creating(function (OrderPayment $payment): void {
            if (blank($payment->order_id)) {
                throw new InvalidArgumentException('order_id is required.');
            }

            if (! (bool) config('orders.owner.enabled', false)) {
                $order = Order::query()->withoutOwnerScope()->findOrFail($payment->order_id);
            } else {
                $order = OwnerWriteGuard::findOrFailForOwner(Order::class, $payment->order_id);
            }

            if ($order->owner_type !== null && $order->owner_id !== null) {
                $payment->owner_type = $order->owner_type;
                $payment->owner_id = $order->owner_id;
            } else {
                $payment->owner_type = null;
                $payment->owner_id = null;
            }

            // Order accounting is single-currency: a nonzero receipt in another
            // currency cannot count toward the order balance. Normalize first so
            // aliases resolve to the canonical code before comparison.
            $paymentCurrency = MoneyFormatter::normalizeCurrency($payment->currency);
            $orderCurrency = MoneyFormatter::normalizeCurrency($order->currency);

            if ($paymentCurrency !== $orderCurrency && (int) $payment->amount !== 0) {
                throw new InvalidArgumentException(sprintf(
                    'Payment currency %s does not match the order currency %s.',
                    $paymentCurrency,
                    $orderCurrency,
                ));
            }

            $payment->currency = $paymentCurrency;
        });

        static::created(function (OrderPayment $payment): void {
            $payment->adjustPaidTotal(self::receivedAmount($payment->status, (int) $payment->amount));
        });

        static::updated(function (OrderPayment $payment): void {
            if (! $payment->wasChanged(['status', 'amount'])) {
                return;
            }

            $previous = self::receivedAmount($payment->getOriginal('status'), (int) $payment->getRawOriginal('amount'));
            $current = self::receivedAmount($payment->status, (int) $payment->amount);

            $payment->adjustPaidTotal($current - $previous);
        });

        static::deleted(function (OrderPayment $payment): void {
            $payment->adjustPaidTotal(-self::receivedAmount($payment->status, (int) $payment->amount));
        });

        static::updating(function (OrderPayment $payment): void {
            if ($payment->isDirty('order_id')) {
                throw new InvalidArgumentException('order_id is immutable after creation.');
            }

            $payment->currency = MoneyFormatter::normalizeCurrency($payment->currency);

            // A received receipt cannot be re-denominated into another
            // currency; its amount already counts toward the cached paid total.
            $wasReceived = self::paymentStatusWas($payment, PaymentStatus::Completed)
                || self::paymentStatusWas($payment, PaymentStatus::Refunded);

            if ($wasReceived && $payment->isDirty('currency')) {
                throw new InvalidArgumentException('currency is immutable for a received payment.');
            }

            // Resolve the parent order's accounting currency without changing
            // ownership. If the receipt is being completed (or carries a
            // nonzero amount) in a foreign currency, reject the write before
            // the cached paid total is touched.
            $order = Order::query()->withoutOwnerScope()->find($payment->order_id);

            if ($order instanceof Order) {
                $orderCurrency = MoneyFormatter::normalizeCurrency($order->currency);

                $becomingReceived = $payment->status === PaymentStatus::Completed
                    || $payment->status === PaymentStatus::Refunded;

                if ($payment->currency !== $orderCurrency
                    && ((int) $payment->amount !== 0 || $becomingReceived)) {
                    throw new InvalidArgumentException(sprintf(
                        'Payment currency %s does not match the order currency %s.',
                        $payment->currency,
                        $orderCurrency,
                    ));
                }
            }
        });
    }

    private static function receivedAmount(mixed $status, int $amount): int
    {
        if ($status instanceof PaymentStatus) {
            $status = $status->value;
        }

        return in_array($status, [PaymentStatus::Completed->value, PaymentStatus::Refunded->value], true)
            ? max(0, $amount)
            : 0;
    }

    private function adjustPaidTotal(int $delta): void
    {
        if ($delta === 0) {
            return;
        }

        $order = Order::query()->withoutOwnerScope()->find($this->order_id);

        if ($order instanceof Order
            && MoneyFormatter::normalizeCurrency($this->currency) === MoneyFormatter::normalizeCurrency($order->currency)) {
            app(OrderAccountingTotals::class)->adjust($this->order_id, 'paid_total', $delta);
        }
    }

    private static function paymentStatusWas(OrderPayment $payment, PaymentStatus $status): bool
    {
        $original = $payment->getOriginal('status');

        return $original === $status || $original === $status->value;
    }

    private function assertTransactionIdentityIsAvailable(): void
    {
        if ($this->transaction_id === null || mb_trim($this->transaction_id) === '') {
            return;
        }

        $query = static::query()
            ->where('order_id', $this->order_id)
            ->where('gateway', $this->gateway)
            ->where('transaction_id', $this->transaction_id);

        if ($this->exists) {
            $query->where($this->getKeyName(), '!=', $this->getKey());
        }

        if ($query->exists()) {
            throw new PaymentIdentityConflict(
                'A payment with this order, gateway, and transaction identity already exists.',
            );
        }
    }

    protected function performInsert(Builder $query)
    {
        try {
            return parent::performInsert($query);
        } catch (QueryException $e) {
            $this->convertIdentityConflict($e);
        }
    }

    protected function performUpdate(Builder $query)
    {
        try {
            return parent::performUpdate($query);
        } catch (QueryException $e) {
            $this->convertIdentityConflict($e);
        }
    }

    /**
     * Convert an insert/update race on the identity key into the same domain
     * exception the pre-check raises, instead of leaking a raw query error.
     */
    private function convertIdentityConflict(QueryException $e): never
    {
        if (
            $e instanceof UniqueConstraintViolationException
            && $this->transaction_id !== null
            && mb_trim($this->transaction_id) !== ''
        ) {
            throw new PaymentIdentityConflict(
                'A payment with this order, gateway, and transaction identity already exists.',
                previous: $e,
            );
        }

        throw $e;
    }
}
