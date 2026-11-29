<?php

declare(strict_types=1);

namespace AIArmada\Orders\Features\Lifecycle;

use AIArmada\Orders\Contracts\OrderAccountingTotals;
use AIArmada\Orders\Contracts\OrderAdministration;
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
use AIArmada\Orders\Features\Lifecycle\Actions\ManageItemFulfillmentMarker;
use AIArmada\Orders\Features\Lifecycle\Actions\ManageOrderNotes;
use AIArmada\Orders\Features\Lifecycle\Actions\ManageOrders;
use AIArmada\Orders\Features\Lifecycle\Actions\MergeOrderMetadata;
use AIArmada\Orders\Features\Lifecycle\Actions\OrderFulfillmentOperations;
use AIArmada\Orders\Features\Lifecycle\Actions\OrderIntake;
use AIArmada\Orders\Platform\FeatureModule as FeatureModuleContract;
use AIArmada\Orders\Runtime\OrderDeletion;
use Illuminate\Contracts\Foundation\Application;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->bind(OrderAccountingTotals::class, AdjustOrderAccountingTotals::class);
        $app->bind(OrderPaymentLifecycle::class, ApplyOrderPaymentLifecycle::class);
        $app->bind(OrderInvoiceNumber::class, AssignOrderInvoiceNumber::class);
        $app->bind(OrderNotes::class, ManageOrderNotes::class);
        $app->bind(OrderAdministration::class, ManageOrders::class);
        $app->bind(OrderDeletion::class, DeleteOrder::class);
        $app->bind(OrderFulfillment::class, OrderFulfillmentOperations::class);
        $app->bind(OrderItemFulfillmentMarker::class, ManageItemFulfillmentMarker::class);
        $app->bind(OrderMetadataWriter::class, MergeOrderMetadata::class);
        $app->bind(OrderServiceInterface::class, OrderIntake::class);
    }

    public function boot(Application $app): void {}
}
