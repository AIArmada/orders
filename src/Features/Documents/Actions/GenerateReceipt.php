<?php

declare(strict_types=1);

namespace AIArmada\Orders\Features\Documents\Actions;

use AIArmada\Orders\Features\Documents\Actions\Concerns\BuildsOrderDocs;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Runtime\OrderDocumentRenderer;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Support\Responsable;
use Symfony\Component\HttpFoundation\Response;

/**
 * Generate a buyer-facing receipt for an order.
 *
 * The order number is used as the stable receipt number so that repeated
 * downloads describe the same payment rather than producing new identifiers.
 */
final class GenerateReceipt
{
    use BuildsOrderDocs;

    /**
     * Generate and save a receipt to a path.
     */
    public function save(Order $order, string $path): string
    {
        $order = $this->resolveOrderForDocument((string) $order->getKey());

        return app(OrderDocumentRenderer::class)->save(
            'orders::pdf.invoice',
            'receipt-' . $order->order_number,
            $this->orderViewData($order, $this->documentData($order)),
            $path,
        );
    }

    /**
     * Generate and download a receipt.
     */
    public function download(Order $order): Responsable | Response
    {
        $order = $this->resolveOrderForDocument((string) $order->getKey());

        return app(OrderDocumentRenderer::class)->download(
            'orders::pdf.invoice',
            'receipt-' . $order->order_number,
            $this->orderViewData($order, $this->documentData($order)),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function documentData(Order $order): array
    {
        $receiptDate = $order->paid_at ?? $order->created_at ?? CarbonImmutable::now();

        return [
            'documentTitle' => 'Receipt',
            'documentNumberLabel' => 'Receipt No:',
            'documentNumber' => $order->order_number,
            'documentDateLabel' => 'Receipt Date:',
            'documentDate' => $receiptDate,
            'documentFooterGreeting' => 'Thank you for your payment!',
            'documentFooterNote' => 'Keep this receipt for your records.',
        ];
    }
}
