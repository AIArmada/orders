<?php

declare(strict_types=1);

namespace AIArmada\Orders\Features\Documents\Actions;

use AIArmada\Orders\Contracts\OrderInvoiceNumber;
use AIArmada\Orders\Features\Documents\Actions\Concerns\BuildsOrderDocs;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Runtime\OrderDocumentRenderer;
use AIArmada\Orders\Runtime\OrderInvoiceDownload;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Support\Responsable;
use Symfony\Component\HttpFoundation\Response;

/**
 * Generate PDF invoice for an order.
 */
final class GenerateInvoice implements OrderInvoiceDownload
{
    use BuildsOrderDocs;

    /**
     * Generate and save invoice to a path.
     */
    public function save(Order $order, string $path): string
    {
        $order = $this->resolveOrderForDocument((string) $order->getKey());

        return app(OrderDocumentRenderer::class)->save(
            'orders::pdf.invoice',
            'invoice-' . $order->order_number,
            $this->orderViewData($order, $this->documentData($order)),
            $path,
        );
    }

    /**
     * Generate and download invoice.
     */
    public function download(string $orderId): Responsable | Response
    {
        $order = $this->resolveOrderForDocument($orderId);

        return app(OrderDocumentRenderer::class)->download(
            'orders::pdf.invoice',
            'invoice-' . $order->order_number,
            $this->orderViewData($order, $this->documentData($order)),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function documentData(Order $order): array
    {
        return $this->runWithinOrderOwnerScope($order, function () use ($order): array {
            return [
                'invoiceNumber' => app(OrderInvoiceNumber::class)->assign((string) $order->getKey()),
                'invoiceDate' => $order->paid_at ?? $order->created_at ?? CarbonImmutable::now(),
                'documentTitle' => 'Invoice',
                'documentNumberLabel' => 'Invoice No:',
                'documentDateLabel' => 'Invoice Date:',
                'documentFooterGreeting' => 'Thank you for your business!',
                'documentFooterNote' => 'For questions about this invoice, please contact us.',
            ];
        });
    }
}
