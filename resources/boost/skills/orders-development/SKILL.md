---
name: orders-development
description: Develop Orders integrations using Laravel Dune boundaries. Order lifecycle, payment/refund allocation, fulfillment, and order document issuance.
---

# Orders development

- Use the public Orders contracts for payments, refunds, and document issuance; do not write payment or refund totals from integrations.
- Preserve tenant scope and use the persisted order identity when locking or issuing documents.
- Payment and refund amounts are integer minor units. Never replace completed payment evidence with the order total.
- Use `Contracts\OrderInvoiceNumber` for persistent invoice identity; never mint a new number on every download.

```php
use AIArmada\Orders\Contracts\OrderInvoiceNumber;

$number = app(OrderInvoiceNumber::class)->assign($orderId);
```

Use `Runtime\OrderInvoiceDownload` for authorized invoice download responses without importing internal feature actions or the PDF SDK.

Keep Spatie PDF and Browsershot infrastructure in `Drivers\SpatieOrderDocumentRenderer`, bound through `Runtime\OrderDocumentRenderer`.

After-commit dispatch must restore the order owner. Each outbox claim writes a claim token and attempt number, revalidates the order lifecycle before dispatch, and never holds an order row lock through listener I/O. Success, failure, suppression, and dead-state updates are token-fenced so stale workers cannot finalize newer claims. `OrderPaid` carries a `settled` snapshot: invoice creation requires it and revalidates live settlement, while confirmation email markers are written only after successful synchronous delivery.

## Verification

From the commerce monorepo root:

```sh
composer --working-dir=packages/orders arch:check
./vendor/bin/pint --test packages/orders
./vendor/bin/pest tests/src/Orders
```

Do not add compatibility aliases, migration backfills, host application imports, or inline static-analysis suppressions.
