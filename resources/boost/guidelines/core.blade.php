@if (\Composer\InstalledVersions::getRootPackage()['name'] !== 'aiarmada/commerce')
## Orders

@verbatim
- Use Orders contracts for payments, refunds, draft editing, and document issuance; do not write payment or refund totals from integrations.
- Preserve tenant scope and use the persisted order identity when locking or issuing documents.
- Payment and refund amounts are integer minor units. Never replace completed payment evidence with the order total.
- Use `Contracts\OrderInvoiceNumber` for persistent invoice identity; never mint a new number on every download.
- Keep Spatie PDF and Browsershot infrastructure in `Drivers\SpatieOrderDocumentRenderer`, bound through `Runtime\OrderDocumentRenderer`.
- Use `Runtime\OrderInvoiceDownload` for authorized invoice responses without importing feature internals or the PDF SDK.
- After-commit order event dispatch must restore the order owner. Each outbox claim writes a claim token and attempt number, revalidates the order lifecycle before dispatch, and never holds an order row lock through listener I/O. Success, failure, suppression, and dead-state updates are token-fenced so stale workers cannot finalize newer claims.
- `OrderPaid` carries a `settled` snapshot. Invoice creation requires that snapshot and revalidates live settlement; confirmation email markers are written only after successful synchronous delivery.

```php
use AIArmada\Orders\Contracts\OrderInvoiceNumber;

$number = app(OrderInvoiceNumber::class)->assign($orderId);
```
@endverbatim
@endif
