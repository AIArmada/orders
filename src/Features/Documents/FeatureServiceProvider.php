<?php

declare(strict_types=1);

namespace AIArmada\Orders\Features\Documents;

use AIArmada\Orders\Contracts\OrderDocuments;
use AIArmada\Orders\Features\Documents\Actions\GenerateInvoice;
use AIArmada\Orders\Features\Documents\Actions\IssueOrderDocument;
use AIArmada\Orders\Runtime\OrderInvoiceDownload;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(OrderDocuments::class, IssueOrderDocument::class);
        $this->app->bind(OrderInvoiceDownload::class, GenerateInvoice::class);
    }
}
