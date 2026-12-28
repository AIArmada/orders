<?php

declare(strict_types=1);

namespace AIArmada\Orders\Features\Lifecycle\Actions;

use AIArmada\Addressing\Contracts\AddressAttachmentWriter;
use AIArmada\Addressing\Contracts\AddressNormalizer;
use AIArmada\Addressing\Contracts\AddressSnapshotWriter;
use AIArmada\Addressing\Contracts\AddressWriter;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Orders\Events\OrderCreated;
use AIArmada\Orders\Exceptions\OrderIntakeConflictException;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use AIArmada\Orders\States\Created;
use AIArmada\Orders\States\PendingPayment;
use AIArmada\Orders\Support\AssertsOrderOwnerBoundary;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

final readonly class CreateOrder
{
    use AssertsOrderOwnerBoundary;

    /**
     * @param  array<string, mixed>  $orderData
     * @param  array<array<string, mixed>>  $items
     * @param  array<string, mixed>|null  $billingAddress
     * @param  array<string, mixed>|null  $shippingAddress
     * @param  string|null  $intakeSource  Deduplication identity source (e.g. 'checkout', 'api')
     * @param  string|null  $intakeId  Deduplication identity
     */
    public function execute(
        array $orderData,
        array $items,
        ?array $billingAddress = null,
        ?array $shippingAddress = null,
        ?string $intakeSource = null,
        ?string $intakeId = null,
    ): Order {
        $this->assertOwnerBoundaryForCreation();

        if (($intakeSource === null) !== ($intakeId === null) || ($intakeSource !== null && (mb_trim($intakeSource) === '' || mb_trim((string) $intakeId) === ''))) {
            throw new InvalidArgumentException('Intake source and ID must be supplied together and must not be blank.');
        }

        $this->validateTotalsInvariant($orderData);
        $orderData['currency'] = $this->currency($orderData['currency'] ?? config('orders.currency.default', 'MYR'));

        foreach ($items as $itemData) {
            $this->validateItemData($itemData);
            $this->itemCurrency($itemData, $orderData['currency']);
        }

        $this->validateItemDiscountsFolded($orderData, $items);

        if ($intakeSource !== null && $intakeId !== null) {
            $existing = $this->findExistingIntake($intakeSource, $intakeId);

            if ($existing !== null) {
                $this->validateIntakeMatch($existing, $orderData);

                return $existing->fresh(['items', 'addresses']) ?? throw new RuntimeException('Existing intake order no longer exists.');
            }

            $lock = Cache::lock($this->intakeLockKey($intakeSource, $intakeId), 60);
            $lock->block(5);

            try {
                $existing = $this->findExistingIntake($intakeSource, $intakeId);

                if ($existing !== null) {
                    $this->validateIntakeMatch($existing, $orderData);
                    $lock->release();

                    return $existing->fresh(['items', 'addresses']) ?? throw new RuntimeException('Existing intake order no longer exists.');
                }

                $order = $this->createAfterValidation($orderData, $items, $billingAddress, $shippingAddress, $intakeSource, $intakeId);
            } catch (Throwable $exception) {
                $lock->release();

                throw $exception;
            }

            $connection = (new Order)->getConnection();

            if ($connection->transactionLevel() > 0) {
                $connection->afterCommit(static fn () => $lock->release());
                $connection->afterRollBack(static fn () => $lock->release());
            } else {
                $lock->release();
            }

            return $order;
        }

        return $this->createAfterValidation($orderData, $items, $billingAddress, $shippingAddress, $intakeSource, $intakeId);
    }

    /**
     * @param  array<string, mixed>  $orderData
     * @param  array<array<string, mixed>>  $items
     * @param  array<string, mixed>|null  $billingAddress
     * @param  array<string, mixed>|null  $shippingAddress
     */
    private function createAfterValidation(
        array $orderData,
        array $items,
        ?array $billingAddress,
        ?array $shippingAddress,
        ?string $intakeSource,
        ?string $intakeId,
    ): Order {
        $hasExplicitOrderNumber = isset($orderData['order_number'])
            && is_string($orderData['order_number'])
            && mb_trim($orderData['order_number']) !== '';

        if ($hasExplicitOrderNumber) {
            return $this->createInTransaction($orderData, $items, $billingAddress, $shippingAddress, $intakeSource, $intakeId);
        }

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                return $this->createInTransaction(
                    [...$orderData, 'order_number' => Order::generateOrderNumber()],
                    $items,
                    $billingAddress,
                    $shippingAddress,
                    $intakeSource,
                    $intakeId,
                );
            } catch (QueryException $e) {
                if ($attempt === 3 || ! $this->isOrderNumberDuplicate($e)) {
                    throw $e;
                }
            }
        }

        throw new RuntimeException('Order number generation exhausted its retry budget.');
    }

    private function intakeLockKey(string $intakeSource, string $intakeId): string
    {
        $owner = OwnerScopeConfigFactory::fromConfig('orders.owner')->enabled ? OwnerContext::resolve() : null;

        $scope = $owner instanceof Model
            ? $owner->getMorphClass() . ':' . $owner->getKey()
            : 'global';

        return 'orders-intake-' . sha1($scope . '|' . $intakeSource . '|' . $intakeId);
    }

    /**
     * Caller totals must be well-shaped: integer minor units, never negative,
     * and a zero grand total is only accepted when the discount covers the
     * subtotal, tax, and shipping (free orders). Positive grand totals are
     * engine-defined — the cart pipeline legitimately produces totals where
     * the grand is not the naive component sum — so no exact-sum check is
     * applied here; money movement stays bounded by the stored grand total
     * at payment time instead.
     *
     * @param  array<string, mixed>  $orderData
     */
    private function validateTotalsInvariant(array $orderData): void
    {
        $totals = [];

        foreach (['subtotal', 'discount_total', 'shipping_total', 'fee_total', 'tax_total', 'grand_total'] as $key) {
            $value = $this->coerceOrderInt($orderData[$key] ?? 0, "Order total {$key}");

            if ($value < 0) {
                throw new InvalidArgumentException("Order total {$key} cannot be negative.");
            }

            $totals[$key] = $value;
        }

        $remainingDiscount = $totals['discount_total'];
        $uncovered = false;

        foreach (['subtotal', 'tax_total', 'shipping_total', 'fee_total'] as $key) {
            if ($totals[$key] > $remainingDiscount) {
                $uncovered = true;

                break;
            }

            $remainingDiscount -= $totals[$key];
        }

        if ($totals['grand_total'] === 0 && $uncovered) {
            throw new InvalidArgumentException('Order totals are inconsistent: a zero grand_total requires discount_total to cover subtotal, tax_total, shipping_total, and fee_total.');
        }
    }

    /**
     * Item payloads are validated before any row is written so invalid input
     * fails fast without holding a transaction open.
     *
     * A blank name is accepted because cart and checkout lines may carry no
     * name; a missing or non-string name is rejected.
     *
     * @param  array<string, mixed>  $itemData
     */
    private function validateItemData(array $itemData): void
    {
        if (! isset($itemData['name']) || ! is_string($itemData['name'])) {
            throw new InvalidArgumentException('An order item name is required.');
        }

        if ($this->coerceOrderInt($itemData['quantity'] ?? 1, 'Order item quantity') < 1) {
            throw new InvalidArgumentException('Order item quantity must be at least 1.');
        }

        foreach (['unit_price', 'discount_amount', 'tax_amount'] as $key) {
            if ($this->coerceOrderInt($itemData[$key] ?? 0, "Order item {$key}") < 0) {
                throw new InvalidArgumentException("Order item {$key} cannot be negative.");
            }
        }
    }

    /**
     * Per-line discount_amount is an informational breakdown: the order-level
     * discount_total is authoritative (see OrderAdministration::recalculateTotals), so the
     * caller must have folded line discounts into it. Reject payloads where
     * the breakdown exceeds the folded total instead of silently dropping
     * the difference from the grand total.
     *
     * @param  array<string, mixed>  $orderData
     * @param  array<array<string, mixed>>  $items
     */
    private function validateItemDiscountsFolded(array $orderData, array $items): void
    {
        $lineDiscounts = 0;

        foreach ($items as $itemData) {
            $discount = $this->coerceOrderInt($itemData['discount_amount'] ?? 0, 'Order item discount_amount');
            if ($discount > PHP_INT_MAX - $lineDiscounts) {
                throw new InvalidArgumentException('Order line discounts exceed the supported integer range.');
            }

            $lineDiscounts += $discount;
        }

        $discountTotal = $this->coerceOrderInt($orderData['discount_total'] ?? 0, 'Order total discount_total');

        if ($lineDiscounts > $discountTotal) {
            throw new InvalidArgumentException('Order totals are inconsistent: sum of item discount_amount exceeds discount_total; fold line discounts into discount_total.');
        }
    }

    private function currency(mixed $value): string
    {
        if (! is_string($value) || mb_trim($value) === '') {
            throw new InvalidArgumentException('A valid order currency is required.');
        }

        $currency = MoneyFormatter::normalizeCurrency($value);

        if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw new InvalidArgumentException('A three-letter order currency code is required.');
        }

        return $currency;
    }

    /** @param array<string, mixed> $itemData */
    private function itemCurrency(array $itemData, string $orderCurrency): string
    {
        $currency = $this->currency($itemData['currency'] ?? $orderCurrency);

        if ($currency !== $this->currency($orderCurrency)) {
            throw new InvalidArgumentException('Order item currency must match the order currency.');
        }

        return $currency;
    }

    private function coerceOrderInt(mixed $value, string $field): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', mb_trim($value)) === 1) {
            $digits = mb_ltrim(mb_trim($value), '-0');
            $limit = str_starts_with(mb_trim($value), '-') ? mb_substr((string) PHP_INT_MIN, 1) : (string) PHP_INT_MAX;

            if (mb_strlen($digits) > mb_strlen($limit) || (mb_strlen($digits) === mb_strlen($limit) && strcmp($digits, $limit) > 0)) {
                throw new InvalidArgumentException("{$field} exceeds the supported integer range.");
            }

            return (int) $value;
        }

        throw new InvalidArgumentException("{$field} must be an integer.");
    }

    /**
     * @param  array<string, mixed>  $orderData
     * @param  array<array<string, mixed>>  $items
     * @param  array<string, mixed>|null  $billingAddress
     * @param  array<string, mixed>|null  $shippingAddress
     */
    private function createInTransaction(
        array $orderData,
        array $items,
        ?array $billingAddress,
        ?array $shippingAddress,
        ?string $intakeSource,
        ?string $intakeId,
    ): Order {
        $orderKey = (new Order)->getConnection()->transaction(function () use ($orderData, $items, $billingAddress, $shippingAddress, $intakeSource, $intakeId): string {
            try {
                $order = (new Order)->getConnection()->transaction(fn (): Order => $this->makeOrder($orderData, $intakeSource, $intakeId));
            } catch (UniqueConstraintViolationException $e) {
                if ($intakeSource !== null && $intakeId !== null) {
                    $existing = $this->findExistingIntake($intakeSource, $intakeId);

                    if ($existing !== null) {
                        $this->validateIntakeMatch($existing, $orderData);

                        return (string) $existing->getKey();
                    }
                }

                throw $e;
            }

            foreach ($items as $itemData) {
                $this->insertItem($order, $itemData);
            }

            if ($billingAddress !== null) {
                $this->attachAddress($order, $billingAddress, 'billing');
            }

            if ($shippingAddress !== null) {
                $this->attachAddress($order, $shippingAddress, 'shipping');
            }

            $order->status->transitionTo(PendingPayment::class);

            $this->afterCommitInOwner($order, static function () use ($order): void {
                event(new OrderCreated($order));
            });

            return (string) $order->getKey();
        });

        return Order::query()->with(['items', 'addresses'])->findOrFail($orderKey);
    }

    /** @param array<string, mixed> $orderData */
    private function makeOrder(array $orderData, ?string $intakeSource, ?string $intakeId): Order
    {
        $order = new Order([
            'order_number' => $orderData['order_number'] ?? Order::generateOrderNumber(),
            'intake_source' => $intakeSource,
            'intake_id' => $intakeId,
            'status' => Created::class,
            'customer_id' => $orderData['customer_id'] ?? null,
            'customer_type' => $orderData['customer_type'] ?? null,
            'subtotal' => $orderData['subtotal'] ?? 0,
            'discount_total' => $orderData['discount_total'] ?? 0,
            'shipping_total' => $orderData['shipping_total'] ?? 0,
            'fee_total' => $orderData['fee_total'] ?? 0,
            'tax_total' => $orderData['tax_total'] ?? 0,
            'grand_total' => $orderData['grand_total'] ?? 0,
            'currency' => $orderData['currency'] ?? config('orders.currency.default', 'MYR'),
            'notes' => $orderData['notes'] ?? null,
            'metadata' => $orderData['metadata'] ?? null,
        ]);

        $ownerConfig = OwnerScopeConfigFactory::forModelClass(Order::class);

        if ($ownerConfig->enabled) {
            $owner = OwnerContext::resolveConfigured($ownerConfig);

            if ($owner !== null) {
                $order->setAttribute($ownerConfig->ownerTypeColumn, $owner->getMorphClass());
                $order->setAttribute($ownerConfig->ownerIdColumn, $owner->getKey());
            }
        }

        $order->save();

        return $order;
    }

    /** @param array<string, mixed> $orderData */
    private function validateIntakeMatch(Order $existing, array $orderData): void
    {
        $matches = [
            mb_trim((string) $existing->customer_id) === mb_trim((string) ($orderData['customer_id'] ?? '')),
            mb_trim((string) $existing->customer_type) === mb_trim((string) ($orderData['customer_type'] ?? '')),
            $existing->subtotal === (int) ($orderData['subtotal'] ?? 0),
            $existing->discount_total === (int) ($orderData['discount_total'] ?? 0),
            $existing->shipping_total === (int) ($orderData['shipping_total'] ?? 0),
            $existing->fee_total === (int) ($orderData['fee_total'] ?? 0),
            $existing->tax_total === (int) ($orderData['tax_total'] ?? 0),
            $existing->grand_total === (int) ($orderData['grand_total'] ?? 0),
            MoneyFormatter::normalizeCurrency($existing->currency) === $this->currency($orderData['currency'] ?? config('orders.currency.default', 'MYR')),
        ];

        if (in_array(false, $matches, true)) {
            throw OrderIntakeConflictException::duplicate(
                (string) $existing->intake_source,
                (string) $existing->intake_id,
            );
        }
    }

    private function isOrderNumberDuplicate(QueryException $e): bool
    {
        if (! $e instanceof UniqueConstraintViolationException) {
            return false;
        }

        $message = mb_strtolower($e->getMessage());

        return str_contains($message, 'order_number')
            || str_contains($message, 'orders_order_number_unique');
    }

    /**
     * Normalize address fields through the canonical addressing package.
     * Contact fields are retained in address metadata because Address only owns postal fields.
     *
     * @param  array<string, mixed>  $addressData
     * @return array<string, mixed>
     */
    private function normalizeAddressData(array $addressData): array
    {
        $normalized = app(AddressNormalizer::class)->normalize($addressData);

        /** @var array<string, mixed> $modelAttributes */
        $modelAttributes = $normalized->toModelAttributes();

        return array_merge($addressData, array_intersect_key($modelAttributes, array_flip([
            'country_id',
            'state_id',
            'city_id',
            'label',
            'line1',
            'line2',
            'line3',
            'city',
            'state',
            'postcode',
            'country',
            'country_code',
            'formatted_address',
            'latitude',
            'longitude',
            'components',
            'metadata',
            'google_maps_url',
            'navigation_links',
            'google_place_id',
            'google_feature_id',
            'google_cid',
            'google_entity_id',
        ])));
    }

    /**
     * @param  array<string, mixed>  $itemData
     */
    public function addItem(Order $order, array $itemData): OrderItem
    {
        $this->validateItemData($itemData);

        return $order->getConnection()->transaction(function () use ($order, $itemData): OrderItem {
            $locked = $this->lockEditableOrder($order);
            $item = $this->insertItem($locked, $itemData);
            $order->unsetRelation('items');

            return $item;
        });
    }

    /** @param array<string, mixed> $itemData */
    private function insertItem(Order $order, array $itemData): OrderItem
    {
        return $order->items()->create([
            'purchasable_id' => $itemData['purchasable_id'] ?? null,
            'purchasable_type' => $itemData['purchasable_type'] ?? null,
            'name' => $itemData['name'],
            'sku' => $itemData['sku'] ?? null,
            'quantity' => $this->coerceOrderInt($itemData['quantity'] ?? 1, 'Order item quantity'),
            'unit_price' => $this->coerceOrderInt($itemData['unit_price'] ?? 0, 'Order item unit_price'),
            'discount_amount' => $this->coerceOrderInt($itemData['discount_amount'] ?? 0, 'Order item discount_amount'),
            'tax_amount' => $this->coerceOrderInt($itemData['tax_amount'] ?? 0, 'Order item tax_amount'),
            'currency' => $this->itemCurrency($itemData, $order->currency),
            'options' => $itemData['options'] ?? null,
            'metadata' => $itemData['metadata'] ?? null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $addressData
     */
    public function addAddress(Order $order, array $addressData, string $type): void
    {
        $order->getConnection()->transaction(function () use ($order, $addressData, $type): void {
            $locked = $this->lockEditableOrder($order);
            $this->attachAddress($locked, $addressData, $type);
            $order->unsetRelation('addresses');
            $order->unsetRelation('addressAttachments');
        });
    }

    /** @param array<string, mixed> $addressData */
    private function attachAddress(Order $order, array $addressData, string $type): void
    {
        if (! in_array($type, ['billing', 'shipping'], true)) {
            throw new InvalidArgumentException('Order address type must be billing or shipping.');
        }

        $addressData = $this->normalizeAddressData($addressData);
        $firstName = $addressData['first_name'] ?? null;
        $lastName = $addressData['last_name'] ?? null;

        if ($firstName === null && isset($addressData['name'])) {
            $nameParts = explode(' ', mb_trim($addressData['name']), 2);
            $firstName = $nameParts[0];
            $lastName = $nameParts[1] ?? '';
        }

        $country = $addressData['country_code'] ?? $addressData['country'] ?? 'MY';

        if (! is_string($country) || preg_match('/^[A-Za-z]{2}$/', $country) !== 1) {
            throw new InvalidArgumentException('A two-letter country code is required for an order address.');
        }

        $metadata = is_array($addressData['metadata'] ?? null) ? $addressData['metadata'] : [];
        $contactMetadata = $metadata[Order::ADDRESS_CONTACT_METADATA_KEY] ?? [];
        $metadata[Order::ADDRESS_CONTACT_METADATA_KEY] = array_merge(
            is_array($contactMetadata) ? $contactMetadata : [],
            [
                'first_name' => $firstName ?? '',
                'last_name' => $lastName ?? '',
                'company' => $addressData['company'] ?? null,
                'phone' => $addressData['phone'] ?? null,
                'email' => $addressData['email'] ?? null,
            ],
        );

        $addressId = app(AddressWriter::class)->execute([
            ...array_intersect_key($addressData, array_flip([
                'country_id',
                'state_id',
                'city_id',
                'label',
                'line1',
                'line2',
                'line3',
                'city',
                'state',
                'postcode',
                'country',
                'country_code',
                'formatted_address',
                'latitude',
                'longitude',
                'components',
                'google_maps_url',
                'navigation_links',
                'google_place_id',
                'google_feature_id',
                'google_cid',
                'google_entity_id',
            ])),
            'country_code' => mb_strtoupper($country),
            'metadata' => $metadata,
        ], []);

        app(AddressAttachmentWriter::class)->attach(
            addressId: $addressId,
            addressableType: $order->getMorphClass(),
            addressableId: (string) $order->getKey(),
            type: $type,
            isPrimary: true,
            label: is_string($addressData['label'] ?? null) ? $addressData['label'] : null,
        );

        $order->unsetRelation('addresses');
        $order->unsetRelation('addressAttachments');

        if (config('orders.address_snapshots.enabled', false)) {
            app(AddressSnapshotWriter::class)->execute(
                snapshotableType: $order->getMorphClass(),
                snapshotableId: $order->getKey(),
                address: $addressId,
                reason: 'order_' . $type,
            );
        }
    }

    private function lockEditableOrder(Order $order): Order
    {
        $this->assertOwnerBoundaryForMutation($order, __METHOD__);
        $locked = $order->newQuery()->lockForUpdate()->whereKey($order->getKey())->firstOrFail();
        $this->assertOwnerBoundaryForMutation($locked, __METHOD__);

        if (! $locked->canBeModified() || $locked->payments()->exists()) {
            throw new LogicException('Only unpaid editable orders can change items or addresses.');
        }

        return $locked;
    }

    private function findExistingIntake(string $intakeSource, string $intakeId): ?Order
    {
        return Order::query()
            ->forOwner(includeGlobal: false)
            ->where('intake_source', $intakeSource)
            ->where('intake_id', $intakeId)
            ->first();
    }

    private function assertOwnerBoundaryForCreation(): void
    {
        if (! OwnerScopeConfigFactory::fromConfig('orders.owner')->enabled) {
            return;
        }

        OwnerContext::assertResolvedOrExplicitGlobal(
            OwnerContext::resolve(),
            'Owner context is required for order creation when orders owner mode is enabled. Use OwnerContext::withOwner($owner, ...) or OwnerContext::withOwner(null, ...) for explicit global operations.',
        );
    }
}
