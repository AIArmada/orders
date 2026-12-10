<?php

declare(strict_types=1);

namespace AIArmada\Orders\Features\Outbox;

use AIArmada\Orders\Contracts\OrderOutboxWriter;
use AIArmada\Orders\Features\Outbox\Persistence\OrderOutbox;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(OrderOutboxWriter::class, OrderOutbox::class);
    }
}
