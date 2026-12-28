<?php

declare(strict_types=1);

namespace AIArmada\Orders\Models;

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\CommerceSupport\Traits\FormatsMoney;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Orders\Enums\OrderItemStatus;
use AIArmada\Orders\Support\UsesOrdersConnection;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * @property string $id
 * @property string $order_id
 * @property string|null $purchasable_id
 * @property string|null $purchasable_type
 * @property string $name
 * @property string|null $sku
 * @property string|null $owner_id
 * @property string|null $owner_type
 * @property int $quantity
 * @property int $unit_price
 * @property int $discount_amount
 * @property int $tax_amount
 * @property int $total
 * @property string $currency
 * @property OrderItemStatus $status
 * @property CarbonInterface|null $shipped_at
 * @property CarbonInterface|null $delivered_at
 * @property CarbonInterface|null $returned_at
 * @property CarbonInterface|null $canceled_at
 * @property array<string, mixed>|null $options
 * @property array<string, mixed>|null $metadata
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Order $order
 */
class OrderItem extends Model implements Auditable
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
        'purchasable_id',
        'purchasable_type',
        'name',
        'sku',
        'quantity',
        'unit_price',
        'discount_amount',
        'tax_amount',
        'total',
        'currency',
        'options',
        'metadata',
    ];

    public function getAuditInclude(): array
    {
        return [
            'order_id',
            'owner_id',
            'owner_type',
            'purchasable_id',
            'purchasable_type',
            'name',
            'sku',
            'quantity',
            'unit_price',
            'discount_amount',
            'tax_amount',
            'total',
            'currency',
            'status',
            'shipped_at',
            'delivered_at',
            'returned_at',
            'canceled_at',
            'options',
            'metadata',
        ];
    }

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'quantity' => 1,
        'unit_price' => 0,
        'discount_amount' => 0,
        'tax_amount' => 0,
        'total' => 0,
        'status' => 'active',
    ];

    public function getTable(): string
    {
        return config('orders.database.tables.order_items', 'order_items');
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

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function purchasable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Calculate the line total based on quantity, price, discount, and tax.
     *
     * Negative inputs are rejected; a discount larger than the line subtotal
     * floors the goods portion at zero instead of producing a negative total.
     */
    public function calculateTotal(): int
    {
        if ($this->quantity < 0 || $this->unit_price < 0 || $this->discount_amount < 0 || $this->tax_amount < 0) {
            throw new InvalidArgumentException('Order item quantity, prices, discounts, and taxes cannot be negative.');
        }

        if ($this->quantity > 0 && $this->unit_price > intdiv(PHP_INT_MAX, $this->quantity)) {
            throw new InvalidArgumentException('Order item subtotal exceeds the supported integer range.');
        }

        $subtotal = $this->quantity * $this->unit_price;
        $afterDiscount = max(0, $subtotal - $this->discount_amount);

        if ($this->tax_amount > PHP_INT_MAX - $afterDiscount) {
            throw new InvalidArgumentException('Order item total exceeds the supported integer range.');
        }

        return $afterDiscount + $this->tax_amount;
    }

    public function getFormattedUnitPrice(): string
    {
        return $this->formatMoney($this->unit_price);
    }

    public function getFormattedTotal(): string
    {
        return $this->formatMoney($this->total);
    }

    protected static function booted(): void
    {
        static::creating(function (OrderItem $item): void {
            if (blank($item->order_id)) {
                throw new InvalidArgumentException('order_id is required.');
            }

            if (! OwnerScopeConfigFactory::fromConfig('orders.owner')->enabled) {
                $order = Order::query()->withoutOwnerScope()->findOrFail($item->order_id);
            } else {
                $owner = OwnerContext::resolve();
                $includeGlobal = OwnerScopeConfigFactory::fromConfig('orders.owner')->includeGlobal;
                $order = OwnerWriteGuard::findOrFailForOwner(Order::class, $item->order_id, $owner, $includeGlobal);
            }

            if ($order->owner_type !== null && $order->owner_id !== null) {
                $item->owner_type = $order->owner_type;
                $item->owner_id = $order->owner_id;
            } else {
                $item->owner_type = null;
                $item->owner_id = null;
            }

            $orderCurrency = MoneyFormatter::normalizeCurrency($order->currency);
            $itemCurrency = $item->getAttribute('currency');

            if ($itemCurrency === null || (is_string($itemCurrency) && mb_trim($itemCurrency) === '')) {
                $item->currency = $orderCurrency;

                return;
            }

            $normalizedItemCurrency = MoneyFormatter::normalizeCurrency($itemCurrency);

            if ($normalizedItemCurrency !== $orderCurrency) {
                throw new InvalidArgumentException('Order item currency must match the order currency.');
            }

            $item->currency = $orderCurrency;
        });

        static::saving(function (OrderItem $item): void {
            $item->total = $item->calculateTotal();
        });

        static::updating(function (OrderItem $item): void {
            if ($item->isDirty('order_id')) {
                throw new InvalidArgumentException('order_id is immutable after creation.');
            }

            if ($item->isDirty('currency')) {
                $order = Order::query()->withoutOwnerScope()->find($item->order_id);
                $orderCurrency = $order instanceof Order ? MoneyFormatter::normalizeCurrency($order->currency) : null;
                $item->currency = MoneyFormatter::normalizeCurrency($item->currency);

                if ($orderCurrency !== null && $item->currency !== $orderCurrency) {
                    throw new InvalidArgumentException('Order item currency must match the order currency.');
                }
            }

            $originalComponents = $item->getOriginal('metadata')['components'] ?? null;
            if ($originalComponents !== null && ($item->isDirty(['quantity', 'unit_price', 'discount_amount', 'tax_amount', 'currency'])
                || ($item->metadata['components'] ?? null) !== $originalComponents)) {
                throw new InvalidArgumentException('The purchased package composition, quantity, and prices are immutable.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_price' => 'integer',
            'discount_amount' => 'integer',
            'tax_amount' => 'integer',
            'total' => 'integer',
            'status' => OrderItemStatus::class,
            'shipped_at' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
            'returned_at' => 'immutable_datetime',
            'canceled_at' => 'immutable_datetime',
            'options' => 'array',
            'metadata' => 'array',
        ];
    }

    protected function getActivityLogName(): string
    {
        return 'orders';
    }
}
