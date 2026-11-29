---
title: State Machine
---

# Order State Machine

The Orders package uses `spatie/laravel-model-states` for robust order state management.

## State Diagram

The authoritative source is `OrderStatus::config()` in
`packages/orders/src/States/OrderStatus.php`. The default state is `Created`.
These 21 transitions — and only these — are allowed:

| From | To |
|------|----|
| `Created` | `PendingPayment` |
| `Created` | `Processing` |
| `PendingPayment` | `Processing` |
| `PendingPayment` | `Canceled` |
| `PendingPayment` | `PaymentFailed` |
| `Processing` | `OnHold` |
| `Processing` | `Fraud` |
| `Processing` | `Shipped` |
| `Processing` | `Completed` |
| `Processing` | `Canceled` |
| `Processing` | `Refunded` |
| `OnHold` | `Processing` |
| `OnHold` | `Canceled` |
| `Shipped` | `Delivered` |
| `Shipped` | `Returned` |
| `Delivered` | `Completed` |
| `Delivered` | `Returned` |
| `Delivered` | `Refunded` |
| `Completed` | `Refunded` |
| `Canceled` | `Refunded` |
| `Returned` | `Refunded` |

Cancellable states are `PendingPayment`, `Processing`, and `OnHold` — there is no
`Created → Canceled` transition. `Completed`, `Canceled`, `Fraud`, and `PaymentFailed`
all report `isFinal() === true`. `Completed` and `Canceled` still allow the outbound `→ Refunded` edge; `Fraud` and `PaymentFailed` have no outbound transitions.

The sketch above shows the primary flow. The complete edge list
(`OrderStatus::config()`) is authoritative:

- Created → PendingPayment, Processing
- PendingPayment → Processing, Canceled, PaymentFailed
- Processing → OnHold, Fraud, Shipped, Completed, Canceled, Refunded
- OnHold → Processing, Canceled
- Shipped → Delivered, Returned
- Delivered → Completed, Returned, Refunded
- Completed → Refunded
- Canceled → Refunded
- Returned → Refunded

Cancelable from: Created, PendingPayment, Processing, OnHold.

## States

| State | Description | Final | Can Cancel | Can Refund | Can Modify | Can Receive Payment |
|-------|-------------|-------|------------|------------|------------|---------------------|
| `Created` | Initial state (`public static string $name = 'created'`) | No | Yes | No | Yes | Yes |
| `PendingPayment` | Awaiting payment | No | Yes | No | Yes | Yes |
| `Processing` | Payment received, preparing | No | Yes | Yes | No | No |
| `Shipped` | Order shipped | No | No | No | No | No |
| `Delivered` | Order delivered | No | No | Yes | No | No |
| `Completed` | Fully completed | Yes | No | Yes | No | No |
| `Canceled` | Order canceled | Yes | No | No | No | No |
| `Refunded` | Fully refunded | Yes | No | No | No | No |
| `Returned` | Items returned | No | No | Yes | No | No |
| `OnHold` | Manual review needed | No | Yes | No | No | No |
| `Fraud` | Fraud detected | Yes | No | No | No | No |
| `PaymentFailed` | Payment failed | Yes | No | No | No | No |

Those 12 concrete states are the complete set in `AIArmada\Orders\States`.

> **info**
> `Created::canCancel()` returns `true`, but `OrderStatus::config()` does not allow
> `Created → Canceled`, so a transition on a freshly created order throws. Treat
> `canCancel()` on `Created` as a reporting bug in the package, not a supported flow.

## State Methods

Each state class provides these methods:

```php
use AIArmada\Orders\States\OrderStatus;

// Get state display information
$order->status->label();  // "Pending Payment"
$order->status->color();  // "warning"
$order->status->icon();   // "heroicon-o-clock"

// Check capabilities
$order->status->canCancel();          // bool
$order->status->canRefund();          // bool
$order->status->canModify();          // bool
$order->status->canReceivePayment();  // bool - new payment identities only
$order->status->isFinal();            // bool
```

## Transitions

Transitions are explicit classes that handle state changes:

### PaymentConfirmed

`PendingPayment` → `Processing`

Partial payments are supported. While the order can receive payment
(`canReceivePayment()` is true only in `Created` and `PendingPayment`), each
accepted payment is recorded for its actual amount; the order stays awaiting
payment until the accepted payments cover the stored order total. Only the
payment that clears the balance transitions the order to `Processing`, stamps
`paid_at`, and stages the `OrderProcessingStarted` / `OrderFulfillmentRequired`
outbox rows — earlier partial payments stage nothing and keep only their own
payment timestamps.

- `OrderPaid` fires once per newly accepted payment with that payment's actual amount and a `settled` snapshot; only the payment that cleared the balance has `settled = true`.
- New payment identities are rejected with `OrderNotAwaitingPayment` outside the payable states; an already-recorded `(gateway, transaction_id)` identity replays idempotently from any state and is rejected only when its amount or currency differs.
- A payment above the outstanding balance is rejected with `InvalidArgumentException`.

```php
use AIArmada\Orders\Features\Payments\Actions\PaymentConfirmed;

$order->status->transitionTo(Processing::class, new PaymentConfirmed(
    $order,
    transactionId: 'txn_123',
    gateway: 'stripe',
    amount: 9900,
));
```

### ShipmentCreated

`Processing` → `Shipped`

```php
use AIArmada\Orders\Features\Lifecycle\Actions\ShipmentCreated;

$order->status->transitionTo(Shipped::class, new ShipmentCreated(
    $order,
    carrier: 'DHL',
    trackingNumber: 'DHL123',
    shipmentId: 'ship_456',
    metadata: ['weight' => 500],
));
```

### DeliveryConfirmed

`Shipped` → `Delivered`

```php
use AIArmada\Orders\Features\Lifecycle\Actions\DeliveryConfirmed;

$order->status->transitionTo(Delivered::class, new DeliveryConfirmed($order));
```

### OrderCanceled

`PendingPayment|Processing|OnHold` → `Canceled`

```php
use AIArmada\Orders\Features\Lifecycle\Actions\OrderCanceled;

$order->status->transitionTo(Canceled::class, new OrderCanceled(
    $order,
    reason: 'Customer requested',
    canceledBy: auth()->id(),
));
```

When the order has received money (`paid_total > 0`) and `issueRefund` is enabled, the transition reserves the remaining refundable balance as pending refunds through `RegisterOrderRefund::createCancellationReservations()`. The remainder is total paid minus settled refunds minus existing pending reservations, allocated FIFO across the completed payments and never beyond each payment's own remaining balance. Reservations carry the stable identity `cancel:{order}:{payment}` in `allocation_key`, so retried or concurrent cancellations cannot reserve twice, and a never-paid order reserves nothing. Fulfillment staged but not yet relayed is suppressed in the same transaction.

### OrderHeld

`Processing` → `OnHold`

Records `held_at` as a toggle timestamp (set on hold, cleared by `OrderHoldReleased`).

```php
use AIArmada\Orders\Features\Lifecycle\Actions\OrderHeld;

$order->status->transitionTo(OnHold::class, new OrderHeld(
    $order,
    reason: 'Manual review',
    heldBy: auth()->id(),
));
```

### OrderHoldReleased

`OnHold` → `Processing`

Clears `held_at` to signal the order is no longer on hold.

```php
use AIArmada\Orders\Features\Lifecycle\Actions\OrderHoldReleased;

$order->status->transitionTo(Processing::class, new OrderHoldReleased(
    $order,
    reason: 'Approved after review',
));
```

### OrderFlaggedAsFraud

`Processing` → `Fraud`

Records `flagged_at` once. Fraud is terminal — the timestamp is never cleared.

```php
use AIArmada\Orders\Features\Lifecycle\Actions\OrderFlaggedAsFraud;

$order->status->transitionTo(Fraud::class, new OrderFlaggedAsFraud(
    $order,
    reason: 'Chargeback pattern detected',
    flaggedBy: auth()->id(),
));
```

### OrderReturned

`Shipped|Delivered` → `Returned`

Records `returned_at` as a historical fact (mirrors `order_items.returned_at` at the order level). A subsequent refund transitions `Returned` → `Refunded`.

```php
use AIArmada\Orders\Features\Lifecycle\Actions\OrderReturned;

$order->status->transitionTo(Returned::class, new OrderReturned(
    $order,
    reason: 'Damaged goods',
));
```

### Processing a refund

Use the Payments feature's public refund contract. The action validates the owner, request identity, remaining refundable amount and package return scope before recording a refund.

```php
use AIArmada\Orders\Contracts\OrderRefunds;

app(OrderRefunds::class)->processRefund(
    (string) $order->getKey(),
    amount: 5000,
    transactionId: 'ref_789',
    reason: 'Items returned',
    // paymentId: (string) $payment->getKey(),
);
```

The amount is allocated across the payments that actually received money
(FIFO by creation order), bounded by each payment's own remaining amount and
by the order's remaining refundable amount. A fully refunded payment is marked
`PaymentStatus::Refunded` as soon as its own amount is returned; the order
itself only moves to `Refunded` once settled refunds reach `paid_total`. One
`OrderRefunded` event fires per persisted allocation row, carrying that row's
refund id and amount.

### PaymentFailed

`PendingPayment → PaymentFailed`

Marks the pending `OrderPayment` as failed and records `payment_failed_at`.

```php
use AIArmada\Orders\Features\Payments\Actions\PaymentFailed as PaymentFailedTransition;

$order->status->transitionTo(PaymentFailed::class, new PaymentFailedTransition(
    $order,
    reason: 'Card declined',
));
```

> **warning**
> The `PaymentFailed` *transition* class shares its short name with the
> `AIArmada\Orders\States\PaymentFailed` *state* class. Alias one of them when both are
> in scope, as the package does internally (`PaymentFailedState`).

### OrderCompleted

`Processing|Delivered → Completed`

The no-shipping path for digital goods and admissions. Records `completed_at`.

```php
use AIArmada\Orders\Features\Lifecycle\Actions\OrderCompleted;

$order->status->transitionTo(Completed::class, new OrderCompleted($order));
```

### RefundCompleted

Takes an `OrderRefund` (not an `Order`) and only completes a refund already in
`RefundStatus::Pending`. Each payment whose full amount has been returned by
completed refunds is marked `PaymentStatus::Refunded`; the order transitions to
`Refunded` only when settled refunds reach `paid_total`:

```php
use AIArmada\Orders\Features\Payments\Actions\RefundCompleted;

// handle() takes no arguments — the refund is passed to the constructor
$order = (new RefundCompleted($refund, 'ref_789'))->handle();
```

## Using public lifecycle contracts

```php
use AIArmada\Orders\Contracts\OrderFulfillment;
use AIArmada\Orders\Contracts\OrderPaymentConfirmation;
use AIArmada\Orders\Contracts\OrderRefunds;

$orderId = (string) $order->getKey();
app(OrderPaymentConfirmation::class)->confirm($orderId, 'txn_123', 'stripe', 9900);

$fulfillment = app(OrderFulfillment::class);
$fulfillment->ship($orderId, 'DHL', 'DHL123');
$fulfillment->confirmDelivery($orderId);
$fulfillment->complete($orderId);

// For a cancellable order:
$fulfillment->cancel($orderId, 'Customer requested', (string) auth()->id());

// For an eligible refund:
app(OrderRefunds::class)->processRefund($orderId, 5000, 'ref_789', 'Returned items');
// Specify paymentId to attribute a refund to a particular receipt.
```

## Custom State Logic

### Extending States

```php
namespace App\Orders\States;

use AIArmada\Orders\States\OrderStatus;

final class AwaitingPickup extends OrderStatus
{
    public static string $name = 'awaiting_pickup';

    public function color(): string
    {
        return 'info';
    }

    public function icon(): string
    {
        return 'heroicon-o-building-storefront';
    }

    public function label(): string
    {
        return 'Awaiting Pickup';
    }

    public function canCancel(): bool
    {
        return true;
    }
}
```

### Registering Custom States

> **warning**
> The state set is closed. `OrderStatus::config()` is declared `final`, and `Order` binds the field with `casts()` → `'status' => OrderStatus::class` — it does not override `registerStates()`. A subclass that calls `$this->addState(...)` after `parent::registerStates()` cannot compile, and calling `allowTransition()` on the final config throws.

Subclassing `OrderStatus` therefore produces a state that is **never reachable**:

```php
// Compiles fine, but `status = 'awaiting_pickup'` is rejected — the field
// casts to OrderStatus::class, which resolves only the 12 shipped states.
final class AwaitingPickup extends OrderStatus
{
    public static string $name = 'awaiting_pickup';

    public function color(): string
    {
        return 'info';
    }

    public function icon(): string
    {
        return 'heroicon-o-building-storefront';
    }

    public function label(): string
    {
        return 'Awaiting Pickup';
    }

    public function canCancel(): bool
    {
        return true;
    }
}
```

To ship a new lifecycle state you must change the package: drop the `final` on
`OrderStatus::config()`, add the `allowTransition()` edges, and point the `status` cast
at a state base class that knows about the new state. Custom presentation of the existing
states (label, color, icon, capabilities) needs no code change at all — the twelve state
classes are not final.

## Querying by State

```php
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Processing;
use AIArmada\Orders\States\PendingPayment;

// Orders in specific state
$processing = Order::whereState('status', Processing::class)->get();

// Orders in multiple states
$pending = Order::whereState('status', [
    PendingPayment::class,
    Processing::class,
])->get();

// Orders not in state
$notShipped = Order::whereNotState('status', Shipped::class)->get();
```

## Inventory Integration Event Path

When inventory integration is enabled (`orders.integrations.inventory.enabled`), the Orders package dispatches inventory commands through a single canonical event path per operation:

### Deduction (Payment Confirmed)

```
PaymentConfirmed transition completes
  → (after DB commit)
  → OrderProcessingStarted event
  → DeductInventoryOnPaymentConfirmed listener
  → InventoryDeductionRequired event
  → Inventory package handles deduction once
```

Inventory deduction is not dispatched synchronously from the transition itself. This guarantees one logical deduction per payment confirmation, even under duplicate event delivery.

Free orders reach the same consumers through a dedicated `FreeOrderConfirmed` transition: it moves the order to Processing and dispatches `OrderProcessingStarted` plus `OrderFulfillmentRequired` after commit. It is deliberately not `PaymentConfirmed` — there is no payment record, no paid timestamp, and no `OrderPaid` event. Affiliate attribution still runs (and abstains on the zero value); pass issuance, event registration sync, and promotion usage counting all run for free orders. Only invoice creation and payment confirmation emails stay paid-only.

A free confirmation requires all of the following, checked in order:

1. `grand_total <= 0` — nothing is owed. A zero *balance* alone is not enough: a fully paid order also owes nothing.
2. `paid_total === 0` — nothing was paid, including partial or out-of-band payments.
3. The order is not already Processing (idempotent no-op when it is and the money guards pass).
4. The current state is `Created` or `PendingPayment`. Held, canceled, and failed orders are rejected instead of being dragged back into Processing.

Violations throw `InvalidArgumentException` before any state change. State rejections (check 4) use the `OrderNotAwaitingPayment` subclass so callers can classify the cause from the exception instead of re-reading the row.

> [!WARNING]
> Known limitations of the free path, shared with the paid path where noted:
>
> - No `OrderPaid` means `OrderPaid` consumers never run for free orders: no invoice and no payment confirmation email. Pass issuance, event registration sync, promotion usage counting, and commission attribution run through the fulfillment event instead.
> - Like `PaymentConfirmed`, the dispatch is commit-then-event backed by the transactional outbox. If the process dies between commit and the after-commit callbacks, the `orders:outbox-relay` command re-dispatches the staged rows; `orders:outbox-sweep` reconciles stuck rows and purges relayed history.
> - A free order in Processing reports `isPaid() === false` and is excluded from the "Unpaid Orders" Filament filter (zero-total orders are neither paid nor unpaid). Revenue sums keyed on `paid_at IS NOT NULL` correctly exclude it.

### Fulfillment Ordering

Consumers of `OrderFulfillmentRequired` that write child records re-read and lock
the order row on the order connection, then re-check the owner tuple and terminal
states before writing. A cancel, full refund, or fraud transition that commits
first therefore suppresses event registration activation and pass issuance
instead of racing them.

The order and the consumer's child models may use different connections. In a
split configuration the child write runs in a transaction on the child
connection and commits while the order row lock is still held; child after-commit
callbacks and notifications are released only after the lock commits. This is
not distributed atomicity: if the process dies after the child commit but before
the order lock releases, the committed child rows remain and the order outbox
replays the fulfillment event, which is idempotent. Starting a split fulfillment
inside an outer transaction on either connection fails closed.

The supported shape is a dedicated Orders connection (`ORDERS_DB_CONNECTION`)
with Events, Ticketing, and other child writes on their own connection.

### Release (Order Canceled)

```
OrderCanceled transition completes
  → (after DB commit)
  → OrderCancelInitiated event
  → ReleaseInventoryOnOrderCanceled listener
  → InventoryReleaseRequired event
  → Inventory package handles release once
```

Inventory release is not dispatched synchronously from the transition itself. This guarantees one logical release per cancellation, even under duplicate event delivery.

### Idempotency

The Inventory package uses a durable `InventoryOperation` record with a unique key on `(order_id, kind)` to prevent duplicate inventory mutations from retried or replayed events. Both deduction and release operations are safe to deliver more than once.
