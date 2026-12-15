<?php

declare(strict_types=1);

namespace AIArmada\Orders\Features\Lifecycle;

use AIArmada\Orders\Contracts\OrderAccountingTotals;
use AIArmada\Orders\Contracts\OrderAdministration;
use AIArmada\Orders\Contracts\OrderCommissionAttributionExecutor;
use AIArmada\Orders\Contracts\OrderFulfillment;
use AIArmada\Orders\Contracts\OrderInvoiceNumber;
use AIArmada\Orders\Contracts\OrderItemFulfillmentMarker;
use AIArmada\Orders\Contracts\OrderMetadataWriter;
use AIArmada\Orders\Contracts\OrderNotes;
use AIArmada\Orders\Contracts\OrderPaymentLifecycle;
use AIArmada\Orders\Contracts\OrderServiceInterface;
use AIArmada\Orders\Features\Lifecycle\Actions\AdjustOrderAccountingTotals;
use AIArmada\Orders\Features\Lifecycle\Actions\ApplyOrderPaymentLifecycle;
use AIArmada\Orders\Features\Lifecycle\Actions\AssignOrderInvoiceNumber;
use AIArmada\Orders\Features\Lifecycle\Actions\DeleteOrder;
use AIArmada\Orders\Features\Lifecycle\Actions\ExecuteOrderCommissionAttribution;
use AIArmada\Orders\Features\Lifecycle\Actions\ManageItemFulfillmentMarker;
use AIArmada\Orders\Features\Lifecycle\Actions\ManageOrderNotes;
use AIArmada\Orders\Features\Lifecycle\Actions\ManageOrders;
use AIArmada\Orders\Features\Lifecycle\Actions\MergeOrderMetadata;
use AIArmada\Orders\Features\Lifecycle\Actions\OrderFulfillmentOperations;
use AIArmada\Orders\Features\Lifecycle\Actions\OrderIntake;
use AIArmada\Orders\Runtime\OrderDeletion;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(OrderAccountingTotals::class, AdjustOrderAccountingTotals::class);
        $this->app->bind(OrderPaymentLifecycle::class, ApplyOrderPaymentLifecycle::class);
        $this->app->bind(OrderInvoiceNumber::class, AssignOrderInvoiceNumber::class);
        $this->app->bind(OrderNotes::class, ManageOrderNotes::class);
        $this->app->bind(OrderAdministration::class, ManageOrders::class);
        $this->app->bind(OrderDeletion::class, DeleteOrder::class);
        $this->app->bind(OrderFulfillment::class, OrderFulfillmentOperations::class);
        $this->app->bind(OrderCommissionAttributionExecutor::class, ExecuteOrderCommissionAttribution::class);
        $this->app->bind(OrderItemFulfillmentMarker::class, ManageItemFulfillmentMarker::class);
        $this->app->bind(OrderMetadataWriter::class, MergeOrderMetadata::class);
        $this->app->bind(OrderServiceInterface::class, OrderIntake::class);
    }
}
