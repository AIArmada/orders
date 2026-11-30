<?php

declare(strict_types=1);

namespace AIArmada\Orders\Features\Documents\Actions;

use AIArmada\Docs\Contracts\DocServiceInterface;
use AIArmada\Docs\Data\DocType;
use AIArmada\Orders\Features\Documents\Actions\Concerns\BuildsOrderDocs;
use AIArmada\Orders\Models\Order;

final readonly class CreateOrderInvoiceDoc
{
    use BuildsOrderDocs;

    public function __construct(
        private DocServiceInterface $docService,
    ) {}

    public function execute(Order $order, string $transactionId, string $gateway): ?string
    {
        $order = $this->resolveOrderForDocument((string) $order->getKey());

        return $this->runWithinOrderOwnerScope($order, function () use ($order, $transactionId, $gateway): ?string {
            $generatePdf = (bool) config('orders.integrations.docs.generate_pdf', false);
            $existing = $generatePdf ? $this->findExistingDoc($this->docService, $order, DocType::Invoice) : null;

            if ($existing !== null) {
                $order->getConnection()->afterCommit(fn (): string => $this->runWithinOrderOwnerScope(
                    $order,
                    fn (): string => $this->docService->generatePdf($existing, save: true),
                ));

                return null;
            }

            $docId = $order->getConnection()->transaction(function () use ($order, $transactionId, $gateway): ?string {
                $locked = $order->newQuery()->lockForUpdate()->whereKey($order->getKey())->firstOrFail();
                $this->assertOwnerBoundaryForMutation($locked, 'generate order document');

                if ($this->findExistingDoc($this->docService, $locked, DocType::Invoice) !== null) {
                    return null;
                }

                return $this->docService->create($this->buildDocData(
                    order: $locked,
                    docType: DocType::Invoice,
                    transactionId: $transactionId,
                    gateway: $gateway,
                    generatePdf: false,
                ));
            });

            if ($docId !== null && $generatePdf) {
                $order->getConnection()->afterCommit(fn (): string => $this->runWithinOrderOwnerScope(
                    $order,
                    fn (): string => $this->docService->generatePdf($docId, save: true),
                ));
            }

            return $docId;
        });
    }
}
