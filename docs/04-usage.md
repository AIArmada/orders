---
title: Usage
---

# Usage Guide

## Canonical API: Actions

The canonical orchestration surface is the `Actions` tree. Prefer these over direct service calls:

### Creating Orders

```php
use AIArmada\Orders\Features\Lifecycle\Actions\CreateOrder;
use AIArmada\Orders\Features\Lifecycle\Actions\CreateOrderFromCart;

// Basic creation — $orderData and $items are both required
$order = app(CreateOrder::class)->execute(
    orderData: [
        'currency' => 'MYR',
        'notes' => 'Customer special instructions',
    ],
    items: [
        [
            'name' => 'Product Name',
            'sku' => 'SKU-001',
            'quantity' => 2,
            'unit_price' => 9900, // cents
        ],
    ],
);

// From cart — the second argument is the customer Eloquent model
$cart = app(\AIArmada\Cart\Runtime\CartManagerInterface::class)->getCurrentCart();

$order = app(CreateOrderFromCart::class)->execute(
    cart: $cart,
    customer: $customer,
    intakeSource: 'checkout',
    intakeId: $sessionId,
);
```

Cart lines are recorded tax-exclusive: `unit_price` is the base line price, `discount_amount` carries reductions, and `tax_amount` carries both item-level tax conditions and the line's share of cart-level tax. The order aggregate stores the same breakdown, including positive cart fees and surcharges in `fee_total`, so `subtotal - discount_total + fee_total + tax_total + shipping_total` matches `grand_total` for condition-driven carts. Recalculating editable order totals preserves `fee_total`. Checkout sessions keep their frozen tax snapshot and allocate it to order lines the same way.

### Durable Intake Identity

Prevent duplicate orders from retries and concurrent submissions using intake identity. Pass `intakeSource` and `intakeId` to make order creation idempotent:

```php
use AIArmada\Orders\Features\Lifecycle\Actions\CreateOrder;

// Idempotent creation — same intake identity returns the existing order
$order = app(CreateOrder::class)->execute(
    orderData: [
        'currency' => 'MYR',
        'subtotal' => 5000,
        'grand_total' => 5000,
    ],
    items: $items,
    intakeSource: 'checkout',
    intakeId: 'sess_abc123',
);

// Exact retry — returns the same order, no duplicate
$retry = app(CreateOrder::class)->execute(
    orderData: [
        'currency' => 'MYR',
        'subtotal' => 5000,
        'grand_total' => 5000,
    ],
    items: $items,
    intakeSource: 'checkout',
    intakeId: 'sess_abc123',
);

assert($retry->id === $order->id); // Same order
```

**Intake identity guarantees:**

- **Same intake (source + id) returns the existing order.** Items, addresses, and relationships are loaded on the returned model.
- **Database-level unique constraint** on `(owner_type, owner_id, intake_source, intake_id)` prevents concurrent duplicates.
- **The intake lock is held until the caller's outer transaction commits.** A retry that joins the same outer transaction sees the pending row; another process waits for the commit before checking again.
- **Without intake identity,** each call creates a new order.
- **Different source with same id** creates separate orders (e.g., `checkout` vs `api` with same session id).

The Checkout `CreateOrderStep` uses `intakeSource: 'checkout'` with the session id as `intakeId`.

### Payment & Refunds

```php
use AIArmada\Orders\Features\Payments\Actions\RegisterOrderPayment;
use AIArmada\Orders\Features\Payments\Actions\RegisterOrderRefund;

// Confirm payment
app(RegisterOrderPayment::class)->execute(
    order: $order,
    transactionId: 'txn_abc123',
    gateway: 'stripe',
    amount: 9900, // cents - partial payments supported
);

// Process refund
app(RegisterOrderRefund::class)->execute(
    order: $order,
    amount: 5000, // cents
    transactionId: 'ref_xyz789',
    reason: 'Customer requested refund',
);

// Attribute the whole refund to one specific received payment instead
// (rejected when the payment cannot cover the amount)
app(RegisterOrderRefund::class)->execute(
    order: $order,
    amount: 5000,
    transactionId: 'ref_xyz790',
    reason: 'Refund the card receipt',
    payment: $payment,
);
```

> **info**
> `RegisterOrderRefund::execute()` declares `amount`, then `transactionId`, then
> `reason`. Keep that order or use the named arguments shown above.

Refunds are bounded by money actually received on two dimensions: the order's
remaining refundable amount (`paid_total` minus settled minus pending refunds)
and each referenced payment's own remaining amount. A refund larger than one
receipt splits FIFO across the payments that received money — for example two
5,000 receipts and a 7,000 refund reserve 5,000 on the first receipt and 2,000
on the second. Only payments actually received (status `Completed` or
`Refunded`) fund refunds, and there is no grand-total fallback: an order that
never received money has nothing to refund. Each allocation row carries the
request identity in `allocation_key`; the provider refund id lands in
`transaction_id` when the refund completes.

`RegisterOrderRefund::createPending()` returns one pending refund per allocated
payment (`list<OrderRefund>`); a retry with the same transaction id returns the
existing reservations, and a failed request stays failed.

> **warning**
> Child records are bound to the order they were created against: `order_id`
> (all child models) and `payment_id` (refunds) are immutable after creation,
> and a refund payment must belong to the same order. The parent's accounting
> `currency` is immutable after creation too. Attempting either change throws
> `InvalidArgumentException` before any write, so cached totals stay
> untouched. See the [API Reference](06-api-reference.md) for the full
> contract.

**Partial payments:** each accepted payment is recorded for its actual amount and fires `OrderPaid` per receipt, but the order stays `PendingPayment` until the accepted completed payments cover the stored total. Only the payment that clears the balance transitions the order to `Processing`, stamps `paid_at`, and stages fulfillment; earlier partials stage nothing. New payment identities are accepted only while the order can receive payment (`Created` / `PendingPayment`); replays of a recorded `(gateway, transaction_id)` identity stay idempotent, and a payment above the outstanding balance is rejected. See the [state machine](05-state-machine.md) for the full contract.

### Cancellation & Completion

```php
use AIArmada\Orders\Contracts\OrderFulfillment;

// Cancel
app(OrderFulfillment::class)->cancel(
    orderId: (string) $order->getKey(),
    reason: 'Customer requested cancellation',
    canceledBy: (string) auth()->id(),
);

// Complete (marks as completed)
app(OrderFulfillment::class)->complete((string) $order->getKey());
```

Cancelling an order that has received money reserves its remaining refundable balance as pending refunds in the same transaction: `RegisterOrderRefund::createCancellationReservations()` allocates across the completed payments in FIFO order, never beyond each payment's own remaining amount and never more than total paid minus settled and pending refunds. Reservations use the stable identity `cancel:{order}:{payment}` in `allocation_key`, so retried or concurrent cancellations cannot double-reserve; never-paid orders reserve nothing. See the [state machine](05-state-machine.md) for the transition contract.

### Deleting Orders (Prefer Cancel/Refund)

Prefer `OrderFulfillment::cancel()` / `OrderRefunds::processRefund()` over deleting. `Order::delete()` refuses paid or final orders with a `LogicException`; pass `delete(force: true)` only for an explicit administrative retention override. Deletes run in a transaction that removes items, payments, refunds, and notes and detaches addresses.

```php
use AIArmada\Orders\Models\Order;

$order->delete(); // throws on paid/final orders
$order->delete(force: true); // admin retention override only
```

## Public contracts

Inject the relevant contract instead of importing an internal feature action. Order intake accepts scalar identifiers and returns an immutable `OrderIntakeData` snapshot.

| Contract | Operations |
| --- | --- |
| `OrderServiceInterface` | Create from supplied data or a cart ID; find an order snapshot |
| `OrderPaymentConfirmation` | Confirm payments, reconcile checkout payments, settle the outstanding balance |
| `OrderRefunds` | Process and reserve refunds, claim submission, complete or fail reservations |
| `OrderFulfillment` | Ship, confirm delivery, complete, cancel and confirm free orders |
| `OrderAdministration` | Create drafts, edit notes and delete eligible unpaid drafts |
| `OrderMetadataWriter` | Merge metadata under a row lock |
| `OrderNotes` | Add, edit and remove notes |
| `OrderDocuments` | Issue persisted invoices and receipts |

### Confirming free orders

```php
use AIArmada\Orders\Contracts\OrderFulfillment;

app(OrderFulfillment::class)->confirmFree((string) $order->getKey());
```

Use this only for orders with `grand_total <= 0` and `paid_total === 0`. Paid, partially paid, and balance-owing Processing orders are rejected with `InvalidArgumentException`; held, canceled, or failed orders throw the `OrderNotAwaitingPayment` subclass. On success the order moves to Processing and stock deduction is scheduled after commit; no payment record, `paid_at`, or `OrderPaid` event is produced. See the [state machine](05-state-machine.md) for the full contract and known limitations.

## Working with Models Directly

### Query Orders

```php
use AIArmada\Orders\Models\Order;

// Get orders for current owner (multi-tenant)
$orders = Order::query()
    ->forOwner(includeGlobal: false)
    ->with(['items', 'payments'])
    ->latest()
    ->paginate();

// Get specific order
$order = Order::query()
    ->forOwner()
    ->with(['items', 'payments', 'refunds', 'orderNotes', 'addresses'])
    ->findOrFail($orderId);
```

`Order` has no `billingAddress` / `shippingAddress` relations. Use the
`addresses` relation plus `primaryAddress('billing')` / `primaryAddress('shipping')`
from the `HasAddresses` trait, or `addressesOfType('billing')`.

### Check Order State

```php
use AIArmada\Orders\States\PendingPayment;
use AIArmada\Orders\States\Processing;

// Check specific state
if ($order->status instanceof PendingPayment) {
    // Handle pending payment
}

// Check if order can be modified
if ($order->status->canModify()) {
    // Allow modifications
}

// Check if order can be canceled
if ($order->status->canCancel()) {
    // Show cancel button
}

// Check if order is in final state
if ($order->status->isFinal()) {
    // No more transitions possible
}
```

### Money Formatting

```php
// Format currency values
echo $order->getFormattedSubtotal();    // "MYR 99.00"
echo $order->getFormattedGrandTotal();  // "MYR 119.00"

// Check payment status
if ($order->isPaid()) {
    // Order has been paid
}

if ($order->isFullyPaid()) {
    // Total payments >= grand total
}
```

Order intake and item administration enforce a single accounting currency. Equivalent currency aliases are normalized before validation and idempotent replay; mismatched line currencies are rejected.

### Cached payment/refund totals

`paid_total`, `refunded_total`, and `pending_refunded_total` are cached on the order so balance checks (`getTotalPaid()`, `getTotalRefunded()`, `getRemainingRefundable()`, `getBalanceDue()`, `isFullyPaid()`) never fan out into per-relation sums. The caches are the single source of truth for reads and are kept in sync by `OrderPayment`/`OrderRefund` model events — every write path (transitions, actions, and direct creates) flows through them, so do not assign these columns manually. Recalculate editable, unpaid order totals through `OrderAdministration::recalculateTotals()`. The action uses ex-tax subtotals, validates folded line discounts and floors the grand total at zero.

### Package unit refunds

Pass the received return ID as `metadata['return_authorization_id']` when registering or reserving a package refund. Orders verifies the return with Shipping and records the order item ID and 1-based unit ordinal on every payment allocation. The refund equals the unit's share of the order line's net merchandise amount plus allocated tax. Remainder minor units go to the earliest ordinals. Outbound shipping stays outside the package unit amount and continues through the existing order refund flow.

A unit can have one pending refund request at a time. Replaying the same request key reuses its allocations. If some payment allocations settle and others fail, a new request may refund the remaining amount after the first request has settled or failed. Once the unit amount has been refunded in full, further requests are rejected.


> **info**
> Order payment and refund accounting is single-currency. Every order has one explicit accounting currency (`currency`), and only receipts/refunds whose currency matches it can count toward `paid_total`, `refunded_total`, or `pending_refunded_total`. A receipt or refund in another currency is rejected on creation, update, and status completion; a received receipt cannot be re-denominated. Cross-currency settlement is outside this API unless an explicit conversion model is added later. Currency codes are normalized through `MoneyFormatter::normalizeCurrency()` before comparison.
>
> The order accounting currency itself becomes immutable the moment the order
> row is created. Changing `currency` through `update()`, `save()`, `fill()`,
> or `forceFill()` throws `InvalidArgumentException` — before the first
> receipt, and regardless of items, pending payment rows, or pending refund
> reservations — so historical receipts and refunds are never relabelled.
> Submitted codes are normalized on write (`myr` and `RM` become `MYR`); an
> edit that normalizes to the recorded code is accepted as a no-op. To
> re-denominate an order that never received money, cancel or delete it and
> create a new order in the correct currency.

## Fulfillment & Addresses

Orders are carrier-agnostic: pass an explicit carrier string to `ship()` — no carrier is hardcoded. `ship()` runs the `ShipmentCreated` transition, which records the carrier and tracking number in order metadata. Carrier API operations go through the `AIArmada\Orders\Contracts\FulfillmentHandler` contract, which the shipping package binds in the container when installed.

```php
use AIArmada\Orders\Contracts\OrderFulfillment;

app(OrderFulfillment::class)->ship((string) $order->getKey(), 'DHL', 'TRACK123');
```

Addresses are normalized through the canonical `AIArmada\Addressing\Contracts\AddressNormalizer`; contact fields stay in address metadata. Each `addAddress()` call attaches one fresh `Address` copy per order and type, and additionally writes an immutable `AddressSnapshot` (`order_billing` / `order_shipping`) when `orders.address_snapshots.enabled` is set. `status` is always a Spatie `AIArmada\Orders\States\OrderStatus` instance (see `05-state-machine.md`).

## Events

The package dispatches events during order lifecycle:

| Event | Description |
|-------|-------------|
| `OrderCreated` | Order was created |
| `OrderProcessingStarted` | Order entered processing state |
| `OrderPaid` | Payment was confirmed |
| `OrderShipped` | Order was shipped |
| `OrderDelivered` | Order was delivered |
| `OrderCancelInitiated` | Cancellation workflow started |
| `OrderCanceled` | Order was canceled |
| `OrderRefunded` | Refund was processed |
| `OrderPaymentFailed` | Payment attempt failed |
| `InventoryDeductionRequired` | Inventory deduction needed |
| `InventoryReleaseRequired` | Inventory release needed |
| `CommissionAttributionRequired` | Commission attribution needed |

### Listening to Events

```php
// EventServiceProvider.php
use AIArmada\Orders\Events\OrderPaid;
use App\Listeners\SendOrderConfirmation;

protected $listen = [
    OrderPaid::class => [
        SendOrderConfirmation::class,
    ],
];
```

### Event Properties

```php
// OrderPaid event
class SendOrderConfirmation
{
    public function handle(OrderPaid $event): void
    {
        $order = $event->order;
        $transactionId = $event->transactionId;
        $gateway = $event->gateway;
        $amount = $event->amount;

        // Send confirmation email
    }
}
```

## Outbox (Relay & Sweep)

`PaymentConfirmed` and `FreeOrderConfirmed` stage one outbox row per replayable event in the same transaction as the state change. The live after-commit dispatch marks rows relayed; anything it misses (crash between commit and dispatch) is recovered by the relay. Delivery is at-least-once, so every consumer of the replayable events is idempotent: inventory deduction, pass issuance, event registration sync, promotion usage counting, and commission attribution.

Run the relay frequently (every minute) and the sweep less often (hourly):

```php
// routes/console.php
use AIArmada\Orders\Features\Outbox\EntryPoints\Commands\RelayOrderOutboxCommand;
use AIArmada\Orders\Features\Outbox\EntryPoints\Commands\SweepOrderOutboxCommand;

Schedule::command(RelayOrderOutboxCommand::class)->everyMinute();
Schedule::command(SweepOrderOutboxCommand::class)->hourly();
```

Or run them directly:

```bash
php artisan orders:outbox-relay --limit=100
php artisan orders:outbox-sweep
```

Commands delegate to the concrete `Features\\Outbox\\Actions\\RelayOrderOutbox::execute()` and `Features\\Outbox\\Actions\\SweepOrderOutbox::execute()` actions. Resolve these actions through the container to use them from code.

The sweep requeues rows stuck in `relaying` past the claim timeout, purges `relayed` history past retention, and reports `dead` rows. Dead rows need operator review — the sweep never repairs or invents rows.

Lifecycle suppression: cancelling an order, completing a full refund, or flagging it as fraud terminally suppresses that order's pending and failed rows in the same transaction (`suppressed`, with the reason in `last_error`). Partial refunds leave staged rows untouched. Each live or relay claim writes a unique `claim_token` and attempt number; success, failure, suppression, and dead-state updates are conditional on that token, so a stale worker cannot finalize a newer claim. The sweep clears the token when it requeues a stale `relaying` row.

The order row is locked only for the short claim transaction. Dispatch runs without an order lock, so listeners may perform external I/O. Before each event the worker re-reads the row claim and order lifecycle; a terminal order suppresses the remaining rows, a failed event leaves earlier successes relayed, and only that failed row is retried. Replayable consumers remain idempotent and re-check the order state at their own durable write boundary. Delivery is at-least-once, not exactly-once: a crash after a consumer's side effect but before the row is marked relayed replays that event. Suppressed rows are terminal and need no operator review.

## Order Documents

### Persisted Invoice Documents

Use `CreateOrderInvoiceDoc` when you want to create a Docs record for a paid order.

Automatic `OrderPaid` invoice generation is disabled by default. Turn on `orders.integrations.docs.enabled` only when you want that event listener to create persisted Docs invoices automatically. The paid-order invoice and payment-confirmation listeners are queued after commit, restore the order owner before acting, and are safe to retry. `OrderPaid` carries the settlement snapshot taken when it was created; the invoice listener only acts when that snapshot says the payment settled the order and then revalidates the live order is still fully paid. A queued partial-payment event therefore cannot issue an invoice after a later payment settles the order. Confirmation emails claim an owner-scoped delivery lock and write the idempotency marker only after the synchronous delivery succeeds, so a failed send remains retryable; a crash after delivery can still duplicate the email (at-least-once).

```php
use AIArmada\Orders\Contracts\OrderDocuments;

$invoiceId = app(OrderDocuments::class)->issue(
    orderId: (string) $order->getKey(),
    type: 'invoice',
    transactionId: 'txn_abc123',
    gateway: 'chip',
);
```

The contract requires the current owner scope to match the order and creates a Docs invoice only when one does not already exist for that order.

### Persisted Receipt Documents

Use `CreateOrderReceiptDoc` when payment confirmation should also create a receipt document.

Checkout-driven receipt generation is also opt-in from the checkout package side; manual action usage remains available regardless of the listener defaults.

```php
use AIArmada\Orders\Contracts\OrderDocuments;

$receiptId = app(OrderDocuments::class)->issue(
    orderId: (string) $order->getKey(),
    type: 'receipt',
    transactionId: 'txn_abc123',
    gateway: 'chip',
);
```

Unlike invoice creation, receipt creation is idempotent by returning the existing receipt document when one is already present.

Both actions share the same internal order-doc builder, so customer data, order totals, tax, discount, gateway metadata, and owner scope handling stay aligned.

### Shared Builder: `BuildsOrderDocs`

`CreateOrderInvoiceDoc`, `CreateOrderReceiptDoc`, `GenerateInvoice`, and `GenerateReceipt` all share the `AIArmada\Orders\Features\Documents\Actions\Concerns\BuildsOrderDocs` trait. Persist actions write `Docs` rows through that builder; generators are render-only — they return a PDF download (or HTML fallback without a PDF runtime) and never create `Docs` records.

### PDF Invoice Output

```php
use AIArmada\Orders\Runtime\OrderInvoiceDownload;

// After authorizing access to the order:
return app(OrderInvoiceDownload::class)->download((string) $order->getKey());
```

Use `OrderInvoiceDownload` for invoice download responses. Use the `OrderDocuments` contract when you want persisted Docs records that integrate with the Docs package.

## Health Checks

Register the health check for monitoring:

```php
use AIArmada\Orders\Health\OrderProcessingCheck;
use Spatie\Health\Facades\Health;

Health::checks([
    OrderProcessingCheck::new(),
]);
```

This monitors:
- Orders stuck in processing state for too long
- Payment processing delays
- Fulfillment bottlenecks

### Local order commission execution

Local commission attribution is executed through a single ordered pipeline under the canonical owner-scoped order lock. The Affiliates handler records the decision; explicitly enabled Network integration decorates the pipeline with its provisional and finalization stages. Both direct attribution event delivery and fulfillment replay honor the immutable order completion marker. A thrown stage rolls back the same-database decision and accounting writes. Registration-line attribution remains owned by its dedicated checkout step. Independent remote event arbitration is a separate acceptance requirement.
