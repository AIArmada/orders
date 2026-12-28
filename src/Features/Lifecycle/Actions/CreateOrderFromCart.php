<?php

declare(strict_types=1);

namespace AIArmada\Orders\Features\Lifecycle\Actions;

use AIArmada\Cart\Cart;
use AIArmada\Cart\Contracts\BuyablePriceResolver;
use AIArmada\Cart\Models\CartItem;
use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\CommerceSupport\Contracts\Buyable;
use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\CommerceSupport\Support\CompositeComponents;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Support\CartLineSnapshot;
use Akaunting\Money\Currency;
use Akaunting\Money\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use InvalidArgumentException;

final readonly class CreateOrderFromCart
{
    public function __construct(
        private CreateOrder $createOrder,
    ) {}

    /**
     * @param  array<string, mixed>|null  $billingAddress
     * @param  array<string, mixed>|null  $shippingAddress
     * @param  string|null  $intakeSource  Deduplication identity source
     * @param  string|null  $intakeId  Deduplication identity
     * @param  string|null  $sessionId  Checkout/session identifier for order metadata
     */
    public function execute(
        Cart | CartManagerInterface $cart,
        Model $customer,
        ?array $billingAddress = null,
        ?array $shippingAddress = null,
        ?string $intakeSource = null,
        ?string $intakeId = null,
        ?string $sessionId = null,
    ): Order {
        $cart = $cart instanceof CartManagerInterface ? $cart->getCurrentCart() : $cart;
        $customer = $this->resolveCustomer($customer);

        $items = [];
        $lineSubtotal = 0;
        $lineDiscount = 0;
        $lineTax = 0;

        foreach ($cart->getItems() as $cartItem) {
            $line = CartLineSnapshot::fromArray($cartItem->toArray());
            if ($line->hasComponents()) {
                $this->assertCurrentPackage($cart, $line);
            }

            $amounts = $this->lineAmounts($cartItem);
            $lineSubtotal += $amounts['subtotal'];
            $lineDiscount += $amounts['discount'];
            $lineTax += $amounts['tax'];

            $metadata = $cartItem->getAttribute('metadata');
            $metadata = is_array($metadata) ? $metadata : $cartItem->getLineItemMetadata();

            $items[] = [
                'purchasable_id' => $line->purchasableId ?? $cartItem->getLineItemId(),
                'purchasable_type' => $line->purchasableType,
                'name' => $cartItem->getLineItemName(),
                'sku' => $line->sku ?? $cartItem->getLineItemSku(),
                'quantity' => $cartItem->getLineItemQuantity(),
                'unit_price' => $amounts['unit_price'],
                'discount_amount' => $amounts['discount'],
                'tax_amount' => $amounts['tax'],
                'currency' => $line->currency,
                'options' => $cartItem->getAttribute('options'),
                'metadata' => $line->orderItemMetadata($metadata),
            ];
        }

        $pricing = $cart->getPricingResult();
        $cartDiscount = $pricing->discountTotal(includeAttached: false);
        $shippingTotal = $pricing->shippingTotal();
        $cartTotal = $pricing->total();
        $cartTax = $pricing->taxTotal(includeAttached: false);
        $orderDiscount = $lineDiscount + $cartDiscount;
        $orderTax = $lineTax + $cartTax;
        $feeTotal = max(0, $cartTotal - ($lineSubtotal - $orderDiscount + $orderTax + $shippingTotal));

        $orderData = [
            'customer_id' => $customer->getKey(),
            'customer_type' => $customer->getMorphClass(),
            'subtotal' => $lineSubtotal,
            'discount_total' => $orderDiscount,
            'shipping_total' => $shippingTotal,
            'fee_total' => $feeTotal,
            'tax_total' => $orderTax,
            'grand_total' => $cartTotal,
            'currency' => $cart->getMetadata('currency', config('orders.currency.default', 'MYR')),
            'metadata' => [
                'cart_id' => $cart->getId(),
                'session_id' => $sessionId,
            ],
        ];

        if (array_any($items, fn (array $item): bool => isset($item['metadata']['components']))) {
            $this->allocateCartCharges($items, $orderData['currency'], $cartDiscount, $cartTax);
        }

        return $this->createOrder->execute($orderData, $items, $billingAddress, $shippingAddress, $intakeSource, $intakeId);
    }

    /**
     * @return array{unit_price: int, subtotal: int, pre_tax: int, discount: int, tax: int}
     */
    private function lineAmounts(CartItem $item): array
    {
        $quantity = $item->getLineItemQuantity();
        $unitPrice = $item->getRawPriceWithoutConditions();
        $subtotal = $unitPrice * $quantity;

        $preTaxItem = $item;

        foreach ($item->getConditions() as $condition) {
            if ($condition->getType() === 'tax') {
                $preTaxItem = $preTaxItem->removeCondition($condition->getName());
            }
        }

        $preTax = $preTaxItem->getRawSubtotal();
        $tax = max(0, $item->getRawSubtotal() - $preTax);

        return [
            'unit_price' => $unitPrice,
            'subtotal' => $subtotal,
            'pre_tax' => $preTax,
            'discount' => max(0, $subtotal - $preTax),
            'tax' => max(0, $tax),
        ];
    }

    /** @param list<array<string, mixed>> $items */
    private function allocateCartCharges(array &$items, string $currency, int $discount, int $tax): void
    {
        $currency = new Currency($currency);
        $bases = array_map(fn (array $item): int => max(0, (int) $item['quantity'] * (int) $item['unit_price'] - (int) $item['discount_amount']), $items);
        foreach (['discount_amount' => $discount, 'tax_amount' => $tax] as $key => $amount) {
            $eligible = array_filter($bases, fn (int $base, int $index): bool => $base > 0
                && ($key !== 'tax_amount' || ($items[$index]['metadata']['is_taxable'] ?? true)), ARRAY_FILTER_USE_BOTH);
            if ($amount <= 0 || $eligible === []) {
                continue;
            }

            $shares = new Money($amount, $currency, false)->allocate($eligible);
            foreach (array_keys($eligible) as $position => $index) {
                $allocated = (int) $shares[$position]->getAmount();
                $items[$index][$key] += $allocated;
                if ($key === 'discount_amount') {
                    $bases[$index] = max(0, $bases[$index] - $allocated);
                }
            }
        }
    }

    private function assertCurrentPackage(Cart $cart, CartLineSnapshot $line): void
    {
        $type = $line->purchasableType ?? '';
        $class = Relation::getMorphedModel($type) ?? $type;
        $package = is_a($class, Model::class, true) && is_a($class, Buyable::class, true)
            ? $class::query()->find($line->purchasableId)
            : null;

        if (! $package instanceof Buyable || ! $package->canBePurchased($line->quantity)) {
            throw new InvalidArgumentException('The composite package is unavailable. Review the cart before creating the order.');
        }

        $attributes = $package->getBuyableAttributes();
        $components = CompositeComponents::read($attributes['components'] ?? null);
        if ($components !== $line->components || $package->getBuyableCurrency() !== $line->currency
            || (bool) ($attributes['is_taxable'] ?? true) !== $line->isTaxable
            || (string) ($attributes['tax_class'] ?? '') !== (string) $line->taxClass) {
            throw new InvalidArgumentException('The composite package has changed. Review the cart before creating the order.');
        }

        $context = ['currency' => $line->currency];
        foreach (['customer_id', 'customer_type'] as $key) {
            $value = $cart->getMetadata($key);
            if (is_string($value) || is_int($value)) {
                $context[$key] = $value;
            }
        }

        $price = app()->bound(BuyablePriceResolver::class)
            ? app(BuyablePriceResolver::class)->resolve($package, $line->quantity, $context)->unitPrice
            : $package->getBuyablePrice();

        if ($price !== $line->unitPrice) {
            throw new InvalidArgumentException('The composite package price has changed. Review the cart before creating the order.');
        }
    }

    private function resolveCustomer(Model $customer): Model
    {
        $callback = [$customer::class, 'ownerScopeConfig'];

        if (! method_exists($customer, 'ownerScopeConfig')) {
            return $customer;
        }

        if (! is_callable($callback)) {
            throw new InvalidArgumentException('Customer ownership configuration must be callable.');
        }

        $ownerScopeConfig = $callback();

        if (! $ownerScopeConfig instanceof OwnerScopeConfig || ! $ownerScopeConfig->enabled) {
            return $customer;
        }

        $customerId = $customer->getKey();

        if (! is_int($customerId) && ! is_string($customerId)) {
            throw new InvalidArgumentException('A customer with a scalar key is required.');
        }

        return OwnerWriteGuard::findOrFailForOwner(
            $customer::class,
            $customerId,
            OwnerContext::CURRENT,
            $ownerScopeConfig->includeGlobal,
        );
    }
}
